<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderInstallation;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturnReplacement;
use App\Models\OrderStatusLog;
use App\Models\TechnicianScheduled;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ErpOrderSyncService
{
    public function getSyncMode(): string
    {
        $mode = strtolower(trim((string) config('services.order_sync.mode', 'shopify')));

        return in_array($mode, ['erp', 'shopify'], true) ? $mode : 'shopify';
    }

    public function isErpMode(): bool
    {
        return $this->getSyncMode() === 'erp';
    }

    public function isShopifyMode(): bool
    {
        return $this->getSyncMode() === 'shopify';
    }

    /**
     * Create or update a Sales Order and its items, payment, and installable rows from ERP payload.
     * Uses only existing OMS columns (zero migrations required).
     */
    public function syncOrderFromErp(array $payload): array
    {
        return DB::transaction(function () use ($payload) {
            $rawOrderNumber = trim((string) ($payload['order_number'] ?? $payload['name'] ?? ''));
            if ($rawOrderNumber === '') {
                throw new \InvalidArgumentException('order_number is required.');
            }

            $normalizedOrderNumber = str_starts_with($rawOrderNumber, '#') ? $rawOrderNumber : ('#' . $rawOrderNumber);
            $cleanOrderNumber = ltrim($rawOrderNumber, '#');

            $order = Order::where('order_number', $rawOrderNumber)
                ->orWhere('order_number', $normalizedOrderNumber)
                ->orWhere('order_number', $cleanOrderNumber)
                ->first();

            $customer = is_array($payload['customer'] ?? null) ? $payload['customer'] : [];
            $customerName = $customer['name'] ?? $payload['customer_name'] ?? ($order?->customer_name ?? 'Customer');
            $customerPhone = $customer['phone'] ?? $payload['customer_phone'] ?? ($order?->customer_phone ?? null);
            $deliveryAddress = $customer['address']
                ?? $customer['address_line1']
                ?? $payload['delivery_address']
                ?? ($order?->delivery_address ?? null);

            $totalAmount = (float) ($payload['total_amount'] ?? $payload['grand_total'] ?? ($order?->total_amount ?? 0));
            $paidAmount = (float) ($payload['paid_amount'] ?? $payload['collected_amount'] ?? ($order?->collected_amount ?? 0));
            $totalOutstanding = (float) ($payload['total_outstanding'] ?? max(0, $totalAmount - $paidAmount));
            $paymentMethod = $payload['payment_method'] ?? ($order?->payment_method ?? 'cod');
            $paymentStatus = $payload['payment_status'] ?? ($order?->payment_status ?? ($totalOutstanding <= 0 && $totalAmount > 0 ? 'paid' : 'pending'));

            $incomingStatus = strtolower(trim((string) ($payload['status'] ?? 'pending')));
            $inProgressStatuses = ['picking', 'picked', 'packing', 'packed', 'in_delivery', 'delivered', 'scheduled', 'completed'];

            $orderData = [
                'order_number' => $order?->order_number ?? $normalizedOrderNumber,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'delivery_address' => $deliveryAddress,
                'notes' => $payload['notes'] ?? ($order?->notes ?? null),
                'total_amount' => $totalAmount,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'collected_amount' => $paidAmount,
            ];

            if (!$order) {
                $orderData['status'] = $incomingStatus ?: 'pending';
                if (!empty($payload['transaction_date'])) {
                    $orderData['created_at'] = Carbon::parse($payload['transaction_date']);
                }
                $order = Order::create($orderData);
                $isNew = true;
            } else {
                // Preserve warehouse/delivery progress if already past pending
                if (!in_array(strtolower((string) $order->status), $inProgressStatuses, true)) {
                    $orderData['status'] = $incomingStatus ?: $order->status;
                }
                $order->update($orderData);
                $isNew = false;
            }

            // Upsert OrderPayment using existing columns
            OrderPayment::updateOrCreate(
                ['order_id' => $order->id],
                [
                    'payment_method' => $paymentMethod,
                    'payment_status' => $paymentStatus,
                    'paid_amount' => $paidAmount,
                    'total_price' => $totalAmount,
                    'total_outstanding' => $totalOutstanding,
                    'currency' => $payload['currency'] ?? 'QAR',
                    'processed_at' => !empty($payload['transaction_date']) ? Carbon::parse($payload['transaction_date']) : now(),
                ]
            );

            // Upsert OrderItems + OrderInstallations
            $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
            $syncedItems = 0;

            foreach ($items as $itemData) {
                if (!is_array($itemData)) {
                    continue;
                }

                $lineItemId = $itemData['line_item_id'] ?? $itemData['erp_item_row_id'] ?? $itemData['name'] ?? null;
                $productCode = $itemData['product_code'] ?? $itemData['item_code'] ?? $itemData['sku'] ?? null;
                $productName = $itemData['product_name'] ?? $itemData['item_name'] ?? $itemData['name'] ?? 'Item';

                $existingItem = null;
                if (!empty($lineItemId)) {
                    $existingItem = OrderItem::where('order_id', $order->id)
                        ->where('line_item_id', (string) $lineItemId)
                        ->first();
                }
                if (!$existingItem && !empty($productCode)) {
                    $existingItem = OrderItem::where('order_id', $order->id)
                        ->where('product_code', (string) $productCode)
                        ->first();
                }

                $isInstallable = filter_var($itemData['is_installable'] ?? false, FILTER_VALIDATE_BOOLEAN);

                $itemPayload = [
                    'order_id' => $order->id,
                    'line_item_id' => $lineItemId ? (string) $lineItemId : ($existingItem?->line_item_id ?? null),
                    'product_id' => $itemData['product_id'] ?? $itemData['item_code'] ?? ($existingItem?->product_id ?? null),
                    'product_code' => $productCode,
                    'barcode' => $itemData['barcode'] ?? ($existingItem?->barcode ?? null),
                    'product_name' => $productName,
                    'image' => $itemData['image'] ?? ($existingItem?->image ?? null),
                    'quantity' => (int) ($itemData['quantity'] ?? $itemData['qty'] ?? 1),
                    'unit_price' => (float) ($itemData['unit_price'] ?? $itemData['rate'] ?? 0),
                    'is_installable' => $isInstallable,
                    'product_tags' => $itemData['product_tags'] ?? ($existingItem?->product_tags ?? null),
                    'gift_wrap' => $itemData['gift_wrap'] ?? ($existingItem?->gift_wrap ?? null),
                    'gift_message' => $itemData['gift_message'] ?? ($existingItem?->gift_message ?? null),
                ];

                if (!$existingItem) {
                    $itemPayload['status'] = strtolower((string) ($itemData['status'] ?? 'pending'));
                    $orderItem = OrderItem::create($itemPayload);
                } else {
                    $existingItem->update($itemPayload);
                    $orderItem = $existingItem;
                }

                $syncedItems++;

                if ($isInstallable && Schema::hasTable('order_installations')) {
                    $instType = $itemData['installation_type'] ?? ($itemData['installation_level'] ?? 'standard');
                    OrderInstallation::updateOrCreate(
                        ['order_item_id' => $orderItem->id],
                        [
                            'installation_type' => $instType,
                            'installation_level' => $itemData['installation_level'] ?? $instType,
                        ]
                    );
                }
            }

            if (class_exists(OrderStatusLog::class)) {
                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'user_name' => 'ERP Sync',
                    'action' => $isNew ? 'erp_order_created' : 'erp_order_updated',
                    'new_status' => $order->status,
                    'notes' => 'Synced from ERP',
                ]);
            }

            return [
                'success' => true,
                'action' => $isNew ? 'created' : 'updated',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'synced_items' => $syncedItems,
            ];
        });
    }

    /**
     * Cancel an entire order or specific items from ERP.
     */
    public function cancelOrderFromErp(array $payload): array
    {
        return DB::transaction(function () use ($payload) {
            $rawOrderNumber = trim((string) ($payload['order_number'] ?? $payload['erp_order_id'] ?? ''));
            if ($rawOrderNumber === '') {
                throw new \InvalidArgumentException('order_number is required.');
            }

            $normalized = str_starts_with($rawOrderNumber, '#') ? $rawOrderNumber : ('#' . $rawOrderNumber);
            $clean = ltrim($rawOrderNumber, '#');

            $order = Order::where('order_number', $rawOrderNumber)
                ->orWhere('order_number', $normalized)
                ->orWhere('order_number', $clean)
                ->first();

            if (!$order) {
                return [
                    'success' => false,
                    'message' => "Order '{$rawOrderNumber}' not found.",
                ];
            }

            $cancelType = strtolower((string) ($payload['cancel_type'] ?? 'full'));
            $cancelledAt = !empty($payload['cancelled_at']) ? Carbon::parse($payload['cancelled_at']) : now();
            $reason = $payload['reason'] ?? 'Cancelled in ERP';

            if ($cancelType === 'partial' && !empty($payload['cancelled_items']) && is_array($payload['cancelled_items'])) {
                $cancelledCount = 0;
                foreach ($payload['cancelled_items'] as $ci) {
                    $lineId = $ci['line_item_id'] ?? $ci['erp_item_row_id'] ?? null;
                    $sku = $ci['product_code'] ?? $ci['sku'] ?? null;

                    $itemQuery = OrderItem::where('order_id', $order->id);
                    if ($lineId) {
                        $itemQuery->where('line_item_id', (string) $lineId);
                    } elseif ($sku) {
                        $itemQuery->where('product_code', (string) $sku);
                    } else {
                        continue;
                    }

                    $matchedItems = $itemQuery->get();
                    foreach ($matchedItems as $mi) {
                        $mi->update(['status' => 'cancelled']);
                        TechnicianScheduled::where('order_item_id', $mi->id)
                            ->whereNotIn('status', ['cancelled', 'completed'])
                            ->update(['status' => 'cancelled']);
                        $cancelledCount++;
                    }
                }

                return [
                    'success' => true,
                    'cancel_type' => 'partial',
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'cancelled_items_count' => $cancelledCount,
                ];
            }

            // Full cancellation
            $order->update([
                'status' => 'cancelled',
                'cancelled_at' => $cancelledAt,
            ]);

            OrderItem::where('order_id', $order->id)->update(['status' => 'cancelled']);

            TechnicianScheduled::where('order_id', $order->id)
                ->whereNotIn('status', ['cancelled', 'completed'])
                ->update(['status' => 'cancelled']);

            if (class_exists(OrderStatusLog::class)) {
                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'user_name' => 'ERP Sync',
                    'action' => 'erp_order_cancelled',
                    'new_status' => 'cancelled',
                    'notes' => $reason,
                ]);
            }

            return [
                'success' => true,
                'cancel_type' => 'full',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ];
        });
    }

    /**
     * Pull Sales Orders directly from ERPNext API.
     */
    public function pullOrdersFromErp(array $filters = []): array
    {
        $baseUrl = rtrim((string) config('services.erpnext.base_url', 'https://halamama.rakonex.cc'), '/');
        $endpoint = '/' . ltrim((string) config('services.erpnext.orders_pull_endpoint', '/api/resource/Sales Order'), '/');
        $authHeader = $this->resolveErpAuthHeader();

        if (!$authHeader) {
            return [
                'success' => false,
                'message' => 'ERPNext API credentials or token are not configured.',
            ];
        }

        try {
            $response = Http::timeout(20)
                ->acceptJson()
                ->withHeaders(['Authorization' => $authHeader])
                ->get($baseUrl . $endpoint, array_filter([
                    'limit_page_length' => $filters['limit'] ?? 50,
                    'fields' => json_encode(['*']),
                ]));

            if ($response->failed()) {
                return [
                    'success' => false,
                    'message' => 'ERPNext pull failed with HTTP ' . $response->status(),
                    'response' => $response->json(),
                ];
            }

            $rows = $response->json('data') ?? $response->json('message') ?? [];
            $synced = 0;

            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $this->syncOrderFromErp($row);
                        $synced++;
                    }
                }
            }

            return [
                'success' => true,
                'message' => "Pulled and synced {$synced} orders from ERPNext.",
                'synced_count' => $synced,
            ];
        } catch (Throwable $e) {
            Log::error('ERPNext pullOrdersFromErp failed: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'ERPNext pull error: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Push Return / Replacement record back to ERPNext when ORDER_SYNC_MODE=erp.
     */
    public function pushReturnToErp(OrderReturnReplacement $returnRecord, Order $order, ?OrderItem $item = null): array
    {
        if (!$this->isErpMode()) {
            return ['skipped' => true, 'reason' => 'ORDER_SYNC_MODE is not erp'];
        }

        $endpoint = (string) config('services.erpnext.return_endpoint');
        if ($endpoint === '') {
            return ['skipped' => true, 'reason' => 'ERPNEXT_RETURN_ENDPOINT is not configured'];
        }

        $payload = [
            'order_number' => $order->order_number,
            'return_reference_id' => $returnRecord->id,
            'action_type' => $returnRecord->action_type,
            'reason' => $returnRecord->reason,
            'notes' => $returnRecord->notes,
            'status' => $returnRecord->status,
            'created_by' => $returnRecord->user_name,
            'created_at' => $returnRecord->created_at?->toIso8601String(),
            'items' => $item ? [[
                'line_item_id' => $item->line_item_id,
                'product_code' => $item->product_code,
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price,
            ]] : [],
        ];

        return $this->sendOutboundToErp($endpoint, $payload, $order->id, 'erp_return_pushed');
    }

    /**
     * Push Delivery / COD payment status back to ERPNext when ORDER_SYNC_MODE=erp.
     */
    public function pushDeliveryStatusToErp(Order $order, array $extra = []): array
    {
        if (!$this->isErpMode()) {
            return ['skipped' => true, 'reason' => 'ORDER_SYNC_MODE is not erp'];
        }

        $endpoint = (string) config('services.erpnext.delivery_status_endpoint');
        if ($endpoint === '') {
            return ['skipped' => true, 'reason' => 'ERPNEXT_DELIVERY_STATUS_ENDPOINT is not configured'];
        }

        $payload = array_merge([
            'order_number' => $order->order_number,
            'status' => $order->status,
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'delivered_by' => $order->delivered_user_name,
            'payment_status' => $order->payment_status,
            'collected_amount' => (float) ($order->collected_amount ?? 0),
        ], $extra);

        return $this->sendOutboundToErp($endpoint, $payload, $order->id, 'erp_delivery_status_pushed');
    }

    private function sendOutboundToErp(string $endpoint, array $payload, int $orderId, string $logAction): array
    {
        $baseUrl = rtrim((string) config('services.erpnext.base_url', 'https://halamama.rakonex.cc'), '/');
        $url = str_starts_with($endpoint, 'http') ? $endpoint : ($baseUrl . '/' . ltrim($endpoint, '/'));
        $authHeader = $this->resolveErpAuthHeader();

        try {
            $req = Http::timeout(10)->acceptJson();
            if ($authHeader) {
                $req = $req->withHeaders(['Authorization' => $authHeader]);
            }

            $response = $req->post($url, $payload);

            if (class_exists(OrderStatusLog::class)) {
                OrderStatusLog::create([
                    'order_id' => $orderId,
                    'user_name' => 'ERP Outbound',
                    'action' => $logAction,
                    'new_status' => $response->successful() ? 'synced' : 'failed',
                    'notes' => 'HTTP ' . $response->status(),
                ]);
            }

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'response' => $response->json(),
            ];
        } catch (Throwable $e) {
            Log::warning("ERP outbound push ({$logAction}) failed: " . $e->getMessage());

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    private function resolveErpAuthHeader(): ?string
    {
        $apiKey = trim((string) config('services.erpnext.api_key'));
        $apiSecret = trim((string) config('services.erpnext.api_secret'));

        if ($apiKey !== '' && $apiSecret !== '') {
            return "token {$apiKey}:{$apiSecret}";
        }

        $token = User::whereNotNull('erpnext_token')
            ->where('erpnext_token', '!=', '')
            ->latest('erpnext_synced_at')
            ->value('erpnext_token');

        return $token ?: null;
    }
}


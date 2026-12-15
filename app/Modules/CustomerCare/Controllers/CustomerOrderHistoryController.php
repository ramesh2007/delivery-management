<?php

namespace App\Modules\CustomerCare\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Modules\CustomerCare\Models\CcCustomer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerOrderHistoryController extends Controller
{
    /**
     * Fetch order history and summary stats for a customer by phone number.
     *
     * Route: GET /api/customer-care/customers/{phone}/orders
     */
    public function index(Request $request, string $phone): JsonResponse
    {
        $rawPhone = trim(urldecode($phone));
        $digits = preg_replace('/\D+/', '', $rawPhone);

        if ($digits === '') {
            return response()->json([
                'success' => false,
                'message' => 'A valid phone number is required.',
            ], 422);
        }

        $last8 = strlen($digits) >= 8 ? substr($digits, -8) : null;
        $customer = $this->findCustomerByPhone($digits, $last8);

        $baseQuery = $this->ordersByPhoneQuery($digits, $last8);

        $totalOrders = (clone $baseQuery)->count();
        $completedOrders = (clone $baseQuery)
            ->whereIn('status', ['delivered', 'completed'])
            ->count();
        $lifetimeSpend = (float) (clone $baseQuery)
            ->whereNotIn('status', ['cancelled'])
            ->whereNull('cancelled_at')
            ->sum('total_amount');

        $query = (clone $baseQuery)->with([
            'items',
            'logs',
            'payment',
            'driverAssignment',
            'returnReplacements',
        ]);

        if ($request->filled('status')) {
            $status = trim((string) $request->query('status'));
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $cleanSearch = ltrim($search, '#');

            $query->where(function (Builder $q) use ($search, $cleanSearch) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$cleanSearch}%")
                    ->orWhereHas('items', function (Builder $iq) use ($search) {
                        $iq->where('product_name', 'like', "%{$search}%")
                            ->orWhere('product_code', 'like', "%{$search}%")
                            ->orWhere('barcode', 'like', "%{$search}%");
                    });
            });
        }

        $query->orderByDesc('created_at')->orderByDesc('id');

        $perPage = max(1, min((int) $request->query('per_page', 15), 100));
        $paginator = $query->paginate($perPage);

        $firstOrder = $paginator->items()[0] ?? null;

        return response()->json([
            'success' => true,
            'phone' => $rawPhone,
            'customer' => $customer ? [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'email' => $customer->email,
                'whatsapp_id' => $customer->whatsapp_id,
                'instagram_id' => $customer->instagram_id,
                'facebook_id' => $customer->facebook_id,
                'external_customer_id' => $customer->external_customer_id,
            ] : ($firstOrder ? [
                'id' => null,
                'name' => $firstOrder->customer_name,
                'phone' => $firstOrder->customer_phone,
                'email' => null,
                'whatsapp_id' => null,
                'instagram_id' => null,
                'facebook_id' => null,
                'external_customer_id' => null,
            ] : null),
            'summary' => [
                'total_orders' => $totalOrders,
                'completed_orders' => $completedOrders,
                'lifetime_spend' => round($lifetimeSpend, 2),
                'currency' => 'QAR',
            ],
            'data' => collect($paginator->items())
                ->map(fn (Order $order) => $this->formatOrder($order))
                ->values(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more_pages' => $paginator->hasMorePages(),
            ],
        ]);
    }

    /**
     * Find matching Customer Care customer record by normalized phone / WhatsApp ID.
     */
    protected function findCustomerByPhone(string $digits, ?string $last8): ?CcCustomer
    {
        $normalizedPhoneSql = "REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', '')";
        $normalizedWaSql = "REPLACE(REPLACE(REPLACE(REPLACE(whatsapp_id, '+', ''), ' ', ''), '-', ''), '(', '')";

        return CcCustomer::where(function (Builder $q) use ($digits, $last8, $normalizedPhoneSql, $normalizedWaSql) {
            $q->whereRaw("{$normalizedPhoneSql} LIKE ?", ["%{$digits}%"])
                ->orWhereRaw("{$normalizedWaSql} LIKE ?", ["%{$digits}%"]);

            if ($last8 !== null) {
                $q->orWhereRaw("{$normalizedPhoneSql} LIKE ?", ["%{$last8}"])
                    ->orWhereRaw("{$normalizedWaSql} LIKE ?", ["%{$last8}"]);
            }
        })->first();
    }

    /**
     * Base query matching orders by normalized customer phone number.
     */
    protected function ordersByPhoneQuery(string $digits, ?string $last8): Builder
    {
        $normalizedOrderPhoneSql = "REPLACE(REPLACE(REPLACE(REPLACE(customer_phone, '+', ''), ' ', ''), '-', ''), '(', '')";

        return Order::query()->where(function (Builder $q) use ($digits, $last8, $normalizedOrderPhoneSql) {
            $q->whereRaw("{$normalizedOrderPhoneSql} LIKE ?", ["%{$digits}%"]);

            if ($last8 !== null) {
                $q->orWhereRaw("{$normalizedOrderPhoneSql} LIKE ?", ["%{$last8}"]);
            }
        });
    }

    /**
     * Format an Order with its items and status history.
     */
    protected function formatOrder(Order $order): array
    {
        $payment = $order->payment;
        $driverAssignment = $order->driverAssignment;

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'shopify_status' => $order->shopify_status,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'delivery_address' => $order->delivery_address,
            'notes' => $order->notes,
            'total_amount' => (float) ($order->total_amount ?? 0),
            'collected_amount' => (float) ($order->collected_amount ?? 0),
            'currency' => $payment?->currency ?? 'QAR',
            'payment_method' => $order->payment_method ?? $payment?->payment_method,
            'payment_status' => $order->payment_status ?? $payment?->payment_status,
            'bag_count' => (int) ($order->bag_count ?? 0),
            'is_bag_verified' => (bool) $order->is_bag_verified,
            'assigned_user_name' => $order->assigned_user_name,
            'packed_user_name' => $order->packed_user_name,
            'delivered_user_name' => $order->delivered_user_name,
            'assigned_at' => $order->assigned_at?->toIso8601String(),
            'packed_at' => $order->packed_at?->toIso8601String(),
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'driver' => $driverAssignment ? [
                'driver_id' => $driverAssignment->assigned_driver_user_id,
                'driver_name' => $driverAssignment->driver_name,
                'driver_status' => $driverAssignment->driver_status,
                'order_status' => $driverAssignment->order_status,
                'zone' => $driverAssignment->zone,
                'delivered_at' => $driverAssignment->delivered_at?->toIso8601String(),
            ] : null,
            'items_count' => $order->items->count(),
            'items' => $order->items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'line_item_id' => $item->line_item_id,
                    'product_id' => $item->product_id,
                    'product_code' => $item->product_code,
                    'sku' => $item->product_code,
                    'barcode' => $item->barcode,
                    'product_name' => $item->product_name,
                    'image' => $item->image,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) ($item->unit_price ?? 0),
                    'status' => $item->status,
                    'is_installable' => (bool) $item->is_installable,
                    'is_flagged' => (bool) $item->is_flagged,
                    'flag_reason' => $item->flag_reason,
                ];
            })->values(),
            'status_history' => $order->logs->map(function ($log) {
                return [
                    'id' => $log->id,
                    'order_item_id' => $log->order_item_id,
                    'user_id' => $log->user_id,
                    'user_name' => $log->user_name,
                    'action' => $log->action,
                    'old_status' => $log->old_status,
                    'new_status' => $log->new_status,
                    'notes' => $log->notes,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })->values(),
            'return_replacements' => $order->returnReplacements->map(function ($rr) {
                return [
                    'id' => $rr->id,
                    'order_item_id' => $rr->order_item_id,
                    'action_type' => $rr->action_type,
                    'reason' => $rr->reason,
                    'notes' => $rr->notes,
                    'status' => $rr->status,
                    'created_at' => $rr->created_at?->toIso8601String(),
                ];
            })->values(),
        ];
    }
}

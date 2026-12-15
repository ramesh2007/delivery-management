<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderDriverAssigned;
use App\Models\OrderItemDiscrepancy;
use App\Models\OrderStatusLog;
use App\Models\OrderPayment;
use App\Services\ShopifyService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Exception;

class DeliveryManagementController extends Controller
{
    protected ShopifyService $shopifyService;

    public function __construct(?ShopifyService $shopifyService = null)
    {
        $this->shopifyService = $shopifyService ?? app(ShopifyService::class);
    }

    /**
     * Sync latest payment status and payment type/gateway directly from Shopify API.
     * Uses local database maximum; only queries Shopify API if payment info is missing locally.
     */
    protected function syncOrderPaymentFromShopify(Order $order, bool $force = false): ?OrderPayment
    {
        try {
            $order->loadMissing('payment');

            // Maximum from local database: If payment details exist locally, do not hit Shopify API
            if (!$force) {
                if ($order->payment && (!empty($order->payment->payment_status) || !empty($order->payment->payment_method))) {
                    return $order->payment;
                }
                if (!empty($order->payment_status) || !empty($order->payment_method)) {
                    return $order->payment;
                }
            }

            $shopifyOrder = null;
            $shopifyOrderId = $order->payment?->shopify_order_id;

            // 1. If we have shopify_order_id, fetch directly by ID
            if (!empty($shopifyOrderId)) {
                $res = $this->shopifyService->getOrder($shopifyOrderId);
                if (!empty($res['success']) && !empty($res['order'])) {
                    $shopifyOrder = $res['order'];
                }
            }

            // 2. If not found by ID or no ID, search Shopify by order number / name
            if (!$shopifyOrder && !empty($order->order_number)) {
                $cleanName = ltrim($order->order_number, '#');
                $res = $this->shopifyService->getOrders(null, null, ['name' => $cleanName]);
                if (!empty($res['success']) && !empty($res['orders'])) {
                    foreach ($res['orders'] as $candidate) {
                        $candidateName = $candidate['name'] ?? '';
                        $candidateClean = ltrim($candidateName, '#');
                        if ($candidateClean === $cleanName || (string) ($candidate['order_number'] ?? '') === $cleanName) {
                            $shopifyOrder = $candidate;
                            break;
                        }
                    }
                    if (!$shopifyOrder && count($res['orders']) > 0) {
                        $shopifyOrder = $res['orders'][0];
                    }
                }
            }

            // 3. If Shopify order found, sync payment into database
            if ($shopifyOrder) {
                $orderPayment = $this->shopifyService->syncOrderPayment($order, $shopifyOrder);
                $order->refresh();
                return $orderPayment;
            }
        } catch (\Throwable $e) {
            Log::warning("Could not sync live payment from Shopify for order {$order->order_number}: " . $e->getMessage());
        }

        return $order->payment;
    }

    /**
     * Get list of assigned driver orders / assignments.
     * Route: POST /api/orders/driver/assigned
     * Route: GET /api/orders/driver/assigned
     */

    public function assignedDriver(Request $request): JsonResponse
    {
        try {
            $query = OrderDriverAssigned::with([
                'order.items.installation',
                'order.payment',
                'driver',
            ]);

            // Optional driver filter
            $driverId = $request->input('assigned_driver_user_id')
                ?? $request->input('driver_user_id')
                ?? $request->input('driver_id')
                ?? $request->query('driver_user_id')
                ?? $request->query('assigned_driver_user_id');

            if (!empty($driverId)) {
                $query->where('assigned_driver_user_id', $driverId);
            }

            // Optional driver status filter
            $driverStatus = $request->input('driver_status')
                ?? $request->query('driver_status');

            if (!empty($driverStatus)) {
                $query->where('driver_status', $driverStatus);
            }

            // Optional order status filter
            $orderStatus = $request->input('order_status')
                ?? $request->query('order_status');

            if (!empty($orderStatus)) {
                $query->where('order_status', $orderStatus);
            }

            // Optional search filter (supports partial order numbers like "1", "12", "120", "1209")
            $search = $request->input('search')
                ?? $request->query('search');

            if ($search !== null && trim((string) $search) !== '') {
                $rawSearch = trim((string) $search);
                $cleanSearch = trim(ltrim($rawSearch, '#'));

                $escapedRaw = addcslashes($rawSearch, '%_\\');
                $escapedClean = addcslashes($cleanSearch, '%_\\');

                $query->where(function ($q) use ($escapedRaw, $escapedClean) {
                    $q->where('order_number', 'like', "%{$escapedRaw}%");

                    if ($escapedClean !== '' && $escapedClean !== $escapedRaw) {
                        $q->orWhere('order_number', 'like', "%{$escapedClean}%");
                    }

                    $q->orWhere('driver_name', 'like', "%{$escapedRaw}%")
                        ->orWhere('zone', 'like', "%{$escapedRaw}%")
                        ->orWhereHas('order', function ($oq) use ($escapedRaw, $escapedClean) {
                            $oq->where('order_number', 'like', "%{$escapedRaw}%");

                            if ($escapedClean !== '' && $escapedClean !== $escapedRaw) {
                                $oq->orWhere('order_number', 'like', "%{$escapedClean}%");
                            }

                            $oq->orWhere('customer_name', 'like', "%{$escapedRaw}%")
                                ->orWhere('customer_phone', 'like', "%{$escapedRaw}%")
                                ->orWhereHas('items', function ($iq) use ($escapedRaw, $escapedClean) {
                                    $iq->where('product_name', 'like', "%{$escapedRaw}%")
                                        ->orWhere('product_code', 'like', "%{$escapedRaw}%")
                                        ->orWhere('barcode', 'like', "%{$escapedRaw}%");

                                    if ($escapedClean !== '' && $escapedClean !== $escapedRaw) {
                                        $iq->orWhere('product_name', 'like', "%{$escapedClean}%")
                                            ->orWhere('product_code', 'like', "%{$escapedClean}%")
                                            ->orWhere('barcode', 'like', "%{$escapedClean}%");
                                    }
                                });
                        });
                });
            }

            $assignments = $query->orderBy('updated_at', 'desc')->get();

            $formattedAssignments = $assignments->map(function ($assignment) {
                $order = $assignment->order;

                $orderItems = $order?->items ?? collect();

                $assignedDriverId = $assignment->assigned_driver_user_id
                    ? (int) $assignment->assigned_driver_user_id
                    : null;

                $installationItemsCount = 0;
                $unassignedInstallationCount = 0;
                $visibleItems = collect();

                foreach ($orderItems as $item) {
                    $isInstall = $this->isInstallationItem($item);

                    if ($isInstall) {
                        $installationItemsCount++;
                    }

                    $isAssignedToThisDriver = $assignedDriverId !== null
                        && (int) $item->delivered_by === $assignedDriverId;

                    // Hide installation items not assigned to this driver.
                    if ($isInstall && !$isAssignedToThisDriver) {
                        $unassignedInstallationCount++;
                        continue;
                    }

                    $visibleItems->push($item);
                }

                $partialStatuses = [
                    'partialy_deliverd',
                    'partially_delivered',
                    'partial_assigned_driver',
                ];

                $partialDelivery = $unassignedInstallationCount > 0
                    || in_array($order?->status, $partialStatuses, true)
                    || in_array($assignment->order_status, $partialStatuses, true);

                // VS verification counts
                $vsItemsCount = 0;
                $verifiedVsItemsCount = 0;

                foreach ($orderItems as $item) {
                    if ($this->isVirtualStockItem($item)) {
                        $vsItemsCount++;

                        if ((bool) ($item->is_vs_verified ?? false)) {
                            $verifiedVsItemsCount++;
                        }
                    }
                }

                $hasVs = $vsItemsCount > 0;

                $allVsVerified = $hasVs
                    && $verifiedVsItemsCount === $vsItemsCount;

                $paymentStatus = $assignment->payment_status
                    ?: ($order?->payment?->payment_status
                        ?: ($order?->payment_status ?: 'pending'));

                $paymentMethod = $assignment->payment_method
                    ?: ($order?->payment?->payment_method
                        ?: ($order?->payment_method ?: 'N/A'));

                $totalAmount = $order
                    ? (float) (
                        $order->payment?->total_price ?: $order->total_amount
                    )
                    : 0.00;

                $collectedAmount = $assignment->collected_amount !== null
                    ? (float) $assignment->collected_amount
                    : (
                        $order && $order->payment
                        ? (float) $order->payment->paid_amount
                        : (float) ($order?->collected_amount ?? 0)
                    );

                $outstandingAmount = $order && $order->payment
                    ? (float) $order->payment->total_outstanding
                    : max(0.00, $totalAmount - $collectedAmount);

                $currency = $order?->payment?->currency ?: 'QAR';

                $isBagVerified = (bool) (
                    $assignment->is_bag_verified
                    ?? $order?->is_bag_verified
                    ?? false
                );

                return [
                    'order_number' => $assignment->order_number,

                    // Customer details from orders table
                    'customer_name' => $order?->customer_name,
                    'customer_phone' => $order?->customer_phone,

                    // Delivery location coordinates
                    'latitude' => $order?->latitude,
                    'longitude' => $order?->longitude,

                    'zone' => $assignment->zone,
                    'order_status' => $assignment->order_status,
                    'partial_delivery' => $partialDelivery,
                    'has_installation' => $installationItemsCount > 0,
                    'all_vs_verified' => $allVsVerified,

                    'payment_status' => $paymentStatus,
                    'payment_method' => $paymentMethod,
                    'total_amount' => $totalAmount,
                    'collected_amount' => $collectedAmount,
                    'outstanding_amount' => $outstandingAmount,
                    'currency' => $currency,

                    'bag_count' => (int) ($order?->bag_count ?? 0),
                    'items_count' => $visibleItems->count(),
                    'product_tag' => $this->getOrderProductTag($order),
                    'is_bag_verified' => $isBagVerified,

                    'items' => $visibleItems->map(function ($item) {
                        return [
                            'product_code' => $item->product_code,
                            'barcode' => $item->barcode,
                            'product_name' => $item->product_name,
                            'product_tag' => $this->getProductTag($item),
                            'quantity' => (int) $item->quantity,
                            'status' => $item->status,
                            'is_vs_verified' => (bool) (
                                $item->is_vs_verified ?? false
                            ),
                            'is_installable' => (bool) (
                                $item->is_installable ?? false
                            ) || $this->isInstallationItem($item),
                        ];
                    })->values(),
                ];
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Assigned driver orders retrieved successfully.',
                'count' => $formattedAssignments->count(),
                'data' => $formattedAssignments->values(),
            ], 200);

        } catch (\Exception $e) {
            Log::error('Get Assigned Driver List Error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve assigned driver orders.',
            ], 500);
        }
    }

    /**
     * Driver accepts an order.
     * Route: POST /api/orders/driver/accepted
     */
    public function orderAccepted(Request $request): JsonResponse
    {
        return $this->processDriverStatusUpdate($request, 'accepted', 'driver_order_accepted');
    }

    /**
     * Driver unaccepts an order assignment.
     * Route: POST /api/orders/driver/unaccepted
     */
    public function orderUnaccepted(Request $request): JsonResponse
    {
        return $this->processDriverStatusUpdate($request, 'assigned', 'driver_order_unaccepted');
    }

    /**
     * General status update endpoint for driver.
     * Route: POST /api/orders/driver/update-status
     */
    public function updateDriverStatus(Request $request): JsonResponse
    {
        $rawJson = json_decode($request->getContent(), true) ?? [];
        $status = $request->input('status')
            ?? ($rawJson['status'] ?? null)
            ?? $request->input('driver_status')
            ?? ($rawJson['driver_status'] ?? null);

        if (!$status || !in_array($status, ['assigned', 'accepted', 'started', 'delivered', 'cancelled', 'refund', 'exchange', 'flagged'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'The status field is required and must be one of: assigned, accepted, started, delivered, cancelled, refund, exchange, flagged.'
            ], 422);
        }

        return $this->processDriverStatusUpdate($request, $status, 'driver_status_updated');
    }

    /**
     * Driver starts delivery for order(s).
     * Rule: All items in the order(s) MUST be packer verified before starting delivery.
     * Route: POST /api/orders/driver/start-delivery
     * Route: POST /api/orders/driver/start
     */
    public function startDelivery(Request $request): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            // Collect order numbers / IDs from input (handles single string, array, order_number, order_numbers, order_id, order_ids)
            $orderNumbersInput = $request->input('order_numbers') ?? ($rawJson['order_numbers'] ?? null);
            $orderNumberInput = $request->input('order_number') ?? ($rawJson['order_number'] ?? null);
            $orderIdsInput = $request->input('order_ids') ?? ($rawJson['order_ids'] ?? null);
            $orderIdInput = $request->input('order_id') ?? ($rawJson['order_id'] ?? null);

            $orderList = [];

            if (is_array($orderNumbersInput)) {
                $orderList = array_merge($orderList, $orderNumbersInput);
            } elseif (is_array($orderNumberInput)) {
                $orderList = array_merge($orderList, $orderNumberInput);
            } elseif (!empty($orderNumberInput)) {
                $orderList[] = $orderNumberInput;
            }

            if (is_array($orderIdsInput)) {
                $orderList = array_merge($orderList, $orderIdsInput);
            } elseif (is_array($orderIdInput)) {
                $orderList = array_merge($orderList, $orderIdInput);
            } elseif (!empty($orderIdInput)) {
                $orderList[] = $orderIdInput;
            }

            $orderList = array_values(array_unique(array_filter($orderList)));

            if (empty($orderList)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The order_number or order_id parameter is required.',
                ], 422);
            }

            // Validate bag verification for ALL requested orders before starting delivery
            $unverifiedOrders = [];

            foreach ($orderList as $numOrId) {
                $numOrIdStr = trim((string) $numOrId);
                $cleanNum = ltrim($numOrIdStr, '#');

                $order = Order::with(['items', 'payment'])
                    ->where('order_number', $numOrIdStr)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->orWhere('id', $numOrIdStr)
                    ->first();

                if (!$order) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Order '{$numOrIdStr}' not found.",
                    ], 404);
                }

                // Sync latest payment status and payment type directly from Shopify
                $this->syncOrderPaymentFromShopify($order);

                // Check if all items in this order are packer verified
                $unverifiedItems = $order->items->filter(function ($item) {
                    return !$item->is_packer_verified;
                });

                if ($unverifiedItems->isNotEmpty()) {
                    $unverifiedOrders[] = [
                        'order_number' => $order->order_number,
                        'order_id' => $order->id,
                        'product_tag' => $this->getOrderProductTag($order),
                        'total_items' => $order->items->count(),
                        'unverified_items_count' => $unverifiedItems->count(),
                        'unverified_items' => $unverifiedItems->map(fn($item) => [
                            'item_id' => $item->id,
                            'product_name' => $item->product_name,
                            'barcode' => $item->barcode,
                            'product_tag' => $this->getProductTag($item),
                            'is_packer_verified' => false,
                        ])->values(),
                    ];
                }
            }

            if (!empty($unverifiedOrders)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cannot start delivery. One or more orders have unverified bags/items. Please verify all bags/items before starting delivery.',
                    'unverified_orders_count' => count($unverifiedOrders),
                    'unverified_orders' => $unverifiedOrders,
                ], 400);
            }

            // All orders are verified! Proceed to update status to 'started' / 'out_for_delivery'
            $updatedAssignments = [];
            $errors = [];

            foreach ($orderList as $numOrId) {
                $subRequest = new Request(['order_number' => (string) $numOrId]);
                $res = $this->processDriverStatusUpdate($subRequest, 'started', 'driver_start_delivery');
                $resData = json_decode($res->getContent(), true);

                if (isset($resData['status']) && $resData['status'] === 'success') {
                    $updatedAssignments[] = $resData['data'];
                } else {
                    $errors[] = $resData['message'] ?? "Failed to start delivery for order {$numOrId}";
                }
            }

            if (empty($updatedAssignments)) {
                return response()->json([
                    'status' => 'error',
                    'message' => $errors[0] ?? 'Failed to start delivery for specified order(s).',
                ], 400);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Delivery started successfully for ' . count($updatedAssignments) . ' order(s).',
                'count' => count($updatedAssignments),
                'data' => count($updatedAssignments) === 1 ? $updatedAssignments[0] : $updatedAssignments,
            ], 200);

        } catch (Exception $e) {
            Log::error('Start Delivery Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to start delivery: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Mark order as delivered.
     * Route: POST /api/orders/driver/delivered
     */
    public function orderDelivered(Request $request): JsonResponse
    {
        return $this->processDriverStatusUpdate($request, 'delivered', 'driver_order_delivered');
    }

    /**
     * Mark Order as Delivered with Collected Amount and Payment Method.
     * Route: POST /api/orders/driver/mark-as-delivered
     * Route: POST /api/orders/driver/mark-delivered
     */
    public function markAsDelivered(Request $request): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            $orderNumberRaw = $request->input('order_number') ?? ($rawJson['order_number'] ?? '');
            if (is_array($orderNumberRaw)) {
                $orderNumberRaw = $orderNumberRaw[0] ?? '';
            }
            $orderNumber = trim((string) $orderNumberRaw);
            $orderId = $request->input('order_id') ?? ($rawJson['order_id'] ?? null);
            $assignmentId = $request->input('assignment_id') ?? ($rawJson['assignment_id'] ?? null);

            // Payment & Delivery inputs
            $paymentMethod = $request->input('payment_method')
                ?? ($rawJson['payment_method'] ?? null)
                ?? $request->input('payment_type')
                ?? ($rawJson['payment_type'] ?? 'cash');

            $paymentStatus = $request->input('payment_status')
                ?? ($rawJson['payment_status'] ?? 'paid');

            $amountInput = $request->input('amount')
                ?? ($rawJson['amount'] ?? null)
                ?? $request->input('collected_amount')
                ?? ($rawJson['collected_amount'] ?? null)
                ?? $request->input('total_amount')
                ?? ($rawJson['total_amount'] ?? null);

            $notes = $request->input('notes') ?? ($rawJson['notes'] ?? null);

            if (empty($orderNumber) && empty($orderId) && empty($assignmentId)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The order_number, order_id, or assignment_id parameter is required.',
                ], 422);
            }

            // Find Order
            $order = null;
            if (!empty($orderId)) {
                $order = Order::with('items')->find($orderId);
            } elseif (!empty($orderNumber)) {
                $cleanNum = ltrim($orderNumber, '#');
                $order = Order::with('items')
                    ->where('order_number', $orderNumber)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->orWhere('id', $orderNumber)
                    ->first();
            }

            // Find Driver Assignment
            $assignment = null;
            if (!empty($assignmentId)) {
                $assignment = OrderDriverAssigned::find($assignmentId);
            } elseif ($order) {
                $assignment = OrderDriverAssigned::where('order_id', $order->id)->first();
            } elseif (!empty($orderNumber)) {
                $cleanNum = ltrim($orderNumber, '#');
                $assignment = OrderDriverAssigned::where('order_number', $orderNumber)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->first();
            }

            if (!$order && $assignment) {
                $order = Order::with('items')->find($assignment->order_id);
            }

            if (!$order) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Order record not found.',
                ], 404);
            }

            $collectedAmount = !is_null($amountInput) ? (float) $amountInput : (float) $order->total_amount;

            $user = Auth::user();
            $driverUserId = $user ? $user->id : ($assignment ? $assignment->assigned_driver_user_id : null);
            $driverName = $user ? $user->name : ($assignment ? $assignment->driver_name : 'Driver User');

            // Validate VS verification, regular items picked & packed, and process delivery
            $deliveryResult = $this->validateAndProcessDeliveryCompletion(
                $order,
                $assignment,
                $driverUserId,
                $driverName,
                'driver_mark_as_delivered',
                [
                    'payment_method' => $paymentMethod,
                    'payment_status' => $paymentStatus,
                    'collected_amount' => $collectedAmount,
                ],
                $notes ? "Payment Method: {$paymentMethod}, Amount: {$collectedAmount}: {$notes}" : "Payment Method: {$paymentMethod}, Amount: {$collectedAmount}"
            );

            if ($deliveryResult instanceof JsonResponse) {
                return $deliveryResult;
            }

            $order = $deliveryResult['order'];
            $assignment = $deliveryResult['assignment'] ?? $assignment;

            $order->refresh();
            $bagCount = (int) ($order->bag_count ?? 0);
            $itemsCount = $order->items ? $order->items->count() : 0;
            $isPartial = ($order->status === 'partialy_deliverd');

            return response()->json([
                'status' => 'success',
                'message' => "Order {$order->order_number} marked as delivered successfully.",
                'data' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'status' => $order->status,
                    'order_status' => $order->status,
                    'product_tag' => $this->getOrderProductTag($order),
                    'driver_status' => 'delivered',
                    'partial_delivery' => $isPartial,
                    'is_partial_delivery' => $isPartial,
                    'has_installation' => $deliveryResult['has_installation'],
                    'installation_items_count' => $deliveryResult['installation_items_count'],
                    'delivered_items_count' => $deliveryResult['delivered_items_count'],
                    'vs_items_count' => $deliveryResult['vs_items_count'],
                    'regular_items_count' => $deliveryResult['regular_items_count'],
                    'bag_count' => $bagCount,
                    'items_count' => $itemsCount,
                    'total_items' => $itemsCount,
                    'payment' => [
                        'total_amount' => (float) $order->total_amount,
                        'collected_amount' => (float) $collectedAmount,
                        'payment_method' => $paymentMethod,
                        'payment_status' => $paymentStatus,
                    ],
                    'delivered_by' => [
                        'id' => $driverUserId ? (int) $driverUserId : null,
                        'name' => $driverName,
                        'delivered_at' => $order->delivered_at ? $order->delivered_at->toIso8601String() : null,
                    ],
                    'order' => $order->load('items'),
                ]
            ], 200);

        } catch (Exception $e) {
            Log::error('Mark As Delivered Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to mark order as delivered: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify Virtual Stock (VS) Item picked by Driver from Virtual Store.
     * Route: POST /api/mobile/orders/driver/verify-vs-item
     * Route: POST /api/mobile/orders/driver/verify-virtual-stock
     */
    public function verifyVsItem(Request $request): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            $orderNumberRaw = $request->input('order_number')
                ?? ($rawJson['order_number'] ?? null)
                ?? $request->input('order_id')
                ?? ($rawJson['order_id'] ?? null)
                ?? $request->input('assignment_id')
                ?? ($rawJson['assignment_id'] ?? null);

            if (is_array($orderNumberRaw)) {
                $orderNumberRaw = $orderNumberRaw[0] ?? '';
            }
            $orderIdentifier = trim((string) $orderNumberRaw);

            if (empty($orderIdentifier)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The order_number, order_id, or assignment_id parameter is required.',
                ], 422);
            }

            // Find Order
            $cleanNum = ltrim($orderIdentifier, '#');
            $order = Order::with('items')
                ->where('order_number', $orderIdentifier)
                ->orWhere('order_number', $cleanNum)
                ->orWhere('order_number', '#' . $cleanNum)
                ->orWhere('order_number', 'SO-' . $cleanNum)
                ->orWhere('id', $orderIdentifier)
                ->first();

            if (!$order) {
                // Try finding via assignment
                $assignment = OrderDriverAssigned::where('order_number', $orderIdentifier)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->orWhere('id', $orderIdentifier)
                    ->orWhere('order_id', $orderIdentifier)
                    ->first();

                if ($assignment) {
                    $order = Order::with('items')->find($assignment->order_id);
                }
            }

            if (!$order) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Order '{$orderIdentifier}' not found.",
                ], 404);
            }

            // Driver info
            $user = Auth::user();
            $driverUserId = $request->input('driver_user_id')
                ?? ($rawJson['driver_user_id'] ?? null)
                ?? $request->input('assigned_driver_user_id')
                ?? ($rawJson['assigned_driver_user_id'] ?? null)
                ?? $request->input('driver_id')
                ?? ($rawJson['driver_id'] ?? null)
                ?? $request->input('user_id')
                ?? ($rawJson['user_id'] ?? null)
                ?? ($user ? $user->id : null);

            $driverUser = $driverUserId ? User::find($driverUserId) : null;
            $driverName = $request->input('driver_name')
                ?? ($rawJson['driver_name'] ?? null)
                ?? $request->input('user_name')
                ?? ($rawJson['user_name'] ?? null)
                ?? ($driverUser ? $driverUser->name : ($user ? $user->name : 'Driver User'));

            // Find VS items in order
            $orderItems = $order->items;
            $vsItems = $orderItems->filter(fn($item) => $this->isVirtualStockItem($item));

            if ($vsItems->isEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Order {$order->order_number} does not contain any virtual stock items.",
                ], 400);
            }

            // Item identifier filter if passed
            $barcode = $request->input('barcode') ?? ($rawJson['barcode'] ?? null);
            $itemId = $request->input('order_item_id')
                ?? ($rawJson['order_item_id'] ?? null)
                ?? $request->input('item_id')
                ?? ($rawJson['item_id'] ?? null)
                ?? $request->input('line_item_id')
                ?? ($rawJson['line_item_id'] ?? null);
            $productCode = $request->input('product_code') ?? ($rawJson['product_code'] ?? null);

            $targetItems = collect();

            if (!empty($barcode) || !empty($itemId) || !empty($productCode)) {
                $matchedItem = $orderItems->first(function ($item) use ($barcode, $itemId, $productCode) {
                    if (!empty($itemId) && ((string) $item->id === (string) $itemId || (string) $item->line_item_id === (string) $itemId)) {
                        return true;
                    }
                    if (!empty($barcode) && strcasecmp(trim((string) $item->barcode), trim((string) $barcode)) === 0) {
                        return true;
                    }
                    if (!empty($productCode) && strcasecmp(trim((string) $item->product_code), trim((string) $productCode)) === 0) {
                        return true;
                    }
                    return false;
                });

                if (!$matchedItem) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Specified item not found in order ' . $order->order_number,
                    ], 404);
                }

                if (!$this->isVirtualStockItem($matchedItem)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Item '{$matchedItem->product_name}' is not a virtual stock item.",
                    ], 400);
                }

                $targetItems->push($matchedItem);
            } else {
                // If no specific item passed, verify all unverified VS items in this order
                $unverifiedVs = $vsItems->filter(fn($item) => !$item->is_vs_verified);
                $targetItems = $unverifiedVs->isNotEmpty() ? $unverifiedVs : $vsItems;
            }

            $verifiedItemsList = [];
            foreach ($targetItems as $item) {
                $updateData = [
                    'is_vs_verified' => true,
                    'vs_verified_by' => $driverUserId,
                    'vs_verified_user_name' => $driverName,
                    'vs_verified_at' => now(),
                ];

                // If item was not marked picked yet, mark it picked since driver picked it from virtual store
                if (in_array(strtolower(trim((string) $item->status)), ['pending', 'assigned', 'ready_to_pick', 'unpicked', ''], true)) {
                    $updateData['status'] = 'picked';
                    $updateData['picked_by'] = $item->picked_by ?: $driverUserId;
                    $updateData['picked_user_name'] = $item->picked_user_name ?: $driverName;
                    $updateData['picked_at'] = $item->picked_at ?: now();
                }

                $item->update($updateData);

                $verifiedItemsList[] = [
                    'item_id' => $item->id,
                    'line_item_id' => $item->line_item_id,
                    'product_name' => $item->product_name,
                    'product_code' => $item->product_code,
                    'barcode' => $item->barcode,
                    'status' => $item->status,
                    'is_vs_verified' => true,
                    'vs_verified_by' => $driverUserId,
                    'vs_verified_user_name' => $driverName,
                    'vs_verified_at' => $item->vs_verified_at ? $item->vs_verified_at->toIso8601String() : now()->toIso8601String(),
                ];
            }

            // Reload order items
            $order->refresh();
            $freshVsItems = $order->items->filter(fn($item) => $this->isVirtualStockItem($item));
            $totalVsCount = $freshVsItems->count();
            $verifiedVsCount = $freshVsItems->where('is_vs_verified', true)->count();
            $allVsVerified = ($totalVsCount > 0 && $verifiedVsCount === $totalVsCount);

            // Audit log
            OrderStatusLog::create([
                'order_id' => $order->id,
                'user_id' => $driverUserId,
                'user_name' => $driverName,
                'action' => 'driver_verify_vs_item',
                'old_status' => $order->status,
                'new_status' => $order->status,
                'notes' => "Driver {$driverName} verified " . count($verifiedItemsList) . " virtual stock item(s) picked from virtual store.",
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Virtual stock item verified successfully.',
                'data' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'vs_items_count' => $totalVsCount,
                    'verified_vs_items_count' => $verifiedVsCount,
                    'remaining_unverified_count' => $totalVsCount - $verifiedVsCount,
                    'all_vs_verified' => $allVsVerified,
                    'verified_items' => $verifiedItemsList,
                ],
            ], 200);

        } catch (Exception $e) {
            Log::error('Verify VS Item Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to verify virtual stock item: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Flag a delivery order with issue reason, uploaded file/photo, and comment.
     * Route: POST /api/orders/driver/flag
     * Route: POST /api/orders/driver/flag-delivery
     */
    public function flagDelivery(Request $request): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            $orderNumberRaw = $request->input('order_number') ?? ($rawJson['order_number'] ?? '');
            if (is_array($orderNumberRaw)) {
                $orderNumberRaw = $orderNumberRaw[0] ?? '';
            }
            $orderNumber = trim((string) $orderNumberRaw);
            $orderId = $request->input('order_id') ?? ($rawJson['order_id'] ?? null);
            $assignmentId = $request->input('assignment_id') ?? ($rawJson['assignment_id'] ?? null);

            $orderItemId = $request->input('order_item_id') ?? ($rawJson['order_item_id'] ?? null) ?? $request->input('item_id') ?? ($rawJson['item_id'] ?? null);
            $lineItemId = $request->input('line_item_id') ?? ($rawJson['line_item_id'] ?? null);

            $reason = strtolower(trim((string) (
                $request->input('reason')
                ?? ($rawJson['reason'] ?? null)
                ?? $request->input('issue_type')
                ?? ($rawJson['issue_type'] ?? null)
                ?? $request->input('flag_reason')
                ?? ($rawJson['flag_reason'] ?? 'damaged')
            )));

            $comment = trim((string) (
                $request->input('comment')
                ?? ($rawJson['comment'] ?? null)
                ?? $request->input('notes')
                ?? ($rawJson['notes'] ?? '')
            ));

            if (empty($orderNumber) && empty($orderId) && empty($assignmentId)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The order_number, order_id, or assignment_id parameter is required.',
                ], 422);
            }

            // Find Order
            $order = null;
            if (!empty($orderId)) {
                $order = Order::with('items')->find($orderId);
            } elseif (!empty($orderNumber)) {
                $cleanNum = ltrim($orderNumber, '#');
                $order = Order::with('items')
                    ->where('order_number', $orderNumber)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->orWhere('id', $orderNumber)
                    ->first();
            }

            // Find Driver Assignment
            $assignment = null;
            if (!empty($assignmentId)) {
                $assignment = OrderDriverAssigned::find($assignmentId);
            } elseif ($order) {
                $assignment = OrderDriverAssigned::where('order_id', $order->id)->first();
            } elseif (!empty($orderNumber)) {
                $cleanNum = ltrim($orderNumber, '#');
                $assignment = OrderDriverAssigned::where('order_number', $orderNumber)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->first();
            }

            if (!$order && $assignment) {
                $order = Order::with('items')->find($assignment->order_id);
            }

            if (!$order) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Order record not found.',
                ], 404);
            }

            // Target order item if specified, or first item
            $targetItem = null;
            if ($orderItemId) {
                $targetItem = $order->items->where('id', $orderItemId)->first();
            } elseif ($lineItemId) {
                $targetItem = $order->items->where('line_item_id', $lineItemId)->first();
            }

            if (!$targetItem && $order->items->isNotEmpty()) {
                $targetItem = $order->items->first();
            }

            // File / Photo Upload Handling
            $photoUrl = $request->input('photo_url') ?? ($rawJson['photo_url'] ?? null);

            $fileKey = null;
            if ($request->hasFile('file')) {
                $fileKey = 'file';
            } elseif ($request->hasFile('photo')) {
                $fileKey = 'photo';
            } elseif ($request->hasFile('image')) {
                $fileKey = 'image';
            } elseif ($request->hasFile('attachment')) {
                $fileKey = 'attachment';
            }

            if ($fileKey && $request->file($fileKey)->isValid()) {
                $uploadedFile = $request->file($fileKey);
                $uploadDir = public_path('uploads/delivery_flags');
                if (!file_exists($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                $extension = $uploadedFile->getClientOriginalExtension() ?: 'jpg';
                $filename = 'flag_' . $order->order_number . '_' . time() . '_' . substr(md5(uniqid()), 0, 6) . '.' . $extension;
                $uploadedFile->move($uploadDir, $filename);
                $photoUrl = url('uploads/delivery_flags/' . $filename);
            }

            // Determine user
            $user = Auth::user();
            $driverUserId = $user ? $user->id : ($assignment ? $assignment->assigned_driver_user_id : $request->input('user_id'));
            $driverName = $user ? $user->name : ($assignment ? $assignment->driver_name : ($request->input('user_name') ?? 'Driver User'));

            // 1. Create OrderItemDiscrepancy record
            $discrepancy = OrderItemDiscrepancy::create([
                'order_id' => $order->id,
                'order_item_id' => $targetItem ? $targetItem->id : ($order->items->first()?->id ?? $order->id),
                'user_id' => $driverUserId,
                'user_name' => $driverName,
                'issue_type' => $reason,
                'comment' => $comment,
                'status' => 'open',
                'photo_url' => $photoUrl,
            ]);

            // 2. Mark item as flagged
            if ($targetItem) {
                $targetItem->update([
                    'is_flagged' => true,
                    'flag_reason' => $reason,
                ]);
            } else {
                foreach ($order->items as $item) {
                    $item->update([
                        'is_flagged' => true,
                        'flag_reason' => $reason,
                    ]);
                }
            }

            // 3. Update Driver Assignment driver_status to 'flagged'
            if ($assignment) {
                $assignment->update([
                    'driver_status' => 'flagged',
                    'order_status' => 'flagged',
                ]);
            }

            // 4. Update Order status
            $oldOrderStatus = $order->status;
            $order->update([
                'status' => 'flagged',
            ]);

            // 5. Log audit trail
            OrderStatusLog::create([
                'order_id' => $order->id,
                'order_item_id' => $targetItem ? $targetItem->id : null,
                'user_id' => $driverUserId,
                'user_name' => $driverName,
                'action' => 'driver_flagged_order',
                'old_status' => $oldOrderStatus,
                'new_status' => 'flagged',
                'notes' => "Order flagged by driver {$driverName}. Reason: {$reason}. Comment: {$comment}",
            ]);

            return response()->json([
                'status' => 'success',
                'message' => "Order {$order->order_number} flagged successfully.",
                'data' => [
                    'discrepancy_id' => $discrepancy->id,
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'product_tag' => $targetItem ? $this->getProductTag($targetItem) : $this->getOrderProductTag($order),
                    'order_item_id' => $targetItem ? $targetItem->id : null,
                    'product_name' => $targetItem ? $targetItem->product_name : null,
                    'reason' => $reason,
                    'comment' => $comment,
                    'photo_url' => $photoUrl,
                    'status' => 'flagged',
                    'reported_by' => [
                        'id' => $driverUserId ? (int) $driverUserId : null,
                        'name' => $driverName,
                    ],
                    'created_at' => $discrepancy->created_at ? $discrepancy->created_at->toIso8601String() : null,
                    'discrepancy' => $discrepancy,
                ]
            ], 200);

        } catch (Exception $e) {
            Log::error('Flag Delivery Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to flag delivery order: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get list of delivery order discrepancies / flags.
     * Route: GET /api/orders/driver/discrepancies/{driver_user_id?}
     * Route: GET /api/orders/driver/flagged-orders/{driver_user_id?}
     */
    public function getDeliveryDiscrepancies(Request $request, $driver_user_id = null): JsonResponse
    {
        try {
            $driverId = $driver_user_id
                ?? $request->input('driver_user_id')
                ?? $request->query('driver_user_id');

            $query = OrderItemDiscrepancy::with(['order.items', 'orderItem', 'user']);

            if (!empty($driverId)) {
                $query->where('user_id', $driverId);
            }

            $discrepancies = $query->orderBy('created_at', 'desc')->get();

            $formatted = $discrepancies->map(function ($disc) {
                $order = $disc->order;
                return [
                    'id' => $disc->id,
                    'order_id' => $disc->order_id,
                    'order_number' => $order ? $order->order_number : null,
                    'order_item_id' => $disc->order_item_id,
                    'product_name' => $disc->orderItem ? $disc->orderItem->product_name : null,
                    'product_tag' => $disc->orderItem ? $this->getProductTag($disc->orderItem) : null,
                    'reason' => $disc->issue_type,
                    'comment' => $disc->comment,
                    'photo_url' => $disc->photo_url,
                    'status' => $disc->status,
                    'reported_by' => [
                        'id' => $disc->user_id ? (int) $disc->user_id : null,
                        'name' => $disc->user_name ?? ($disc->user ? $disc->user->name : 'Driver User'),
                    ],
                    'created_at' => $disc->created_at ? $disc->created_at->toIso8601String() : null,
                    'order' => $order ? [
                        'id' => $order->id,
                        'order_number' => $order->order_number,
                        'customer_name' => $order->customer_name ?? 'N/A',
                        'customer_phone' => $order->customer_phone ?? 'N/A',
                        'delivery_address' => $order->delivery_address ?? 'N/A',
                        'product_tag' => $this->getOrderProductTag($order),
                        'status' => $order->status,
                        'bag_count' => (int) ($order->bag_count ?? 0),
                    ] : null,
                ];
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Delivery discrepancies retrieved successfully.',
                'count' => $formatted->count(),
                'data' => $formatted
            ], 200);

        } catch (Exception $e) {
            Log::error('Get Delivery Discrepancies Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve delivery discrepancies: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get list of flagged delivery orders for a driver user.
     * Route: GET /api/orders/driver/flagged/{driver_user_id?}
     * Route: GET /api/orders/driver/flagged-orders/{driver_user_id?}
     */
    public function getFlaggedOrders(Request $request, $driver_user_id = null): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            $driverId = $driver_user_id
                ?? $request->input('driver_user_id')
                ?? ($rawJson['driver_user_id'] ?? null)
                ?? $request->input('assigned_driver_user_id')
                ?? ($rawJson['assigned_driver_user_id'] ?? null)
                ?? $request->query('driver_user_id')
                ?? $request->query('assigned_driver_user_id');

            $query = OrderDriverAssigned::with(['order.items.installation', 'order.payment', 'driver'])
                ->where(function ($q) {
                    $q->where('driver_status', 'flagged')
                        ->orWhere('order_status', 'flagged')
                        ->orWhereHas('order', function ($oq) {
                            $oq->where('status', 'flagged')
                                ->orWhereHas('items', function ($iq) {
                                    $iq->where('is_flagged', true);
                                });
                        });
                });

            if (!empty($driverId)) {
                $driver = User::find($driverId);
                if (!$driver) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Driver user ID '{$driverId}' not found."
                    ], 404);
                }
                $query->where('assigned_driver_user_id', $driverId);
            }

            // Optional search by order_number (supports partial searches like "1", "12", "120", "1209")
            $search = trim((string) (
                $request->input('search')
                ?? ($rawJson['search'] ?? null)
                ?? $request->query('search', '')
            ));

            if ($search !== '') {
                $cleanSearch = trim(ltrim($search, '#'));

                $escapedRaw = addcslashes($search, '%_\\');
                $escapedClean = addcslashes($cleanSearch, '%_\\');

                $query->where(function ($q) use ($escapedRaw, $escapedClean) {
                    $q->where('order_number', 'like', "%{$escapedRaw}%");

                    if ($escapedClean !== '' && $escapedClean !== $escapedRaw) {
                        $q->orWhere('order_number', 'like', "%{$escapedClean}%");
                    }

                    $q->orWhereHas('order', function ($oq) use ($escapedRaw, $escapedClean) {
                        $oq->where('order_number', 'like', "%{$escapedRaw}%");

                        if ($escapedClean !== '' && $escapedClean !== $escapedRaw) {
                            $oq->orWhere('order_number', 'like', "%{$escapedClean}%");
                        }
                    });
                });
            }

            $assignments = $query->orderBy('updated_at', 'desc')->get();

            $formattedAssignments = $assignments->map(function ($assignment) {
                return $this->formatAssignmentData($assignment);
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Flagged delivery orders retrieved successfully.',
                'driver_user_id' => $driverId ? (int) $driverId : null,
                'count' => $formattedAssignments->count(),
                'data' => $formattedAssignments
            ], 200);

        } catch (Exception $e) {
            Log::error('Get Flagged Orders Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve flagged orders: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Mark order as cancelled by driver.
     * Route: POST /api/orders/driver/cancelled
     */
    public function orderCancelled(Request $request): JsonResponse
    {
        return $this->processDriverStatusUpdate($request, 'cancelled', 'driver_order_cancelled');
    }

    /**
     * Mark order for refund by driver.
     * Route: POST /api/orders/driver/refund
     */
    public function orderRefund(Request $request): JsonResponse
    {
        return $this->processDriverStatusUpdate($request, 'refund', 'driver_order_refund');
    }

    /**
     * Mark order for exchange by driver.
     * Route: POST /api/orders/driver/exchange
     */
    public function orderExchange(Request $request): JsonResponse
    {
        return $this->processDriverStatusUpdate($request, 'exchange', 'driver_order_exchange');
    }

    /**
     * Get assigned orders for driver (Flutter App API using driver user id).
     * Route: GET /api/orders/driver/assigned/{driver_user_id}
     */
    public function getAssignedOrders(Request $request, $driver_user_id): JsonResponse
    {
        try {
            $driver = User::find($driver_user_id);
            if (!$driver) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Driver user not found.'
                ], 404);
            }

            $query = OrderDriverAssigned::where('assigned_driver_user_id', $driver_user_id)
                ->with(['order.items.installation', 'order.payment', 'driver']);

            if ($request->has('driver_status')) {
                $query->where('driver_status', $request->query('driver_status'));
            }

            $assignments = $query->orderBy('updated_at', 'desc')->get();

            $formattedAssignments = $assignments->map(function ($assignment) {
                return $this->formatAssignmentData($assignment);
            });

            return response()->json([
                'status' => 'success',
                'driver_user_id' => (int) $driver_user_id,
                'driver_name' => $driver->name,
                'count' => $formattedAssignments->count(),
                'data' => $formattedAssignments
            ], 200);

        } catch (Exception $e) {
            Log::error('Get Assigned Orders Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve assigned orders: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get started delivery orders for a particular driver user.
     * Route: GET /api/orders/driver/started/{driver_user_id?}
     * Route: GET /api/orders/driver/started-orders/{driver_user_id?}
     */

    public function getStartedOrders(Request $request, $driver_user_id = null): JsonResponse
    {
        try {

            $driverId = $driver_user_id
                ?? $request->input('driver_user_id')
                ?? $request->input('assigned_driver_user_id')
                ?? $request->query('driver_user_id')
                ?? $request->query('assigned_driver_user_id');

            /*
            |--------------------------------------------------------------------------
            | Base Query
            |--------------------------------------------------------------------------
            */
            $query = OrderDriverAssigned::with([
                'order.items.installation',
                'order.payment',
                'driver'
            ])
                ->where('driver_status', 'started');

            /*
            |--------------------------------------------------------------------------
            | Driver Filter
            |--------------------------------------------------------------------------
            */
            if (!empty($driverId)) {

                $driver = User::find($driverId);

                if (!$driver) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Driver user ID '{$driverId}' not found."
                    ], 404);
                }

                $query->where('assigned_driver_user_id', $driverId);
            }

            /*
            |--------------------------------------------------------------------------
            | Search By Order Number Only
            |--------------------------------------------------------------------------
            */
            if ($request->filled('search')) {

                $search = trim($request->input('search'));

                $query->whereHas('order', function ($q) use ($search) {
                    $q->where('order_number', 'like', "%{$search}%");
                });
            }

            /*
            |--------------------------------------------------------------------------
            | Get Started Orders
            |--------------------------------------------------------------------------
            */
            $assignments = $query
                ->orderBy('started_at', 'desc')
                ->orderBy('updated_at', 'desc')
                ->get();

            /*
            |--------------------------------------------------------------------------
            | Format Assignment Data
            |--------------------------------------------------------------------------
            */
            $formattedAssignments = $assignments->map(function ($assignment) {
                return $this->formatAssignmentData($assignment);
            });

            /*
            |--------------------------------------------------------------------------
            | JSON Response
            |--------------------------------------------------------------------------
            */
            return response()->json([
                'status' => 'success',

                'message' => 'Started delivery orders retrieved successfully.',

                'driver_user_id' => $driverId ? (int) $driverId : null,

                'search' => $request->input('search', ''),

                'count' => $formattedAssignments->count(),

                'data' => $formattedAssignments
            ], 200);

        } catch (Exception $e) {

            Log::error('Get Started Delivery Orders Error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve started delivery orders: ' . $e->getMessage()
            ], 500);
        }
    }


    /**
     * Helper to process status updates consistently.
     */
    protected function processDriverStatusUpdate(Request $request, string $targetDriverStatus, string $actionName): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            $orderNumberRaw = $request->input('order_number') ?? ($rawJson['order_number'] ?? '');
            if (is_array($orderNumberRaw)) {
                $orderNumberRaw = $orderNumberRaw[0] ?? '';
            }
            $orderNumber = trim((string) $orderNumberRaw);
            $orderId = $request->input('order_id') ?? ($rawJson['order_id'] ?? null);
            $assignmentId = $request->input('assignment_id') ?? ($rawJson['assignment_id'] ?? null);
            $statusInput = $request->input('status') ?? ($rawJson['status'] ?? null) ?? $request->input('driver_status') ?? ($rawJson['driver_status'] ?? null);
            if (!empty($statusInput)) {
                $normalizedStatus = strtolower(trim((string) $statusInput));
                if (in_array($normalizedStatus, ['assigned', 'accepted', 'started', 'delivered', 'cancelled', 'refund', 'exchange', 'flagged'])) {
                    $targetDriverStatus = $normalizedStatus;
                }
            }

            $notes = $request->input('notes') ?? ($rawJson['notes'] ?? null) ?? $statusInput;

            $assignment = null;

            if (!empty($assignmentId)) {
                $assignment = OrderDriverAssigned::find($assignmentId);
            } elseif (!empty($orderId)) {
                $assignment = OrderDriverAssigned::where('order_id', $orderId)->first();
            } elseif (!empty($orderNumber)) {
                $cleanOrderNum = ltrim($orderNumber, '#');
                $assignment = OrderDriverAssigned::where('order_number', $orderNumber)
                    ->orWhere('order_number', $cleanOrderNum)
                    ->orWhere('order_number', '#' . $cleanOrderNum)
                    ->orWhere('order_number', 'SO-' . $cleanOrderNum)
                    ->first();
            }

            if (!$assignment) {
                $numOrIdStr = trim((string) ($orderNumber ?: $orderId));
                if (empty($numOrIdStr)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'The order_number or order_id parameter is required.'
                    ], 422);
                }

                $cleanNum = ltrim($numOrIdStr, '#');
                $order = Order::where('order_number', $numOrIdStr)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->orWhere('order_number', 'SO-' . $cleanNum)
                    ->orWhere('id', $numOrIdStr)
                    ->first();

                if (!$order) {
                    $order = Order::create([
                        'order_number' => $numOrIdStr,
                        'customer_name' => 'Guest Customer',
                        'total_amount' => 0.00,
                        'status' => $targetDriverStatus === 'delivered' ? 'delivered' : 'assigned_to_driver',
                    ]);
                }

                $user = Auth::user();
                $driverId = $request->input('assigned_driver_user_id')
                    ?? ($rawJson['assigned_driver_user_id'] ?? null)
                    ?? $request->input('driver_id')
                    ?? ($rawJson['driver_id'] ?? null)
                    ?? $request->input('driver_user_id')
                    ?? ($rawJson['driver_user_id'] ?? null)
                    ?? $request->input('user_id')
                    ?? ($rawJson['user_id'] ?? null)
                    ?? ($order->delivered_by ?: ($user ? $user->id : null));

                $driver = $driverId ? User::find($driverId) : null;
                if (!$driver) {
                    $driver = User::where('role', 'driver')->orWhere('role', 'Driver')->first();
                }

                $driverId = $driver ? $driver->id : null;
                $driverName = $driver ? $driver->name : ($order->delivered_user_name ?: 'Driver User');

                $assignment = OrderDriverAssigned::create([
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'assigned_driver_user_id' => $driverId,
                    'driver_name' => $driverName,
                    'order_status' => $targetDriverStatus === 'delivered' ? 'delivered' : $order->status,
                    'driver_status' => $targetDriverStatus,
                    'assigned_at' => now(),
                ]);
            }

            $oldDriverStatus = $assignment->driver_status;
            $assignment->driver_status = $targetDriverStatus;

            // Set corresponding timestamp
            $timestampColumn = "{$targetDriverStatus}_at";
            if (
                in_array($timestampColumn, [
                    'assigned_at',
                    'accepted_at',
                    'started_at',
                    'delivered_at',
                    'cancelled_at',
                    'refund_at',
                    'exchange_at'
                ])
            ) {
                $assignment->{$timestampColumn} = now();
            }

            if ($request->has('is_bag_verified')) {
                $bagVer = filter_var($request->input('is_bag_verified'), FILTER_VALIDATE_BOOLEAN);
                $assignment->is_bag_verified = $bagVer;
            }

            // Sync main order status & delivery fields
            $order = Order::with('payment')->find($assignment->order_id);
            if ($order && $request->has('is_bag_verified')) {
                $order->update(['is_bag_verified' => $assignment->is_bag_verified]);
            }
            $oldOrderStatus = $order ? $order->status : null;
            if ($order) {
                // Keep payment fields on assignment in sync with order / Shopify
                if ($order->payment) {
                    $assignment->payment_method = $order->payment->payment_method ?: ($order->payment_method ?: $assignment->payment_method);
                    $assignment->payment_status = $order->payment->payment_status ?: ($order->payment_status ?: $assignment->payment_status);
                    $assignment->collected_amount = $order->payment->paid_amount ?: ($order->collected_amount ?: $assignment->collected_amount);
                } elseif ($order->payment_method || $order->payment_status) {
                    $assignment->payment_method = $order->payment_method ?: $assignment->payment_method;
                    $assignment->payment_status = $order->payment_status ?: $assignment->payment_status;
                    $assignment->collected_amount = $order->collected_amount ?: $assignment->collected_amount;
                }

                if ($targetDriverStatus === 'delivered') {
                    $driverId = $assignment->assigned_driver_user_id ?: (auth()->id() ?: $order->delivered_by);
                    $driverName = $assignment->driver_name ?: (auth()->user()?->name ?: ($order->delivered_user_name ?: 'Driver User'));

                    $deliveryResult = $this->validateAndProcessDeliveryCompletion(
                        $order,
                        $assignment,
                        $driverId,
                        $driverName,
                        $actionName,
                        [
                            'payment_method' => $assignment->payment_method,
                            'payment_status' => $assignment->payment_status,
                            'collected_amount' => $assignment->collected_amount,
                        ],
                        $notes
                    );

                    if ($deliveryResult instanceof JsonResponse) {
                        return $deliveryResult;
                    }

                    $order = $deliveryResult['order'];
                    $assignment = $deliveryResult['assignment'] ?? $assignment;
                } else {
                    if ($targetDriverStatus === 'cancelled') {
                        $order->status = 'cancelled';
                    } elseif ($targetDriverStatus === 'refund') {
                        $order->status = 'refund';
                    } elseif ($targetDriverStatus === 'exchange') {
                        $order->status = 'exchange';
                    } elseif ($targetDriverStatus === 'started' || $targetDriverStatus === 'accepted') {
                        $order->status = 'out_for_delivery';
                    } elseif ($targetDriverStatus === 'assigned') {
                        $order->status = 'assigned_to_driver';
                    }

                    $order->save();
                    $assignment->order_status = $order->status;
                    $assignment->save();

                    // Log status change audit
                    OrderStatusLog::create([
                        'order_id' => $assignment->order_id,
                        'user_id' => auth()->id() ?? $assignment->assigned_driver_user_id,
                        'user_name' => auth()->user()?->name ?? ($assignment->driver_name ?? 'Driver'),
                        'action' => $actionName,
                        'old_status' => $oldDriverStatus,
                        'new_status' => $targetDriverStatus,
                        'notes' => "Driver status updated to '{$targetDriverStatus}'" . (!empty($notes) ? ": {$notes}" : ""),
                    ]);
                }
            }

            $loadedAssignment = $assignment->load(['order.items', 'order.payment', 'driver']);

            return response()->json([
                'status' => 'success',
                'message' => "Driver status updated to '{$targetDriverStatus}' successfully.",
                'data' => $this->formatAssignmentData($loadedAssignment)
            ], 200);

        } catch (Exception $e) {
            Log::error("Process Driver Status Update Error ({$targetDriverStatus}): " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update driver status: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Helper to format driver assignment object for API responses.
     */



    protected function formatAssignmentData(OrderDriverAssigned $assignment): array
    {
        $order = $assignment->order;

        if ($order) {
            $order->loadMissing('payment');
            $order->loadMissing('items.installation');
        }

        // Use the orders table as the primary source for payment information.
        $paymentStatus = $order?->payment_status
            ?: ($order?->payment?->payment_status ?: 'pending');

        $paymentType = $order?->payment_method
            ?: ($order?->payment?->payment_method ?: 'N/A');

        $totalAmount = $order
            ? (float) ($order->total_amount ?? 0)
            : 0.00;

        $collectedAmount = $order
            ? (float) ($order->collected_amount ?? 0)
            : 0.00;

        $outstandingAmount = max(
            0.00,
            $totalAmount - $collectedAmount
        );

        $currency = $order?->payment?->currency ?: 'QAR';

        $bagCount = (int) ($order?->bag_count ?? 0);

        $orderItems = $order?->items ?? collect();

        $totalOrderItemsCount = $orderItems->count();

        $assignedDriverId = $assignment->assigned_driver_user_id
            ? (int) $assignment->assigned_driver_user_id
            : null;

        $installationItemsCount = 0;
        $unassignedInstallationCount = 0;
        $visibleItems = collect();

        foreach ($orderItems as $item) {
            $isInstall = $this->isInstallationItem($item);

            if ($isInstall) {
                $installationItemsCount++;
            }

            $isAssignedToThisDriver = $assignedDriverId !== null
                && (int) $item->delivered_by === $assignedDriverId;

            // Hide installation items not assigned to this driver.
            if ($isInstall && !$isAssignedToThisDriver) {
                $unassignedInstallationCount++;
                continue;
            }

            $visibleItems->push($item);
        }

        $partialStatuses = [
            'partialy_deliverd',
            'partially_delivered',
            'partial_assigned_driver',
        ];

        $isPartialDelivery = $unassignedInstallationCount > 0
            || in_array($order?->status, $partialStatuses, true)
            || in_array($assignment->order_status, $partialStatuses, true);

        // Count virtual stock (VS) items and verified VS items.
        $vsItemsCount = 0;
        $verifiedVsItemsCount = 0;

        foreach ($orderItems as $item) {
            if ($this->isVirtualStockItem($item)) {
                $vsItemsCount++;

                if ((bool) ($item->is_vs_verified ?? false)) {
                    $verifiedVsItemsCount++;
                }
            }
        }

        $hasVs = $vsItemsCount > 0;

        $allVsVerified = $hasVs
            && $verifiedVsItemsCount === $vsItemsCount;

        $driverItemsCount = $visibleItems->count();

        $verifiedItemsCount = $visibleItems
            ->filter(fn($item) => (bool) $item->is_packer_verified)
            ->count();

        $isBagVerified = (bool) (
            $assignment->is_bag_verified
            ?? $order?->is_bag_verified
            ?? false
        );

        $discrepancy = $order
            ? OrderItemDiscrepancy::where('order_id', $order->id)
                ->latest()
                ->first()
            : null;

        // Main assignment response.
        $data = [
            'id' => $assignment->id,
            'order_id' => $assignment->order_id,
            'order_number' => $assignment->order_number,

            'assigned_driver_user_id' => $assignedDriverId,
            'driver_name' => $assignment->driver_name,
            'zone' => $assignment->zone,

            'order_status' => $assignment->order_status,
            'driver_status' => $assignment->driver_status,
            'partial_delivery' => $isPartialDelivery,

            'has_installation' => $installationItemsCount > 0,
            'installation_items_count' => $installationItemsCount,
            'unassigned_installation_items_count' => $unassignedInstallationCount,

            'has_vs' => $hasVs,
            'vs_items_count' => $vsItemsCount,
            'verified_vs_items_count' => $verifiedVsItemsCount,
            'all_vs_verified' => $allVsVerified,

            // Payment values come primarily from the orders table.
            'payment_status' => $paymentStatus,
            'payment_method' => $paymentType,
            'total_amount' => $totalAmount,
            'collected_amount' => $collectedAmount,
            'outstanding_amount' => $outstandingAmount,
            'currency' => $currency,

            'bag_count' => $bagCount,
            'items_count' => $driverItemsCount,
            'total_order_items' => $totalOrderItemsCount,

            'product_tag' => $this->getOrderProductTag($order),
            'verified_items_count' => $verifiedItemsCount,
            'is_bag_verified' => $isBagVerified,

            // Product items are returned directly, without a nested order object.
            'items' => $visibleItems->map(function ($item) {
                return [
                    'item_id' => $item->id,
                    'product_code' => $item->product_code,
                    'barcode' => $item->barcode,
                    'product_name' => $item->product_name,
                    'product_tag' => $this->getProductTag($item),
                    'quantity' => (int) $item->quantity,
                    'status' => $item->status,

                    'is_vs' => $this->isVirtualStockItem($item),
                    'is_vs_verified' => (bool) ($item->is_vs_verified ?? false),

                    'is_installable' => (bool) ($item->is_installable ?? false)
                        || $this->isInstallationItem($item),
                ];
            })->values(),
        ];

        // Include discrepancy details only when a discrepancy exists.
        if ($discrepancy) {
            $data['flag'] = [
                'discrepancy_id' => $discrepancy->id,
                'reason' => $discrepancy->issue_type,
                'comment' => $discrepancy->comment,
                'photo_url' => $discrepancy->photo_url,
                'status' => $discrepancy->status,
                'flagged_at' => $discrepancy->created_at?->toIso8601String(),
            ];
        }

        return $data;
    }




    /**
     * Helper to determine if an item is an installation item.
     */
    protected function isInstallationItem($item): bool
    {
        if (!$item) {
            return false;
        }

        $attributes = is_array($item) ? $item : $item->getAttributes();

        $truthy = static function ($value): bool {
            return in_array(
                strtolower(trim((string) $value)),
                ['1', 'true', 'yes'],
                true
            );
        };

        if (
            $truthy($attributes['is_installable'] ?? false) ||
            $truthy($attributes['is_installation'] ?? false) ||
            $truthy($attributes['installation_required'] ?? false)
        ) {
            return true;
        }

        if (is_object($item)) {
            if ($item->relationLoaded('installation')) {
                if (!empty($item->installation)) {
                    return true;
                }
            } elseif (method_exists($item, 'installation') && !empty($item->installation)) {
                return true;
            }
            if (!empty($item->is_installable)) {
                return true;
            }
        }

        $searchFields = [
            'product_name',
            'product_code',
            'barcode',
            'vendor',
            'vendor_name',
            'product_type',
            'item_type',
            'product_tags',
            'tags',
            'category',
            'type',
        ];

        $text = '';
        foreach ($searchFields as $field) {
            if (isset($attributes[$field])) {
                $text .= ' ' . strtolower((string) $attributes[$field]);
            }
        }

        return (bool) preg_match('/\binstallation\b|\binstallations\b/', $text);
    }

    /**
     * Helper to determine product_tag ('VS' or null) for an item
     */
    protected function getProductTag($item): ?string
    {
        $productTags = is_string($item) ? $item : ($item->product_tags ?? '');
        if (empty($productTags)) {
            return null;
        }

        $tags = array_map('trim', explode(',', (string) $productTags));
        foreach ($tags as $tag) {
            if (strcasecmp($tag, 'vs') === 0) {
                return 'VS';
            }
        }

        return null;
    }

    /**
     * Helper to determine order-level product_tag ('VS' if any item has VS tag, else null)
     */
    protected function getOrderProductTag($order): ?string
    {
        if (!$order) {
            return null;
        }

        $items = $order->relationLoaded('items') ? $order->items : ($order->items ?? null);
        if (!$items) {
            return null;
        }

        foreach ($items as $item) {
            if ($this->getProductTag($item) === 'VS') {
                return 'VS';
            }
        }

        return null;
    }

    /**
     * Helper to find order by ID or order_number.
     */
    protected function findOrder(array $validated): ?Order
    {
        $orderQuery = Order::query();
        if (!empty($validated['order_id'])) {
            $orderQuery->where('id', $validated['order_id']);
        } else {
            $orderQuery->where('order_number', $validated['order_number']);
        }
        return $orderQuery->first();
    }

    /**
     * Helper to determine if an item is a Virtual Stock (VS) item.
     */
    protected function isVirtualStockItem($item): bool
    {
        if (!$item) {
            return false;
        }

        $attributes = is_array($item) ? $item : $item->getAttributes();

        $truthy = static function ($value): bool {
            return in_array(
                strtolower(trim((string) $value)),
                ['1', 'true', 'yes'],
                true
            );
        };

        if (
            $truthy($attributes['is_virtual_stock'] ?? false) ||
            $truthy($attributes['is_vs'] ?? false)
        ) {
            return true;
        }

        // Check product_tags or tags
        $productTags = $attributes['product_tags'] ?? ($attributes['tags'] ?? '');
        if (!empty($productTags)) {
            $tagList = is_array($productTags) ? $productTags : explode(',', (string) $productTags);
            foreach ($tagList as $tag) {
                $trimmed = trim(strtolower((string) $tag));
                if (
                    in_array($trimmed, ['vs', 'virtual stock', 'virtual_stock'], true)
                    || preg_match('/\b(vs|virtual[\s_-]*stock)\b/i', $trimmed)
                ) {
                    return true;
                }
            }
        }

        $searchFields = [
            'product_name',
            'product_code',
            'barcode',
            'vendor',
            'vendor_name',
            'product_type',
            'item_type',
            'product_tags',
            'tags',
            'category',
            'type',
        ];

        $text = '';
        foreach ($searchFields as $field) {
            if (isset($attributes[$field])) {
                $text .= ' ' . strtolower((string) $attributes[$field]);
            }
        }

        return (bool) preg_match('/\bvirtual[\s_-]*stock\b|\bvs\b/', $text);
    }

    /**
     * Check if a regular item has been picked and packed.
     */
    protected function isItemPickedAndPacked($item, ?Order $order = null): bool
    {
        if (!$item) {
            return false;
        }

        $status = strtolower(trim((string) ($item->status ?? '')));

        // If already packed or delivered
        if (in_array($status, ['packed', 'delivered'], true)) {
            return true;
        }

        // If verified by packer or packed_at timestamp is present
        if (!empty($item->is_packer_verified) || !empty($item->packed_at)) {
            return true;
        }

        // If order itself is packed (bag_count > 0 or packed_at set) and item was picked
        if ($order && ($order->bag_count > 0 || !empty($order->packed_at)) && in_array($status, ['picked', 'packed'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Helper to validate and process delivery completion for mobile driver.
     * Rules:
     * 1. If order has Virtual Stock (VS) items: driver must verify that the item was picked from virtual store (is_vs_verified == true).
     * 2. All other regular items (non-installation, non-VS) must be picked and packed.
     * 3. Normal items and VS items are marked delivered with delivered_by and delivered_user_name.
     * 4. Installation items remaining are handled by the installation team and are NOT marked delivered.
     * 5. If order has installation items remaining, mark order status and assignment order_status as 'partialy_deliverd'.
     *    Otherwise, mark order status as 'delivered'.
     *
     * @return array|JsonResponse Array with updated data or JsonResponse on validation error
     */
    protected function validateAndProcessDeliveryCompletion(
        Order $order,
        ?OrderDriverAssigned $assignment,
        ?int $driverUserId,
        ?string $driverName,
        string $actionName = 'driver_mark_as_delivered',
        array $paymentData = [],
        ?string $notes = null
    ): array|JsonResponse {
        $order->loadMissing('items');
        $items = $order->items->reject(fn($item) => $item->status === 'cancelled');

        // Categorize items
        $installationItems = $items->filter(fn($item) => $this->isInstallationItem($item));
        $deliveryItems = $items->reject(fn($item) => $this->isInstallationItem($item)); // Normal items + VS items
        $vsItems = $deliveryItems->filter(fn($item) => $this->isVirtualStockItem($item));
        $regularItems = $deliveryItems->reject(fn($item) => $this->isVirtualStockItem($item));

        // 1. Virtual Stock Verification Check
        if ($vsItems->isNotEmpty()) {
            $unverifiedVsItems = $vsItems->filter(fn($item) => empty($item->is_vs_verified));
            if ($unverifiedVsItems->isNotEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Order {$order->order_number} cannot be delivered. All virtual stock items must be verified by the driver after being picked from the virtual store.",
                    'errors' => [
                        'virtual_stock' => "There are {$unverifiedVsItems->count()} unverified virtual stock item(s). Driver must verify each virtual stock item first.",
                    ],
                    'unverified_vs_items_count' => $unverifiedVsItems->count(),
                    'unverified_vs_items' => $unverifiedVsItems->map(fn($item) => [
                        'item_id' => $item->id,
                        'product_name' => $item->product_name,
                        'barcode' => $item->barcode,
                        'product_code' => $item->product_code,
                        'is_vs_verified' => false,
                    ])->values(),
                ], 400);
            }
        }

        // 2. Regular items picked and packed check
        if ($regularItems->isNotEmpty()) {
            $unpackedItems = $regularItems->filter(function ($item) use ($order) {
                return !$this->isItemPickedAndPacked($item, $order);
            });

            if ($unpackedItems->isNotEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Order {$order->order_number} cannot be delivered. All regular items must be picked and packed first.",
                    'errors' => [
                        'items' => "There are {$unpackedItems->count()} regular item(s) that are not picked and packed.",
                    ],
                    'unpacked_items_count' => $unpackedItems->count(),
                    'unpacked_items' => $unpackedItems->map(fn($item) => [
                        'item_id' => $item->id,
                        'product_name' => $item->product_name,
                        'barcode' => $item->barcode,
                        'product_code' => $item->product_code,
                        'status' => $item->status,
                        'is_packer_verified' => (bool) $item->is_packer_verified,
                    ])->values(),
                ], 400);
            }
        }

        // Determine target order status: partialy_deliverd if installation items remain, else delivered
        $hasInstallationRemaining = $installationItems->isNotEmpty();
        $targetOrderStatus = $hasInstallationRemaining ? 'partialy_deliverd' : 'delivered';

        $oldOrderStatus = $order->status;

        // 3. Update normal items + VS items to 'delivered'
        foreach ($deliveryItems as $item) {
            $item->update([
                'status' => 'delivered',
                'delivered_by' => $driverUserId,
                'delivered_user_name' => $driverName,
                'delivered_at' => now(),
            ]);
        }

        // 4. Update Main Order
        $orderUpdateData = [
            'status' => $targetOrderStatus,
            'delivered_by' => $driverUserId,
            'delivered_user_name' => $driverName,
            'delivered_at' => now(),
        ];
        if (!empty($paymentData['payment_method'])) {
            $orderUpdateData['payment_method'] = $paymentData['payment_method'];
        }
        if (!empty($paymentData['payment_status'])) {
            $orderUpdateData['payment_status'] = $paymentData['payment_status'];
        }
        if (isset($paymentData['collected_amount'])) {
            $orderUpdateData['collected_amount'] = $paymentData['collected_amount'];
        }
        $order->update($orderUpdateData);

        // 5. Update Driver Assignment Record
        if ($assignment) {
            $assignment->driver_status = 'delivered';
            $assignment->order_status = $targetOrderStatus;
            $assignment->delivered_at = now();
            if (!empty($paymentData['payment_method'])) {
                $assignment->payment_method = $paymentData['payment_method'];
            }
            if (!empty($paymentData['payment_status'])) {
                $assignment->payment_status = $paymentData['payment_status'];
            }
            if (isset($paymentData['collected_amount'])) {
                $assignment->collected_amount = $paymentData['collected_amount'];
            }
            $assignment->save();
        }

        // 6. Log Audit Status Change
        $noteText = $hasInstallationRemaining
            ? "Order marked as partially delivered ('{$targetOrderStatus}') by driver {$driverName}. Regular and VS items delivered; installation item(s) remain."
            : "Order marked as delivered by driver {$driverName}.";
        if (!empty($notes)) {
            $noteText .= " Notes: {$notes}";
        }

        OrderStatusLog::create([
            'order_id' => $order->id,
            'user_id' => $driverUserId,
            'user_name' => $driverName,
            'action' => $actionName,
            'old_status' => $oldOrderStatus,
            'new_status' => $targetOrderStatus,
            'notes' => $noteText,
        ]);

        // 7. Sync fulfillment to ERP or Shopify depending on ORDER_SYNC_MODE
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($order, $driverName, $targetOrderStatus, $actionName, $deliveryItems) {
            try {
                $deliveredItemIds = $deliveryItems->pluck('id')->toArray();
                $erpSync = app(\App\Services\ErpOrderSyncService::class);
                if ($erpSync->isErpMode()) {
                    $erpSync->pushDeliveryStatusToErp($order, [
                        'status' => $targetOrderStatus,
                        'delivered_by' => $driverName,
                        'item_ids' => $deliveredItemIds,
                        'action' => $actionName,
                    ]);
                } else {
                    app(\App\Services\ShopifyService::class)->syncOrderFulfillmentToShopify($order, [
                        'status' => $targetOrderStatus,
                        'delivered_by' => $driverName,
                        'item_ids' => $deliveredItemIds,
                        'action' => $actionName,
                    ]);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Post-delivery sync failed for order {$order->id}: " . $e->getMessage());
            }
        });

        return [
            'order' => $order->refresh(),
            'assignment' => $assignment ? $assignment->refresh() : null,
            'order_status' => $targetOrderStatus,
            'driver_status' => 'delivered',
            'has_installation' => $hasInstallationRemaining,
            'installation_items_count' => $installationItems->count(),
            'delivered_items_count' => $deliveryItems->count(),
            'vs_items_count' => $vsItems->count(),
            'regular_items_count' => $regularItems->count(),
        ];
    }

    /**
     * Verified Bags API
     * Returns verification status of order bags and items by order_number (or order_id).
     * If all items are verified, returns is_verified: true where verified_items_count == total_items.
     * Route: POST /api/orders/packer/verify-bags
     * Route: POST /api/orders/verify-bags
     * Route: GET /api/orders/verified-bags/{order_number?}
     */
    public function verifyBags(Request $request, $order_number = null)
    {
        $rawJson = json_decode($request->getContent(), true) ?? [];

        $orderNumStr = trim((string) (
            $request->input('order_number')
            ?? ($rawJson['order_number'] ?? null)
            ?? $order_number
            ?? $request->input('order_id')
            ?? ($rawJson['order_id'] ?? null)
            ?? ''
        ));

        if (empty($orderNumStr)) {
            return response()->json([
                'success' => false,
                'message' => 'The order_number parameter is required.',
            ], 422);
        }

        $cleanOrderNum = ltrim($orderNumStr, '#');

        $order = Order::with(['items.packerVerifiedUser', 'packerVerifications'])
            ->where('order_number', $orderNumStr)
            ->orWhere('order_number', $cleanOrderNum)
            ->orWhere('order_number', '#' . $cleanOrderNum)
            ->orWhere('id', $orderNumStr)
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => "Order number '{$orderNumStr}' not found.",
            ], 404);
        }

        $bagCount = (int) (
            $request->input('bag_count')
            ?? ($rawJson['bag_count'] ?? null)
            ?? $request->input('verified_bag_count')
            ?? ($rawJson['verified_bag_count'] ?? null)
            ?? $order->bag_count
            ?? 0
        );

        // On POST request, verify all items in the order and update bag_count
        if ($request->isMethod('post')) {
            $user = Auth::user();
            $userId = $user ? $user->id : ($request->input('user_id') ?? ($rawJson['user_id'] ?? null));
            $dbUser = $userId ? User::find($userId) : null;
            $userName = $user ? $user->name : ($dbUser ? $dbUser->name : 'Verifier User');

            foreach ($order->items as $item) {
                $item->update([
                    'is_packer_verified' => true,
                    'packer_verified_by' => $dbUser ? $dbUser->id : $item->packer_verified_by,
                    'packer_verified_user_name' => $item->packer_verified_user_name ?? $userName,
                    'packer_verified_at' => $item->packer_verified_at ?? now(),
                ]);
            }

            $orderUpdate = ['is_bag_verified' => true];
            if ($bagCount > 0) {
                $orderUpdate['bag_count'] = $bagCount;
            }
            $order->update($orderUpdate);

            OrderDriverAssigned::where('order_id', $order->id)
                ->orWhere('order_number', $order->order_number)
                ->update(['is_bag_verified' => true]);

            $order->refresh();
        }

        $totalItems = $order->items->count();
        $verifiedItemsCount = $order->items->where('is_packer_verified', true)->count();
        $remainingCount = $totalItems - $verifiedItemsCount;
        $isBagVerified = (bool) ($order->is_bag_verified ?? (($totalItems > 0) && ($verifiedItemsCount === $totalItems)));

        return response()->json([
            'success' => true,
            'message' => $isBagVerified
                ? "All {$totalItems} item(s) in Order {$order->order_number} are verified. Bag verification complete."
                : "{$verifiedItemsCount} of {$totalItems} item(s) verified for Order {$order->order_number}.",
            'data' => [
                'order_number' => $order->order_number,
                'order_id' => $order->id,
                'status' => $order->status,
                'product_tag' => $this->getOrderProductTag($order),
                'bag_count' => $bagCount,
                'verified_bag_count' => $bagCount,
                'items_count' => $totalItems,
                'total_items' => $totalItems,
                'verified_items_count' => $verifiedItemsCount,
                'remaining_unverified_items' => $remainingCount,
                'is_verified' => $isBagVerified,
                'is_all_items_verified' => $isBagVerified,
                'is_bag_verified' => $isBagVerified,
                'items' => $order->items->map(function ($item) {
                    return [
                        'item_id' => $item->id,
                        'line_item_id' => $item->line_item_id,
                        'product_name' => $item->product_name,
                        'barcode' => $item->barcode,
                        'product_tag' => $this->getProductTag($item),
                        'status' => $item->status,
                        'is_packer_verified' => (bool) $item->is_packer_verified,
                        'packer_verified_at' => $item->packer_verified_at ? $item->packer_verified_at->toIso8601String() : null,
                        'packer_verified_user' => $item->packer_verified_by ? [
                            'id' => (int) $item->packer_verified_by,
                            'name' => $item->packer_verified_user_name ?? 'Packer User',
                        ] : null,
                    ];
                })->values(),
            ],
        ]);
    }

    /**
     * Handle Partially Cancelled Orders.
     * Cancels specific item(s) from an order while driver is on the way,
     * recalculates remaining order total, logs discrepancy/audit,
     * notifies the driver, and ensures cancelled items cannot be delivered.
     *
     * Route: GET /api/mobile/driver/partially-cancelled
     * Route: POST /api/mobile/driver/partially-cancelled
     * Route: POST /api/orders/driver/partially-cancelled
     */
    public function PartiallyCancelledOrder(Request $request): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            $orderNumberRaw = $request->input('order_number')
                ?? ($rawJson['order_number'] ?? null);
            if (is_array($orderNumberRaw)) {
                $orderNumberRaw = $orderNumberRaw[0] ?? '';
            }
            $orderNumber = !empty($orderNumberRaw) ? trim((string) $orderNumberRaw) : null;
            $orderId = $request->input('order_id')
                ?? ($rawJson['order_id'] ?? null);

            $driverUserId = $request->input('driver_user_id')
                ?? ($rawJson['driver_user_id'] ?? null)
                ?? $request->input('driver_id')
                ?? ($rawJson['driver_id'] ?? null)
                ?? auth()->id();

            // Extract cancelled items identifiers
            $requestedLineItemIds = [];
            $requestedItemIds = [];
            $requestedBarcodes = [];

            // 1. Array of items e.g. cancelled_items = [ {...}, {...} ] or [ "id1", "id2" ]
            $cancelledItemsInput = $request->input('cancelled_items')
                ?? ($rawJson['cancelled_items'] ?? null)
                ?? $request->input('items')
                ?? ($rawJson['items'] ?? null);

            if (is_array($cancelledItemsInput)) {
                foreach ($cancelledItemsInput as $entry) {
                    if (is_array($entry)) {
                        if (!empty($entry['line_item_id'])) {
                            $requestedLineItemIds[] = (string) $entry['line_item_id'];
                        }
                        if (!empty($entry['item_id'])) {
                            $requestedItemIds[] = $entry['item_id'];
                        } elseif (!empty($entry['id'])) {
                            $requestedItemIds[] = $entry['id'];
                        }
                        if (!empty($entry['barcode'])) {
                            $requestedBarcodes[] = (string) $entry['barcode'];
                        }
                    } else {
                        $val = trim((string) $entry);
                        if (is_numeric($val) && strlen($val) > 8) {
                            $requestedLineItemIds[] = $val;
                        } elseif (is_numeric($val)) {
                            $requestedItemIds[] = (int) $val;
                        } else {
                            $requestedLineItemIds[] = $val;
                        }
                    }
                }
            }

            // 2. Direct single/array line_item_id(s)
            $lineItemId = $request->input('line_item_id') ?? ($rawJson['line_item_id'] ?? null);
            if (!empty($lineItemId)) {
                $requestedLineItemIds[] = (string) $lineItemId;
            }
            $lineItemIds = $request->input('line_item_ids') ?? ($rawJson['line_item_ids'] ?? null);
            if (is_array($lineItemIds)) {
                foreach ($lineItemIds as $lid) {
                    if (!empty($lid)) {
                        $requestedLineItemIds[] = (string) $lid;
                    }
                }
            }

            // 3. Direct single/array order_item_id(s)
            $orderItemId = $request->input('order_item_id')
                ?? ($rawJson['order_item_id'] ?? null)
                ?? $request->input('item_id')
                ?? ($rawJson['item_id'] ?? null);
            if (!empty($orderItemId)) {
                $requestedItemIds[] = $orderItemId;
            }
            $orderItemIds = $request->input('order_item_ids')
                ?? ($rawJson['order_item_ids'] ?? null)
                ?? $request->input('item_ids')
                ?? ($rawJson['item_ids'] ?? null);
            if (is_array($orderItemIds)) {
                foreach ($orderItemIds as $oid) {
                    if (!empty($oid)) {
                        $requestedItemIds[] = $oid;
                    }
                }
            }

            $requestedLineItemIds = array_values(array_unique(array_filter($requestedLineItemIds)));
            $requestedItemIds = array_values(array_unique(array_filter($requestedItemIds)));
            $requestedBarcodes = array_values(array_unique(array_filter($requestedBarcodes)));

            $reason = trim((string) (
                $request->input('reason')
                ?? ($rawJson['reason'] ?? null)
                ?? $request->input('cancellation_reason')
                ?? ($rawJson['cancellation_reason'] ?? null)
                ?? $request->input('comment')
                ?? ($rawJson['comment'] ?? null)
                ?? $request->input('notes')
                ?? ($rawJson['notes'] ?? 'Customer cancelled item(s) while order was out for delivery')
            ));

            // ========================================================
            // A. If GET request without cancellation inputs:
            //    Query partially cancelled orders
            // ========================================================
            $hasItemsToCancel = !empty($requestedLineItemIds) || !empty($requestedItemIds) || !empty($requestedBarcodes);

            if ($request->isMethod('get') && !$hasItemsToCancel) {
                $query = OrderDriverAssigned::with(['order.items', 'order.payment', 'driver'])
                    ->whereHas('order.items', function ($q) {
                        $q->where('status', 'cancelled');
                    });

                if (!empty($orderNumber) || !empty($orderId)) {
                    $numOrIdStr = trim((string) ($orderNumber ?: $orderId));
                    $cleanNum = ltrim($numOrIdStr, '#');
                    $query->where(function ($q) use ($numOrIdStr, $cleanNum) {
                        $q->where('order_number', $numOrIdStr)
                            ->orWhere('order_number', $cleanNum)
                            ->orWhere('order_number', '#' . $cleanNum)
                            ->orWhere('order_id', $numOrIdStr);
                    });
                } elseif (!empty($driverUserId)) {
                    $query->where('assigned_driver_user_id', $driverUserId);
                }

                $assignments = $query->orderBy('updated_at', 'desc')->get();

                $results = $assignments->map(function ($assignment) {
                    $order = $assignment->order;
                    $allItems = $order ? $order->items : collect();
                    $cancelledItems = $allItems->where('status', 'cancelled');
                    $remainingItems = $allItems->where('status', '!=', 'cancelled');

                    return [
                        'order_id' => $assignment->order_id,
                        'order_number' => $assignment->order_number,
                        'driver_status' => $assignment->driver_status,
                        'order_status' => $assignment->order_status,
                        'product_tag' => $this->getOrderProductTag($order),
                        'total_amount' => (float) ($order ? $order->total_amount : 0.00),
                        'cancelled_items_count' => $cancelledItems->count(),
                        'remaining_items_count' => $remainingItems->count(),
                        'cancelled_items' => $cancelledItems->map(fn($item) => [
                            'item_id' => $item->id,
                            'line_item_id' => $item->line_item_id,
                            'product_name' => $item->product_name,
                            'product_tag' => $this->getProductTag($item),
                            'quantity' => (int) $item->quantity,
                            'unit_price' => (float) $item->unit_price,
                            'status' => $item->status,
                            'flag_reason' => $item->flag_reason,
                        ])->values(),
                        'remaining_items' => $remainingItems->map(fn($item) => [
                            'item_id' => $item->id,
                            'line_item_id' => $item->line_item_id,
                            'product_name' => $item->product_name,
                            'product_tag' => $this->getProductTag($item),
                            'quantity' => (int) $item->quantity,
                            'unit_price' => (float) $item->unit_price,
                            'status' => $item->status,
                        ])->values(),
                        'assignment' => $this->formatAssignmentData($assignment),
                    ];
                });

                return response()->json([
                    'status' => 'success',
                    'message' => 'Partially cancelled orders retrieved successfully.',
                    'count' => $results->count(),
                    'data' => $results,
                ], 200);
            }

            // ========================================================
            // B. Process Partial Cancellation
            // ========================================================
            if (empty($orderNumber) && empty($orderId)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The order_number or order_id parameter is required.',
                ], 422);
            }

            $order = null;
            if (!empty($orderId)) {
                $order = Order::with(['items', 'payment'])->find($orderId);
            }
            if (!$order && !empty($orderNumber)) {
                $cleanNum = ltrim($orderNumber, '#');
                $order = Order::with(['items', 'payment'])
                    ->where('order_number', $orderNumber)
                    ->orWhere('order_number', $cleanNum)
                    ->orWhere('order_number', '#' . $cleanNum)
                    ->orWhere('order_number', 'SO-' . $cleanNum)
                    ->orWhere('id', $orderNumber)
                    ->first();
            }

            if (!$order) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Order not found for identifier '" . ($orderNumber ?: $orderId) . "'.",
                ], 404);
            }

            if (!$hasItemsToCancel) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Please provide line_item_id, line_item_ids, item_id, or cancelled_items to cancel.',
                    'available_items' => $order->items->map(fn($i) => [
                        'item_id' => $i->id,
                        'line_item_id' => $i->line_item_id,
                        'product_name' => $i->product_name,
                        'product_tag' => $this->getProductTag($i),
                        'status' => $i->status,
                    ])->values(),
                ], 422);
            }

            // Locate target items in order
            $targetItems = $order->items->filter(function ($item) use ($requestedLineItemIds, $requestedItemIds, $requestedBarcodes) {
                if (!empty($requestedLineItemIds) && in_array((string) $item->line_item_id, $requestedLineItemIds)) {
                    return true;
                }
                if (!empty($requestedItemIds) && in_array($item->id, $requestedItemIds)) {
                    return true;
                }
                if (!empty($requestedBarcodes) && in_array((string) $item->barcode, $requestedBarcodes)) {
                    return true;
                }
                return false;
            });

            if ($targetItems->isEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => "No matching items found in Order {$order->order_number} for specified identifiers.",
                    'requested_line_item_ids' => $requestedLineItemIds,
                    'requested_item_ids' => $requestedItemIds,
                    'available_items' => $order->items->map(fn($i) => [
                        'item_id' => $i->id,
                        'line_item_id' => $i->line_item_id,
                        'product_name' => $i->product_name,
                        'product_tag' => $this->getProductTag($i),
                        'status' => $i->status,
                    ])->values(),
                ], 404);
            }

            // Check if any requested item is already delivered
            $alreadyDeliveredItems = $targetItems->filter(fn($i) => $i->status === 'delivered');
            if ($alreadyDeliveredItems->isNotEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cannot cancel item(s) that have already been marked as delivered.',
                    'delivered_items' => $alreadyDeliveredItems->map(fn($i) => [
                        'item_id' => $i->id,
                        'product_name' => $i->product_name,
                        'product_tag' => $this->getProductTag($i),
                        'status' => $i->status,
                    ])->values(),
                ], 400);
            }

            // Find driver assignment
            $cleanNum = ltrim($order->order_number, '#');
            $assignment = OrderDriverAssigned::where('order_id', $order->id)
                ->orWhere('order_number', $order->order_number)
                ->orWhere('order_number', $cleanNum)
                ->orWhere('order_number', '#' . $cleanNum)
                ->first();

            $driverUserId = $assignment ? $assignment->assigned_driver_user_id : (auth()->id() ?: null);
            $driverName = $assignment ? $assignment->driver_name : (auth()->user()?->name ?? 'Driver User');

            // 1. Mark target items as cancelled & flagged
            $cancelledItemsData = [];
            foreach ($targetItems as $item) {
                $item->update([
                    'status' => 'cancelled',
                    'is_flagged' => true,
                    'flag_reason' => $reason,
                ]);

                // Create discrepancy record for driver and admin visibility
                OrderItemDiscrepancy::create([
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'user_id' => $driverUserId,
                    'user_name' => $driverName,
                    'issue_type' => 'partially_cancelled',
                    'comment' => "Customer cancelled this item while out for delivery. Reason: {$reason}",
                    'status' => 'cancelled',
                ]);

                $cancelledItemsData[] = [
                    'item_id' => $item->id,
                    'line_item_id' => $item->line_item_id,
                    'product_name' => $item->product_name,
                    'barcode' => $item->barcode,
                    'product_tag' => $this->getProductTag($item),
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'status' => 'cancelled',
                    'flag_reason' => $reason,
                ];
            }

            // 2. Recalculate Remaining Order Total
            $freshItems = OrderItem::where('order_id', $order->id)->get();
            $remainingDeliverableItems = $freshItems->where('status', '!=', 'cancelled');
            $allCancelledItems = $freshItems->where('status', 'cancelled');

            $originalTotalAmount = (float) $order->total_amount;
            $newRemainingTotalAmount = (float) $remainingDeliverableItems->sum(function ($item) {
                return (float) ($item->quantity * $item->unit_price);
            });
            $cancelledTotalAmount = (float) $allCancelledItems->sum(function ($item) {
                return (float) ($item->quantity * $item->unit_price);
            });

            $isAllItemsCancelled = $remainingDeliverableItems->isEmpty();

            // Update Order Record
            $oldOrderStatus = $order->status;
            if ($isAllItemsCancelled) {
                $order->status = 'cancelled';
            }
            $order->total_amount = $newRemainingTotalAmount;
            if ($order->collected_amount > $newRemainingTotalAmount) {
                $order->collected_amount = $newRemainingTotalAmount;
            }
            $order->save();

            // 3. Update Driver Assignment Record
            if ($assignment) {
                if ($isAllItemsCancelled) {
                    $assignment->order_status = 'cancelled';
                    $assignment->driver_status = 'cancelled';
                    $assignment->cancelled_at = now();
                } else {
                    $assignment->order_status = $order->status;
                    // Recalculate collected amount for driver collection if COD
                    if ($assignment->payment_method === 'cash' || str_contains(strtolower((string) $assignment->payment_method), 'cod')) {
                        $assignment->collected_amount = $newRemainingTotalAmount;
                    }
                }
                $assignment->save();
            }

            // 4. Update OrderPayment Record if exists
            if ($order->payment) {
                $order->payment->total_price = $newRemainingTotalAmount;
                $order->payment->total_outstanding = max(0.00, $newRemainingTotalAmount - (float) $order->payment->paid_amount);
                $order->payment->save();
            }

            $currency = $order->payment?->currency ?: 'QAR';

            // 5. Audit Log
            OrderStatusLog::create([
                'order_id' => $order->id,
                'user_id' => $driverUserId,
                'user_name' => $driverName,
                'action' => 'driver_partially_cancelled',
                'old_status' => $oldOrderStatus,
                'new_status' => $order->status,
                'notes' => "Order partially cancelled. Cancelled {$targetItems->count()} item(s). Original Total: {$originalTotalAmount} {$currency}, New Remaining Total: {$newRemainingTotalAmount} {$currency}. Reason: {$reason}",
            ]);

            // 6. Driver Notification Object
            $driverNotification = [
                'type' => 'partially_cancelled_alert',
                'title' => "Order {$order->order_number} Partially Cancelled",
                'message' => $isAllItemsCancelled
                    ? "Customer cancelled all items for Order {$order->order_number}. Order has been cancelled. Do not deliver."
                    : "Customer cancelled {$targetItems->count()} item(s) for Order {$order->order_number}. Please do NOT deliver the cancelled items. New amount to collect: {$newRemainingTotalAmount} {$currency}.",
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'driver_user_id' => $driverUserId ? (int) $driverUserId : null,
                'driver_name' => $driverName,
                'cancelled_items_count' => $targetItems->count(),
                'total_cancelled_items' => $allCancelledItems->count(),
                'remaining_deliverable_items_count' => $remainingDeliverableItems->count(),
                'original_total_amount' => $originalTotalAmount,
                'cancelled_items_amount' => $cancelledTotalAmount,
                'new_total_amount' => $newRemainingTotalAmount,
                'currency' => $currency,
                'can_deliver_remaining' => !$isAllItemsCancelled,
                'instructions' => $isAllItemsCancelled
                    ? "Return all items to warehouse. Order is completely cancelled."
                    : "Deliver only the {$remainingDeliverableItems->count()} remaining item(s). Cancelled items are locked and will not be marked as delivered.",
                'timestamp' => now()->toIso8601String(),
            ];

            $remainingItemsData = $remainingDeliverableItems->map(fn($item) => [
                'item_id' => $item->id,
                'line_item_id' => $item->line_item_id,
                'product_name' => $item->product_name,
                'barcode' => $item->barcode,
                'product_tag' => $this->getProductTag($item),
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'status' => $item->status,
                'deliverable' => true,
            ])->values();

            $loadedAssignment = $assignment ? $assignment->fresh(['order.items', 'order.payment', 'driver']) : null;

            return response()->json([
                'status' => 'success',
                'message' => $isAllItemsCancelled
                    ? "All items for Order {$order->order_number} cancelled. Order marked as cancelled."
                    : "Order {$order->order_number} partially cancelled. Remaining total: {$newRemainingTotalAmount} {$currency}. Driver notified.",
                'data' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->status,
                    'product_tag' => $this->getOrderProductTag($order),
                    'driver_status' => $assignment ? $assignment->driver_status : null,
                    'driver_notification' => $driverNotification,
                    'original_total_amount' => $originalTotalAmount,
                    'cancelled_amount' => $cancelledTotalAmount,
                    'new_total_amount' => $newRemainingTotalAmount,
                    'currency' => $currency,
                    'cancelled_items' => $cancelledItemsData,
                    'remaining_items' => $remainingItemsData,
                    'assignment' => $loadedAssignment ? $this->formatAssignmentData($loadedAssignment) : null,
                ],
            ], 200);

        } catch (Exception $e) {
            Log::error('Partially Cancelled Order Error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to process partial order cancellation: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Upload or retrieve the delivery slip / proof of delivery receipt for an order.
     * Route: GET|POST /api/mobile/driver/delivery-slip-upload
     */
    public function deliverySlipUpload(Request $request): JsonResponse
    {
        try {
            $rawJson = json_decode($request->getContent(), true) ?? [];

            $orderNumber = trim((string) (
                $request->input('order_number')
                ?? $request->query('order_number')
                ?? ($rawJson['order_number'] ?? '')
            ));

            if ($orderNumber === '') {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'The order_number field is required.',
                ], 422);
            }

            $cleanOrderNumber = ltrim($orderNumber, '#');

            $order = Order::where('order_number', $orderNumber)
                ->orWhere('order_number', $cleanOrderNumber)
                ->orWhere('order_number', '#' . $cleanOrderNumber)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => "Order '{$orderNumber}' not found.",
                ], 404);
            }

            // Detect uploaded file from common field names
            $fileKey = null;
            foreach (['file', 'delivery_slip', 'slip', 'receipt', 'photo', 'image', 'attachment'] as $candidate) {
                if ($request->hasFile($candidate)) {
                    $fileKey = $candidate;
                    break;
                }
            }

            if ($request->isMethod('get') && !$fileKey) {
                return response()->json([
                    'success' => true,
                    'status' => 'success',
                    'message' => $order->delivery_slip
                        ? 'Delivery slip retrieved successfully.'
                        : 'No delivery slip uploaded yet for this order.',
                    'data' => [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'delivery_slip' => $order->delivery_slip,
                    ],
                ], 200);
            }

            if (!$fileKey) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Please upload a delivery slip file.',
                ], 422);
            }

            $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
                $fileKey => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Invalid delivery slip file.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $uploadedFile = $request->file($fileKey);
            if (!$uploadedFile || !$uploadedFile->isValid()) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Uploaded file is invalid or corrupted.',
                ], 422);
            }

            $uploadDir = public_path('uploads/delivery_slips');
            if (!file_exists($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }

            $extension = strtolower($uploadedFile->getClientOriginalExtension() ?: 'jpg');
            $safeOrderNum = preg_replace('/[^A-Za-z0-9_-]/', '', $cleanOrderNumber) ?: (string) $order->id;
            $filename = 'slip_' . $safeOrderNum . '_' . time() . '_' . substr(md5(uniqid('', true)), 0, 6) . '.' . $extension;

            $uploadedFile->move($uploadDir, $filename);
            $slipUrl = url('uploads/delivery_slips/' . $filename);

            $order->update([
                'delivery_slip' => $slipUrl,
            ]);

            $user = Auth::user();
            $assignment = OrderDriverAssigned::where('order_id', $order->id)->first();
            $driverUserId = $user ? $user->id : ($assignment?->assigned_driver_user_id ?? $request->input('user_id'));
            $driverName = $user ? $user->name : ($assignment?->driver_name ?? ($request->input('user_name') ?? 'Driver User'));

            OrderStatusLog::create([
                'order_id' => $order->id,
                'user_id' => $driverUserId,
                'user_name' => $driverName,
                'action' => 'delivery_slip_uploaded',
                'old_status' => $order->status,
                'new_status' => $order->status,
                'notes' => "Delivery slip uploaded: {$slipUrl}",
            ]);

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Delivery slip uploaded successfully.',
                'data' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'file_name' => $filename,
                    'delivery_slip' => $slipUrl,
                    'uploaded_at' => now()->toIso8601String(),
                ],
            ], 200);
        } catch (Exception $e) {
            Log::error('Delivery Slip Upload Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Failed to upload delivery slip: ' . $e->getMessage(),
            ], 500);
        }
    }
}


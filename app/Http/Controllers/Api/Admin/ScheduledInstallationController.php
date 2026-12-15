<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ScheduledInstallationController extends Controller
{
    /**
     * Create / Update Scheduled Installation status for an order item.
     * Accepts order_number/order_id and item_id/order_item_id/line_item_id/sku.
     */
    public function store(Request $request)
    {
        $payload = array_merge($request->all(), is_array($request->json()?->all()) ? $request->json()->all() : []);
        if ($request->getContent()) {
            $decoded = json_decode($request->getContent(), true);
            if (is_array($decoded)) {
                $payload = array_merge($payload, $decoded);
            }
        }

        $validator = Validator::make($payload, [
            'order_number' => 'nullable|string',
            'order_id' => 'nullable',
            'item_id' => 'nullable',
            'order_item_id' => 'nullable',
            'line_item_id' => 'nullable',
            'sku' => 'nullable|string',
            'product_code' => 'nullable|string',
            'status' => 'nullable|string',
            'notes' => 'nullable|string',
            'scheduled_date' => 'nullable|string',
            'user_name' => 'nullable|string',
            'user_id' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $orderNumber = $payload['order_number'] ?? $request->input('order_number');
        $orderId = $payload['order_id'] ?? $request->input('order_id');
        $itemId = $payload['item_id'] ?? $payload['order_item_id'] ?? $request->input('item_id') ?? $request->input('order_item_id');
        $lineItemId = $payload['line_item_id'] ?? $request->input('line_item_id');
        $sku = $payload['sku'] ?? $payload['product_code'] ?? $request->input('sku') ?? $request->input('product_code');

        if (!$orderNumber && !$orderId) {
            return response()->json([
                'success' => false,
                'message' => 'Either order_number or order_id is required.',
            ], 422);
        }

        if (!$itemId && !$lineItemId && !$sku) {
            return response()->json([
                'success' => false,
                'message' => 'Either item_id, order_item_id, line_item_id, or sku is required.',
            ], 422);
        }

        return DB::transaction(function () use ($request, $orderNumber, $orderId, $itemId, $lineItemId, $sku) {
            // Find order
            $order = null;
            if ($orderNumber || $orderId) {
                $orderQuery = Order::query();
                $cleanOrderNum = $orderNumber ? trim(ltrim($orderNumber, '#')) : null;

                $orderQuery->where(function ($q) use ($orderNumber, $orderId, $cleanOrderNum) {
                    if ($orderId) {
                        $q->orWhere('id', $orderId);
                    }
                    if ($orderNumber) {
                        $q->orWhere('order_number', $orderNumber)
                            ->orWhere('order_number', $cleanOrderNum)
                            ->orWhere('order_number', '#' . $cleanOrderNum)
                            ->orWhere('order_number', 'like', "%{$cleanOrderNum}%");
                    }
                });
                $order = $orderQuery->first();
            }

            // Find item within order (or globally if order not specified)
            $itemQuery = OrderItem::query();
            if ($order) {
                $itemQuery->where('order_id', $order->id);
            }

            $searchItemVal = $itemId ?? $lineItemId ?? $sku;
            if ($searchItemVal) {
                $cleanItemVal = trim((string) $searchItemVal);
                $itemQuery->where(function ($q) use ($cleanItemVal) {
                    $q->where('id', $cleanItemVal)
                        ->orWhere('line_item_id', $cleanItemVal)
                        ->orWhere('product_code', $cleanItemVal)
                        ->orWhere('product_id', $cleanItemVal)
                        ->orWhere('barcode', $cleanItemVal);
                });
            }

            $orderItem = $itemQuery->first();

            // If item found but order wasn't found yet, resolve order from item
            if (!$order && $orderItem) {
                $order = Order::find($orderItem->order_id);
            }

            if (!$orderItem || !$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order or item not found for the provided criteria.',
                ], 404);
            }

            $oldItemStatus = $orderItem->status;
            $newStatus = $request->input('status', 'scheduled');

            // Update item status
            $orderItem->update([
                'status' => $newStatus,
            ]);

            $oldOrderStatus = $order->status;
            // Update order status to scheduled if appropriate
            if (in_array($order->status, ['pending', 'new', 'ready_to_assign', 'ready_for_installation', 'installation'])) {
                $order->update([
                    'status' => $newStatus,
                ]);
            }

            // Log status change
            $userName = $request->input('user_name', 'System');
            $userId = $request->input('user_id');

            OrderStatusLog::create([
                'order_id' => $order->id,
                'order_item_id' => $orderItem->id,
                'user_id' => $userId,
                'user_name' => $userName,
                'action' => 'scheduled_installation',
                'old_status' => $oldItemStatus,
                'new_status' => $newStatus,
                'notes' => $request->input('notes', "Scheduled installation for item {$orderItem->product_name} (Order {$order->order_number})"),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Installation scheduled successfully.',
                'data' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->fresh()->status,
                    'item' => [
                        'id' => $orderItem->id,
                        'line_item_id' => $orderItem->line_item_id,
                        'product_name' => $orderItem->product_name,
                        'product_code' => $orderItem->product_code,
                        'status' => $orderItem->fresh()->status,
                    ],
                ],
            ]);
        });
    }

    /**
     * Handle GET or POST on /scheduled-installation
     */
    public function indexOrStore(Request $request)
    {
        if ($request->isMethod('get')) {
            return $this->index($request);
        }
        return $this->store($request);
    }

    /**
     * Alias method for store
     */
    public function createScheduledInstallation(Request $request)
    {
        return $this->store($request);
    }

    /**
     * Get list of scheduled installations
     */
    public function index(Request $request)
    {
        $perPage = max(1, min((int) $request->query('per_page', 15), 100));

        $query = Order::with(['items', 'assignedUser', 'logs'])
            ->where(function ($q) {
                $q->where('status', 'scheduled')
                    ->orWhere('status', 'like', '%schedule%')
                    ->orWhereHas('items', function ($iq) {
                        $iq->where('status', 'scheduled')
                            ->orWhere('status', 'like', '%schedule%');
                    });
            });

        if ($request->filled('search')) {
            $search = trim($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderBy('updated_at', 'desc')->paginate($perPage);

        $formattedOrders = collect($paginator->items())->map(function ($order) {
            return [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'customer' => [
                    'name' => $order->customer_name ?? 'N/A',
                    'phone' => $order->customer_phone ?? 'N/A',
                    'delivery_address' => $order->delivery_address ?? 'N/A',
                ],
                'total_amount' => (float) $order->total_amount,
                'items' => $order->items->map(function ($item) {
                    return [
                        'item_id' => $item->id,
                        'line_item_id' => $item->line_item_id,
                        'product_id' => $item->product_id,
                        'product_code' => $item->product_code,
                        'barcode' => $item->barcode,
                        'product_name' => $item->product_name,
                        'image' => $item->image,
                        'quantity' => $item->quantity,
                        'unit_price' => (float) $item->unit_price,
                        'status' => $item->status,
                        'is_scheduled' => in_array($item->status, ['scheduled', 'scheduled_installation']),
                    ];
                })->values(),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Scheduled installations retrieved successfully.',
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'data' => $formattedOrders,
        ]);
    }

    /**
     * Get order items with status = 'picked' and is_installable = true that are scheduled to a technician.
     * Route: GET /installation-itmes/main-warehouse-picked
     */
    public function mainwarehousePicked(?Request $request = null)
    {
        $request = $request ?? request();

        try {
            $perPage = max(1, min((int) ($request->input('per_page') ?? $request->query('per_page', 15)), 100));
            $isAll = $request->boolean('all') || $request->input('per_page') === 'all' || $request->query('per_page') === 'all';

            $query = OrderItem::with([
                'order',
                'installation',
                'technicianSchedule.technician:id,name,email,phone,status',
                'technicianSchedules.technician:id,name,email,phone,status',
                'pickedUser:id,name,email,phone',
                'assignedUser:id,name,email,phone',
            ])
            ->where('status', 'picked')
            ->where('is_installable', true)
            ->where(function ($sub) {
                $sub->whereHas('technicianSchedule', function ($tq) {
                    $tq->whereNotNull('technician_id')
                       ->whereIn('status', ['scheduled', 'rescheduled']);
                })->orWhereHas('technicianSchedules', function ($tq) {
                    $tq->whereNotNull('technician_id')
                       ->whereIn('status', ['scheduled', 'rescheduled']);
                })->orWhereHas('installation.technicianSchedule', function ($tq) {
                    $tq->whereNotNull('technician_id')
                       ->whereIn('status', ['scheduled', 'rescheduled']);
                })->orWhere(function ($oq) {
                    $oq->whereHas('order.technicianSchedules', function ($tq) {
                        $tq->whereNull('order_item_id')
                           ->whereNotNull('technician_id')
                           ->whereIn('status', ['scheduled', 'rescheduled']);
                    });
                });
            });

            // 1. Search filter
            if ($request->filled('search') || $request->filled('q')) {
                $search = trim((string) ($request->input('search') ?? $request->input('q')));
                $cleanSearch = ltrim($search, '#');
                $query->where(function ($q) use ($search, $cleanSearch) {
                    $q->where('product_name', 'like', "%{$search}%")
                      ->orWhere('product_code', 'like', "%{$search}%")
                      ->orWhere('barcode', 'like', "%{$search}%")
                      ->orWhere('line_item_id', 'like', "%{$search}%")
                      ->orWhereHas('order', function ($oq) use ($search, $cleanSearch) {
                          $oq->where('order_number', 'like', "%{$search}%")
                             ->orWhere('order_number', 'like', "%{$cleanSearch}%")
                             ->orWhere('customer_name', 'like', "%{$search}%")
                             ->orWhere('customer_phone', 'like', "%{$search}%")
                             ->orWhere('delivery_address', 'like', "%{$search}%");
                      })
                      ->orWhereHas('technicianSchedule', function ($tq) use ($search) {
                          $tq->where('technician_name', 'like', "%{$search}%")
                             ->orWhere('notes', 'like', "%{$search}%");
                      });
                });
            }

            // 2. Order ID / Order Number filter
            if ($request->filled('order_id')) {
                $query->where('order_id', $request->input('order_id'));
            }

            if ($request->filled('order_number')) {
                $orderNum = trim((string) $request->input('order_number'));
                $cleanNum = ltrim($orderNum, '#');
                $query->whereHas('order', function ($oq) use ($orderNum, $cleanNum) {
                    $oq->where('order_number', $orderNum)
                       ->orWhere('order_number', $cleanNum)
                       ->orWhere('order_number', '#' . $cleanNum);
                });
            }

            // 3. Technician filter
            if ($request->filled('technician_id')) {
                $techId = $request->input('technician_id');
                $query->where(function ($q) use ($techId) {
                    $q->whereHas('technicianSchedule', function ($tq) use ($techId) {
                        $tq->where('technician_id', $techId);
                    })->orWhereHas('technicianSchedules', function ($tq) use ($techId) {
                        $tq->where('technician_id', $techId);
                    })->orWhereHas('installation.technicianSchedule', function ($tq) use ($techId) {
                        $tq->where('technician_id', $techId);
                    });
                });
            }

            // 3b. Picker filter
            if ($request->filled('picker_id')) {
                $pickerId = $request->input('picker_id');
                $query->where(function ($q) use ($pickerId) {
                    $q->where('picked_by', $pickerId)
                      ->orWhere('assigned_to', $pickerId);
                });
            }

            // 4. Scheduled Date filter (matches scheduled_date OR DATE(rescheduled_at))
            if ($request->filled('scheduled_date') || $request->filled('date')) {
                $date = $request->input('scheduled_date') ?? $request->input('date');
                $matchDate = function ($tq) use ($date) {
                    $tq->where(function ($dq) use ($date) {
                        $dq->whereDate('scheduled_date', $date)
                           ->orWhereDate('rescheduled_at', $date)
                           ->orWhereHas('histories', function ($hq) use ($date) {
                               $hq->whereDate('created_at', $date);
                           });
                    });
                };
                $query->where(function ($q) use ($matchDate) {
                    $q->whereHas('technicianSchedule', $matchDate)
                      ->orWhereHas('technicianSchedules', $matchDate)
                      ->orWhereHas('installation.technicianSchedule', $matchDate);
                });
            }

            // 5. Sorting
            $query->orderBy('picked_at', 'desc')
                  ->orderBy('updated_at', 'desc')
                  ->orderBy('id', 'desc');

            $formatItem = function (OrderItem $item) {
                $order = $item->order;
                $installation = $item->installation;
                $schedule = $item->technicianSchedule
                    ?? $item->technicianSchedules?->first()
                    ?? $installation?->technicianSchedule
                    ?? $order?->technicianSchedules?->first();
                $technician = $schedule?->technician;

                $scheduledDateStr = null;
                if ($schedule?->scheduled_date) {
                    $scheduledDateStr = is_string($schedule->scheduled_date)
                        ? $schedule->scheduled_date
                        : $schedule->scheduled_date->format('Y-m-d');
                }

                return [
                    'id' => $item->id,
                    'item_id' => $item->id,
                    'order_item_id' => $item->id,
                    'line_item_id' => $item->line_item_id,
                    'order_id' => $item->order_id,
                    'order_number' => $order?->order_number,
                    'order_status' => $order?->status,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product_name,
                    'product_code' => $item->product_code,
                    'barcode' => $item->barcode,
                    'image' => $item->image,
                    'quantity' => $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'status' => $item->status,
                    'is_installable' => (bool) $item->is_installable,
                    'is_flagged' => (bool) $item->is_flagged,
                    'flag_reason' => $item->flag_reason,
                    'picked_by' => $item->picked_by ? (int) $item->picked_by : null,
                    'picked_user_name' => $item->picked_user_name ?: ($item->pickedUser?->name ?? null),
                    'picker_name' => $item->picked_user_name ?: ($item->pickedUser?->name ?? $item->assigned_user_name),
                    'picker_assigned_at' => $item->assigned_at ? $item->assigned_at->toIso8601String() : null,
                    'picked_at' => $item->picked_at ? $item->picked_at->toIso8601String() : null,
                    'technician_id' => $schedule?->technician_id ? (int) $schedule->technician_id : null,
                    'technician_name' => $schedule ? ($schedule->technician_name ?: ($technician?->name ?? 'Unassigned')) : null,
                    'scheduled_date' => $scheduledDateStr,
                    'start_time' => $schedule?->start_time,
                    'end_time' => $schedule?->end_time,
                    'customer' => [
                        'name' => $order?->customer_name ?? $schedule?->customer_name ?? 'N/A',
                        'phone' => $order?->customer_phone ?? $schedule?->customer_phone ?? 'N/A',
                        'delivery_address' => $order?->delivery_address ?? $schedule?->address ?? 'N/A',
                    ],
                    'technician_schedule' => $schedule ? [
                        'id' => $schedule->id,
                        'schedule_id' => $schedule->id,
                        'technician_id' => $schedule->technician_id ? (int) $schedule->technician_id : null,
                        'technician_name' => $schedule->technician_name ?: ($technician?->name ?? 'Unassigned'),
                        'technician' => $technician ? [
                            'id' => $technician->id,
                            'name' => $technician->name,
                            'email' => $technician->email,
                            'phone' => $technician->phone,
                            'status' => $technician->status,
                        ] : null,
                        'scheduled_date' => $scheduledDateStr,
                        'start_time' => $schedule->start_time,
                        'end_time' => $schedule->end_time,
                        'taken_time_in_mins' => (int) ($schedule->taken_time_in_mins ?? 0),
                        'status' => $schedule->status,
                        'notes' => $schedule->notes,
                        'zone' => $schedule->zone,
                        'address' => $schedule->address,
                    ] : null,
                    'installation' => $installation ? [
                        'id' => $installation->id,
                        'installation_type' => $installation->installation_type,
                        'installation_level' => $installation->installation_level,
                        'is_scheduled_assigned' => (bool) $installation->is_scheduled_assigned,
                        'status' => $installation->status,
                    ] : null,
                    'created_at' => $item->created_at ? $item->created_at->toIso8601String() : null,
                    'updated_at' => $item->updated_at ? $item->updated_at->toIso8601String() : null,
                ];
            };

            if ($isAll) {
                $items = $query->get();
                $formattedItems = $items->map($formatItem)->values();

                return response()->json([
                    'success' => true,
                    'message' => 'Main warehouse picked installation items retrieved successfully.',
                    'total' => $formattedItems->count(),
                    'data' => $formattedItems,
                ], 200);
            }

            $paginator = $query->paginate($perPage);
            $formattedItems = collect($paginator->items())->map($formatItem)->values();

            return response()->json([
                'success' => true,
                'message' => 'Main warehouse picked installation items retrieved successfully.',
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'has_more_pages' => $paginator->hasMorePages(),
                ],
                'data' => $formattedItems,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve main warehouse picked installation items: ' . $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }
}

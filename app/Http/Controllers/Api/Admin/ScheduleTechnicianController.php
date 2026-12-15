<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\InstallationImage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderInstallation;
use App\Models\OrderStatusLog;
use App\Models\TechnicianScheduled;
use App\Models\TechnicianScheduleHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

class ScheduleTechnicianController extends Controller
{
    /**
     * Check if a technician is available or engaged for a given date and time.
     *
     * Route: ANY /api/admin/check-technician-avaliablity
     * Route: ANY /api/check-technician-avaliablity
     *
     * Request Parameters:
     * - technician_id (required): ID of technician user
     * - scheduled_date (required): Date format YYYY-MM-DD
     * - start_time (optional/recommended): e.g. "10:00", "10:00:00", "10:00 AM"
     * - end_time (optional): e.g. "11:30"
     * - taken_time_in_mins (optional): Estimated duration in minutes (default 60 if end_time omitted)
     * - exclude_id (optional): Schedule ID to exclude when rescheduling an existing appointment
     */
    public function checkTechnicianAvaliable(Request $request): JsonResponse
    {
        try {
            $payload = array_merge(
                $request->all(),
                is_array($request->json()?->all()) ? $request->json()->all() : []
            );

            // 1. Resolve technician_id
            $technicianId = $payload['technician_id']
                ?? $payload['technician_userid']
                ?? $payload['installer_id']
                ?? $payload['installer_userid']
                ?? $payload['user_id']
                ?? $payload['id']
                ?? null;

            // 2. Resolve scheduled_date
            $scheduledDate = $payload['scheduled_date']
                ?? $payload['date']
                ?? $payload['schedule_date']
                ?? null;

            // 3. Resolve start_time & end_time
            $startTimeInput = $payload['start_time']
                ?? $payload['time']
                ?? $payload['scheduled_time']
                ?? $payload['start']
                ?? null;

            $endTimeInput = $payload['end_time']
                ?? $payload['end']
                ?? null;

            $takenTimeMins = isset($payload['taken_time_in_mins'])
                ? (int) $payload['taken_time_in_mins']
                : (isset($payload['duration']) ? (int) $payload['duration'] : null);

            $excludeId = $payload['exclude_id'] ?? $payload['schedule_id'] ?? null;
            if (empty($excludeId)) {
                if (!empty($payload['order_installation_id'])) {
                    $excludeId = TechnicianScheduled::where('order_installation_id', $payload['order_installation_id'])->value('id');
                } elseif (!empty($payload['order_item_id'])) {
                    $excludeId = TechnicianScheduled::where('order_item_id', $payload['order_item_id'])->value('id');
                }
            }

            // Validate primary parameters
            if (empty($technicianId)) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'The technician_id parameter is required.',
                ], 422);
            }

            if (empty($scheduledDate)) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'The scheduled_date parameter is required (format: YYYY-MM-DD).',
                ], 422);
            }

            try {
                $parsedDate = Carbon::parse($scheduledDate)->toDateString();
            } catch (Throwable) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Invalid scheduled_date format. Please provide a valid date like YYYY-MM-DD.',
                ], 422);
            }

            // Resolve technician display name
            $technicianUser = User::find($technicianId);
            $technicianName = $technicianUser?->name;
            if (!$technicianName && class_exists(InstallationLevelController::class)) {
                $techStatic = collect(InstallationLevelController::TECHNICIANS)->first(function ($t) use ($technicianId) {
                    return (string) ($t['id'] ?? '') === (string) $technicianId
                        || (string) ($t['technician_id'] ?? '') === (string) $technicianId;
                });
                if ($techStatic) {
                    $technicianName = $techStatic['name'] ?? ($techStatic['technician_name'] ?? null);
                }
            }

            // Query existing non-cancelled schedules for this technician on that date
            $query = TechnicianScheduled::with(['order:id,order_number,customer_name', 'orderItem:id,product_name'])
                ->where(function ($q) use ($technicianId, $technicianName) {
                    $q->where('technician_id', $technicianId);
                    if (!empty($technicianName)) {
                        $q->orWhere('technician_name', $technicianName);
                    }
                })
                ->whereDate('scheduled_date', $parsedDate)
                ->whereNotIn('status', ['cancelled', 'rejected']);

            if (!empty($excludeId)) {
                $query->where('id', '!=', $excludeId);
            }

            $existingSchedules = $query->orderBy('start_time', 'asc')->get();

            // Format all booked slots for the date
            $bookedSlots = $existingSchedules->map(function ($sch) {
                return [
                    'id' => $sch->id,
                    'order_id' => $sch->order_id,
                    'order_number' => $sch->order_number ?? $sch->order?->order_number,
                    'order_item_id' => $sch->order_item_id,
                    'product_name' => $sch->orderItem?->product_name,
                    'customer_name' => $sch->customer_name,
                    'zone' => $sch->zone,
                    'building' => $sch->building,
                    'unit' => $sch->unit,
                    'scheduled_date' => $sch->scheduled_date?->toDateString() ?? (string) $sch->scheduled_date,
                    'start_time' => $sch->start_time,
                    'end_time' => $sch->end_time,
                    'taken_time_in_mins' => $sch->taken_time_in_mins,
                    'status' => $sch->status,
                ];
            })->values();

            // Case A: No specific start_time requested - return full day booked slots and daily status
            if (empty($startTimeInput)) {
                $isEngaged = $existingSchedules->count() > 0;
                return response()->json([
                    'success' => true,
                    'available' => !$isEngaged,
                    'response' => !$isEngaged ? 'avaliable' : 'not avaliable',
                    'status' => !$isEngaged ? 'available' : 'engaged',
                    'message' => !$isEngaged
                        ? "Technician is available with no appointments on {$parsedDate}."
                        : "Technician has {$existingSchedules->count()} scheduled appointment(s) on {$parsedDate}.",
                    'technician' => [
                        'id' => (int) $technicianId,
                        'name' => $technicianName ?? "Technician #{$technicianId}",
                    ],
                    'scheduled_date' => $parsedDate,
                    'total_booked_slots' => $existingSchedules->count(),
                    'booked_slots' => $bookedSlots,
                ], 200);
            }

            // Case B: start_time requested - check for exact and overlapping collisions
            $timeRange = $this->resolveNormalizedTimes($parsedDate, $startTimeInput, $endTimeInput, $takenTimeMins);
            $reqStart = $timeRange['start_dt'];
            $reqEnd = $timeRange['end_dt'];
            $reqStartStr = $timeRange['start_str'];
            $reqEndStr = $timeRange['end_str'];
            $reqDuration = $timeRange['duration_mins'];

            $conflicts = [];

            foreach ($existingSchedules as $existing) {
                $exTimeRange = $this->resolveNormalizedTimes(
                    $parsedDate,
                    $existing->start_time,
                    $existing->end_time,
                    $existing->taken_time_in_mins
                );

                $exStart = $exTimeRange['start_dt'];
                $exEnd = $exTimeRange['end_dt'];

                // Overlap condition: startA < endB && endA > startB
                if ($reqStart < $exEnd && $reqEnd > $exStart) {
                    $conflicts[] = [
                        'schedule_id' => $existing->id,
                        'order_id' => $existing->order_id,
                        'order_number' => $existing->order_number ?? $existing->order?->order_number,
                        'order_item_id' => $existing->order_item_id,
                        'customer_name' => $existing->customer_name,
                        'zone' => $existing->zone,
                        'building' => $existing->building,
                        'unit' => $existing->unit,
                        'scheduled_date' => $parsedDate,
                        'start_time' => $existing->start_time,
                        'end_time' => $existing->end_time ?? $exTimeRange['end_str'],
                        'taken_time_in_mins' => $existing->taken_time_in_mins ?? $exTimeRange['duration_mins'],
                        'status' => $existing->status,
                    ];
                }
            }

            $isAvailable = count($conflicts) === 0;

            if ($isAvailable) {
                return response()->json([
                    'success' => true,
                    'available' => true,
                    'response' => 'avaliable',
                    'status' => 'available',
                    'message' => "Technician is available on {$parsedDate} from {$reqStartStr} to {$reqEndStr}.",
                    'technician' => [
                        'id' => (int) $technicianId,
                        'name' => $technicianName ?? "Technician #{$technicianId}",
                    ],
                    'scheduled_date' => $parsedDate,
                    'start_time' => $reqStartStr,
                    'end_time' => $reqEndStr,
                    'taken_time_in_mins' => $reqDuration,
                    'booked_slots' => $bookedSlots,
                ], 200);
            }

            return response()->json([
                'success' => true,
                'available' => false,
                'response' => 'not avaliable',
                'status' => 'engaged',
                'message' => "Technician is engaged (not available) on {$parsedDate} during {$reqStartStr} - {$reqEndStr}.",
                'technician' => [
                    'id' => (int) $technicianId,
                    'name' => $technicianName ?? "Technician #{$technicianId}",
                ],
                'scheduled_date' => $parsedDate,
                'start_time' => $reqStartStr,
                'end_time' => $reqEndStr,
                'taken_time_in_mins' => $reqDuration,
                'conflicts' => $conflicts,
                'booked_slots' => $bookedSlots,
            ], 200);

        } catch (Throwable $e) {
            Log::error('Error in ScheduleTechnicianController@checkTechnicianAvaliable: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'An error occurred while checking technician availability: ' . $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Create or update a technician schedule.
     *
     * Initial schedule:
     *   1. Create technician_scheduled.
     *   2. Save the initial snapshot in technician_scheduled_history.
     *
     * Existing schedule:
     *   1. Save the previous schedule in technician_scheduled_history.
     *   2. Update the existing technician_scheduled row.
     *
     * Route: POST /api/admin/technician-schedule/create
     * Route: ANY  /api/admin/technician-schedule/store
     */
    public function createSchedule(Request $request): JsonResponse
    {
        try {
            $payload = array_merge(
                $request->all(),
                is_array($request->json()?->all())
                    ? $request->json()->all()
                    : []
            );

            $validator = Validator::make($payload, [
                'order_id'                  => 'required',
                'order_item_id'             => 'required',
                'order_installation_id'     => 'required',
                'technician_id'             => 'required',
                'scheduled_date'            => 'required|date',
                'start_time'                => 'required',

                'schedule_id'               => 'nullable|integer',
                'technician_schedule_id'    => 'nullable|integer',
                'id'                        => 'nullable|integer',
                'end_time'                  => 'nullable',
                'taken_time_in_mins'        => 'nullable|integer|min:0',
                'installation_type'         => 'nullable|string',
                'zone'                      => 'nullable|string',
                'building'                  => 'nullable|string',
                'unit'                      => 'nullable|string',
                'street'                    => 'nullable|string',
                'address'                   => 'nullable|string',
                'customer_name'             => 'nullable|string',
                'customer_phone'            => 'nullable|string',
                'technician_name'           => 'nullable|string',
                'status'                    => 'nullable|string',
                'notes'                     => 'nullable|string',
                'images'                    => 'nullable',
                'reschedule_reason'         => 'nullable|string',
                'reason'                    => 'nullable|string',
                'is_reschedule'             => 'nullable',
                'user_id'                   => 'nullable',
                'user_name'                 => 'nullable|string',
                'force'                     => 'nullable',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Validation error.',
                    'errors' => $validator->errors(),
                    'required_fields' => [
                        'order_id',
                        'order_item_id',
                        'order_installation_id',
                        'technician_id',
                        'scheduled_date',
                        'start_time',
                    ],
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | 1. Resolve order
            |--------------------------------------------------------------------------
            */
            $orderId = $payload['order_id'];

            $orderQuery = Order::query();

            $order = $orderQuery->where(function ($query) use ($orderId) {
                $query->where('id', $orderId)
                    ->orWhere('order_number', (string) $orderId)
                    ->orWhere(
                        'order_number',
                        '#' . ltrim((string) $orderId, '#')
                    );
            })->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => "Order '{$orderId}' not found.",
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | 2. Resolve order item and verify its ownership
            |--------------------------------------------------------------------------
            */
            $orderItemId = $payload['order_item_id'];

            $orderItem = OrderItem::where('order_id', $order->id)
                ->where(function ($query) use ($orderItemId) {
                    $query->where('id', $orderItemId)
                        ->orWhere('line_item_id', (string) $orderItemId);
                })
                ->first();

            if (!$orderItem) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => "Order item '{$orderItemId}' was not found for this order.",
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | 3. Resolve installation and verify it belongs to the item
            |--------------------------------------------------------------------------
            */
            $orderInstallationId = $payload['order_installation_id'];
  
            $orderInstallation = OrderInstallation::where('order_item_id', $orderItemId)->first();
           
            if (!$orderInstallation) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'The supplied installation does not belong to this order item.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | 4. Resolve technician
            |--------------------------------------------------------------------------
            */
            $technicianId = $payload['technician_id'];

            $technicianUser = User::find($technicianId);

            $technicianName = $payload['technician_name']
                ?? $technicianUser?->name;

            if (
                !$technicianName
                && class_exists(InstallationLevelController::class)
            ) {
                $technicianList = InstallationLevelController::TECHNICIANS;

                $staticTechnician = collect($technicianList)->first(
                    function ($technician) use ($technicianId) {
                        return (string) ($technician['id'] ?? '')
                                === (string) $technicianId
                            || (string) ($technician['technician_id'] ?? '')
                                === (string) $technicianId;
                    }
                );

                $technicianName = $staticTechnician['name']
                    ?? $staticTechnician['technician_name']
                    ?? null;
            }

            /*
            |--------------------------------------------------------------------------
            | 5. Normalize date and time
            |--------------------------------------------------------------------------
            */
            $parsedDate = Carbon::parse(
                $payload['scheduled_date']
            )->toDateString();

            $startTime = trim((string) $payload['start_time']);

            $endTime = !empty($payload['end_time'])
                ? trim((string) $payload['end_time'])
                : null;

            $takenTimeMins = isset($payload['taken_time_in_mins'])
                && $payload['taken_time_in_mins'] !== ''
                ? (int) $payload['taken_time_in_mins']
                : null;

            $timeRange = $this->resolveNormalizedTimes(
                $parsedDate,
                $startTime,
                $endTime,
                $takenTimeMins
            );

            /*
            |--------------------------------------------------------------------------
            | 6. Find existing schedule
            |--------------------------------------------------------------------------
            */
            $scheduleId = $payload['schedule_id']
                ?? $payload['technician_schedule_id']
                ?? $payload['id']
                ?? null;

            $existingSchedule = null;

            if (!empty($scheduleId)) {
                $existingSchedule = TechnicianScheduled::where('id', $scheduleId)
                    ->where('order_id', $order->id)
                    ->where('order_item_id', $orderItem->id)
                    ->where('order_installation_id', $orderInstallation->id)
                    ->first();

                if (!$existingSchedule) {
                    return response()->json([
                        'success' => false,
                        'status' => 'error',
                        'message' => 'The specified schedule was not found for this order item and installation.',
                    ], 404);
                }
            } else {
                // Only reuse an active schedule for this installation/item (ignore cancelled/completed)
                $existingSchedule = TechnicianScheduled::where(
                    'order_installation_id',
                    $orderInstallation->id
                )
                    ->whereNotIn('status', ['cancelled', 'completed'])
                    ->latest('id')
                    ->first();

                if (!$existingSchedule) {
                    $existingSchedule = TechnicianScheduled::where(
                        'order_item_id',
                        $orderItem->id
                    )
                        ->whereNotIn('status', ['cancelled', 'completed'])
                        ->latest('id')
                        ->first();
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 7. Availability flag
            |--------------------------------------------------------------------------
            */
            $force = filter_var(
                $payload['force'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            );

            /*
            |--------------------------------------------------------------------------
            | 8. Resolve optional customer and address fields
            |--------------------------------------------------------------------------
            */
            $zone = $payload['zone']
                ?? $order->driverAssignment?->zone
                ?? null;

            $building = $payload['building'] ?? null;
            $unit = $payload['unit'] ?? null;
            $street = $payload['street'] ?? null;

            $address = $payload['address']
                ?? $order->delivery_address
                ?? null;

            $customerName = $payload['customer_name']
                ?? $order->customer_name
                ?? null;

            $customerPhone = $payload['customer_phone']
                ?? $order->customer_phone
                ?? null;

            $isRescheduled = (bool) $existingSchedule;
            $historyRecord = null;
            $conflictResult = null;

            /*
            |--------------------------------------------------------------------------
            | 9. Save history and current schedule atomically with lock checks
            |--------------------------------------------------------------------------
            */
            $schedule = DB::transaction(function () use (
                $order,
                $orderItem,
                $orderInstallation,
                $technicianId,
                $technicianName,
                $parsedDate,
                $timeRange,
                $zone,
                $building,
                $unit,
                $street,
                $address,
                $customerName,
                $customerPhone,
                $payload,
                $existingSchedule,
                $force,
                &$historyRecord,
                &$conflictResult
            ) {
                if (!$force) {
                    $conflictQuery = TechnicianScheduled::where('technician_id', $technicianId)
                        ->whereDate('scheduled_date', $parsedDate)
                        ->whereNotIn('status', ['cancelled', 'rejected', 'completed'])
                        ->where(function ($query) use ($timeRange) {
                            $query->where(function ($subQuery) use ($timeRange) {
                                $subQuery
                                    ->where('start_time', '<', $timeRange['end_str'])
                                    ->where('end_time', '>', $timeRange['start_str']);
                            })->orWhere('start_time', $timeRange['start_str']);
                        })
                        ->lockForUpdate();

                    if ($existingSchedule) {
                        $conflictQuery->where('id', '!=', $existingSchedule->id);
                    }

                    $conflict = $conflictQuery->first();
                    if ($conflict) {
                        $conflictResult = $conflict;
                        return null;
                    }
                }

                // Enforce only 1 active schedule per order_item_id when creating new
                if (!$existingSchedule) {
                    $duplicateActive = TechnicianScheduled::where('order_item_id', $orderItem->id)
                        ->whereNotIn('status', ['cancelled', 'completed'])
                        ->lockForUpdate()
                        ->first();

                    if ($duplicateActive) {
                        $existingSchedule = $duplicateActive;
                    }
                }

                $currentUserId = Auth::id()
                    ?? ($payload['user_id'] ?? null);

                $currentUserName = Auth::user()?->name
                    ?? ($payload['user_name'] ?? 'Admin');

                $reason = $payload['reschedule_reason']
                    ?? $payload['reason']
                    ?? null;

                /*
                * A. Existing schedule:
                * Save the PREVIOUS snapshot before changing the current row.
                */
                if ($existingSchedule) {
                    $historyRecord = TechnicianScheduleHistory::create([
                        'technician_scheduled_id' => $existingSchedule->id,
                        'technician_id' => $existingSchedule->technician_id,
                        'technician_name' => $existingSchedule->technician_name,
                        'scheduled_date' => $existingSchedule->scheduled_date,
                        'start_time' => $existingSchedule->start_time,
                        'end_time' => $existingSchedule->end_time,
                        'taken_time_in_mins' => $existingSchedule->taken_time_in_mins,
                        'status' => $existingSchedule->status,
                        'action' => 'rescheduled',
                        'notes' => $existingSchedule->notes,
                        'reschedule_reason' => $reason,
                        'rescheduled_by' => $currentUserId,
                        'actor_name' => $currentUserName,
                    ]);

                    $newStatus = $payload['status'] ?? 'rescheduled';

                    $updateData = [
                        'technician_id' => $technicianId,
                        'technician_name' => $technicianName,
                        'scheduled_date' => $parsedDate,
                        'start_time' => $timeRange['start_str'],
                        'end_time' => $timeRange['end_str'],
                        'taken_time_in_mins' => $timeRange['duration_mins'],
                        'scheduled_at' => $timeRange['start_dt'],
                        'rescheduled_at' => now(),
                        'status' => $newStatus,
                        'updated_by' => $currentUserId,
                    ];

                    if (array_key_exists('zone', $payload)) {
                        $updateData['zone'] = $zone;
                    }
                    if (array_key_exists('building', $payload)) {
                        $updateData['building'] = $building;
                    }
                    if (array_key_exists('unit', $payload)) {
                        $updateData['unit'] = $unit;
                    }
                    if (array_key_exists('street', $payload)) {
                        $updateData['street'] = $street;
                    }
                    if (array_key_exists('address', $payload)) {
                        $updateData['address'] = $address;
                    }
                    if (array_key_exists('customer_name', $payload)) {
                        $updateData['customer_name'] = $customerName;
                    }
                    if (array_key_exists('customer_phone', $payload)) {
                        $updateData['customer_phone'] = $customerPhone;
                    }
                    if (array_key_exists('notes', $payload)) {
                        $updateData['notes'] = $payload['notes'];
                    }
                    if (array_key_exists('images', $payload)) {
                        $updateData['images'] = $payload['images'];
                    }

                    $existingSchedule->update($updateData);
                    $record = $existingSchedule->fresh();

                    $installationStatus = [
                        'is_scheduled_assigned' => true,
                    ];

                    if (\Illuminate\Support\Facades\Schema::hasColumn(
                        'order_installations',
                        'status'
                    )) {
                        $installationStatus['status'] =
                            $newStatus === 'scheduled'
                                ? 'scheduled'
                                : 'rescheduled';
                    }

                    $orderInstallation->update($installationStatus);

                    $orderItem->update([
                        'status' => 'scheduled',
                    ]);

                    try {
                        if (class_exists(OrderStatusLog::class)) {
                            OrderStatusLog::create([
                                'order_id' => $order->id,
                                'order_item_id' => $orderItem->id,
                                'user_id' => $currentUserId ?? $technicianId,
                                'user_name' => $currentUserName,
                                'action' => 'technician_rescheduled',
                                'old_status' => $historyRecord->status,
                                'new_status' => $newStatus,
                                'notes' => "Rescheduled technician {$technicianName} to {$parsedDate} at {$timeRange['start_str']}"
                                    . ($reason ? ". Reason: {$reason}" : ''),
                            ]);
                        }
                    } catch (\Throwable $logException) {
                        Log::warning(
                            'Technician reschedule audit log failed: '
                            . $logException->getMessage()
                        );
                    }

                    return $record;
                }

                /*
                * B. New schedule:
                * Create the current row first to obtain its ID, then save
                * the initial schedule snapshot in the history table.
                */
                $record = TechnicianScheduled::create([
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_item_id' => $orderItem->id,
                    'order_installation_id' => $orderInstallation->id,
                    'technician_id' => $technicianId,
                    'technician_name' => $technicianName,
                    'scheduled_date' => $parsedDate,
                    'start_time' => $timeRange['start_str'],
                    'end_time' => $timeRange['end_str'],
                    'taken_time_in_mins' => $timeRange['duration_mins'],
                    'scheduled_at' => $timeRange['start_dt'],
                    'zone' => $zone,
                    'building' => $building,
                    'unit' => $unit,
                    'street' => $street,
                    'address' => $address,
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'status' => $payload['status'] ?? 'scheduled',
                    'notes' => $payload['notes'] ?? null,
                    'images' => $payload['images'] ?? null,
                    'created_by' => $currentUserId,
                    'updated_by' => $currentUserId,
                ]);

                // Initial snapshot: store the first scheduled date and time.
                $historyRecord = TechnicianScheduleHistory::create([
                    'technician_scheduled_id' => $record->id,
                    'technician_id' => $record->technician_id,
                    'technician_name' => $record->technician_name,
                    'scheduled_date' => $record->scheduled_date,
                    'start_time' => $record->start_time,
                    'end_time' => $record->end_time,
                    'taken_time_in_mins' => $record->taken_time_in_mins,
                    'status' => $record->status,
                    'action' => 'scheduled',
                    'notes' => $record->notes,
                    'reschedule_reason' => null,
                    'rescheduled_by' => $currentUserId,
                    'actor_name' => $currentUserName,
                ]);

                $installationStatus = [
                    'is_scheduled_assigned' => true,
                ];

                if (\Illuminate\Support\Facades\Schema::hasColumn(
                    'order_installations',
                    'status'
                )) {
                    $installationStatus['status'] = 'scheduled';
                }

                $orderInstallation->update($installationStatus);

                $itemUpdateData = ['status' => 'scheduled'];
                if (empty($orderItem->assigned_to)) {
                    $itemUpdateData['assigned_to'] = $technicianId;
                    $itemUpdateData['assigned_user_name'] = $technicianName;
                }
                $orderItem->update($itemUpdateData);

                try {
                    if (class_exists(OrderStatusLog::class)) {
                        OrderStatusLog::create([
                            'order_id' => $order->id,
                            'order_item_id' => $orderItem->id,
                            'user_id' => $currentUserId ?? $technicianId,
                            'user_name' => $currentUserName,
                            'action' => 'technician_scheduled',
                            'new_status' => $record->status,
                            'notes' => "Scheduled with technician {$technicianName} on {$parsedDate} at {$timeRange['start_str']}",
                        ]);
                    }
                } catch (\Throwable $logException) {
                    Log::warning(
                        'Technician schedule audit log failed: '
                        . $logException->getMessage()
                    );
                }

                return $record;
            });

            if ($conflictResult) {
                return response()->json([
                    'success' => false,
                    'status' => 'engaged',
                    'response' => 'not available',
                    'message' => "Technician is engaged with schedule #{$conflictResult->id}.",
                    'conflict' => $conflictResult,
                ], 409);
            }

            return response()->json([
                'success' => true,
                'status' => 'success',
                'is_rescheduled' => $isRescheduled,
                'message' => $isRescheduled
                    ? 'Technician schedule rescheduled successfully. Previous schedule saved in history.'
                    : 'Technician schedule created successfully. Initial schedule saved in history.',
                'data' => $schedule->fresh([
                    'order:id,order_number,customer_name,status',
                    'orderItem:id,product_name,product_code,status',
                    'installation',
                    'technician:id,name,email,phone',
                    'histories',
                ]),
                'history' => $historyRecord,
            ], $isRescheduled ? 200 : 201);

        } catch (\Throwable $e) {
            Log::error(
                'Error in ScheduleTechnicianController@createSchedule: '
                . $e->getMessage(),
                ['trace' => $e->getTraceAsString()]
            );

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Unable to save technician schedule: '
                    . $e->getMessage(),
            ], 500);
        }
    }



    /**
     * Reschedule an existing technician schedule.
     *
     * Required:
     * - schedule_id (or technician_schedule_id)
     * - order_id
     * - order_item_id
     * - order_installation_id
     * - technician_id
     * - scheduled_date
     * - start_time
     * - reschedule_reason
     *
     * Optional:
     * - rescheduled_by
     * - notes
     *
     * Route: ANY /api/admin/technician-schedule/reschedule
     */
    public function rescheduleSchedule(Request $request): JsonResponse
    {
        try {
            $payload = array_merge(
                $request->all(),
                is_array($request->json()?->all())
                    ? $request->json()->all()
                    : []
            );

            /*
            |--------------------------------------------------------------------------
            | 1. Validate request
            |--------------------------------------------------------------------------
            */
            $validator = Validator::make($payload, [
                'schedule_id'            => 'nullable|integer',
                'technician_schedule_id' => 'nullable|integer',
                'id'                     => 'nullable|integer',

                'order_id'               => 'required',
                'order_item_id'          => 'required',
                'order_installation_id'  => 'required',
                'technician_id'          => 'required',
                'scheduled_date'         => 'required|date',
                'start_time'             => 'required',

                'reschedule_reason'      => 'required|string',
                'rescheduled_by'         => 'nullable|integer',
                'user_id'                => 'nullable|integer',
                'user_name'              => 'nullable|string',
                'notes'                  => 'nullable|string',

                'end_time'               => 'nullable',
                'taken_time_in_mins'     => 'nullable|integer|min:0',
                'technician_name'        => 'nullable|string',
                'zone'                   => 'nullable|string',
                'building'                => 'nullable|string',
                'unit'                   => 'nullable|string',
                'street'                 => 'nullable|string',
                'address'                => 'nullable|string',
                'customer_name'          => 'nullable|string',
                'customer_phone'         => 'nullable|string',
                'images'                 => 'nullable',
                'force'                  => 'nullable',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Validation error.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | 2. Require the existing schedule ID
            |--------------------------------------------------------------------------
            */
            $scheduleId = $payload['schedule_id']
                ?? $payload['technician_schedule_id']
                ?? $payload['id']
                ?? null;

            if (empty($scheduleId)) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Schedule ID is required to reschedule.',
                ], 422);
            }

            $existingSchedule = TechnicianScheduled::find($scheduleId);

            if (!$existingSchedule) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => "Technician schedule #{$scheduleId} not found.",
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | 3. Verify order, item and installation ownership
            |--------------------------------------------------------------------------
            */
            if (
                (string) $existingSchedule->order_id !==
                    (string) $payload['order_id']
                || (string) $existingSchedule->order_item_id !==
                    (string) $payload['order_item_id']
                || (string) $existingSchedule->order_installation_id !==
                    (string) $payload['order_installation_id']
            ) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'The supplied order, item or installation does not match the existing schedule.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | 4. Set reschedule fields
            |--------------------------------------------------------------------------
            */
            $payload['schedule_id'] = $existingSchedule->id;

            // Both the current schedule and history must say rescheduled.
            $payload['status'] = 'rescheduled';

            // Optional rescheduled_by; fallback to authenticated user or user_id.
            $payload['rescheduled_by'] = $payload['rescheduled_by']
                ?? Auth::id()
                ?? ($payload['user_id'] ?? null);

            // notes is optional; pass it only if supplied.
            if (!array_key_exists('notes', $payload)) {
                $payload['notes'] = null;
            }

            /*
            |--------------------------------------------------------------------------
            | 5. Execute the existing reschedule workflow
            |--------------------------------------------------------------------------
            | createSchedule() saves the previous snapshot to history and
            | updates technician_scheduled using the supplied status.
            */
            $request->merge($payload);

            $response = $this->createSchedule($request);

            return $response;

        } catch (\Throwable $e) {
            Log::error(
                'Error in ScheduleTechnicianController@rescheduleSchedule: '
                . $e->getMessage(),
                ['trace' => $e->getTraceAsString()]
            );

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Unable to reschedule technician: '
                    . $e->getMessage(),
            ], 500);
        }
    }



    /**
     * Get technician schedule reschedule history.
     *
     * Route: GET /api/admin/technician-schedule/history
     */
    public function scheduleHistory(Request $request): JsonResponse
    {
        try {
            $query = TechnicianScheduleHistory::with([
                'technicianSchedule.order:id,order_number,customer_name',
                'technicianSchedule.orderItem:id,product_name,product_code',
                'technicianSchedule.installation',
                'technician:id,name,email,phone',
                'rescheduledByUser:id,name,email',
            ]);

            if ($request->has('technician_scheduled_id')) {
                $query->where('technician_scheduled_id', $request->input('technician_scheduled_id'));
            }

            if ($request->has('schedule_id')) {
                $query->where('technician_scheduled_id', $request->input('schedule_id'));
            }

            if ($request->has('order_id')) {
                $query->whereHas('technicianSchedule', function ($q) use ($request) {
                    $q->where('order_id', $request->input('order_id'));
                });
            }

            if ($request->has('order_item_id')) {
                $query->whereHas('technicianSchedule', function ($q) use ($request) {
                    $q->where('order_item_id', $request->input('order_item_id'));
                });
            }

            if ($request->has('order_installation_id')) {
                $query->whereHas('technicianSchedule', function ($q) use ($request) {
                    $q->where('order_installation_id', $request->input('order_installation_id'));
                });
            }

            if ($request->has('technician_id')) {
                $query->where('technician_id', $request->input('technician_id'));
            }

            if ($request->has('scheduled_date')) {
                $query->whereDate('scheduled_date', $request->input('scheduled_date'));
            }

            $perPage = max(1, min((int) $request->input('per_page', 15), 100));
            $paginated = $query->orderBy('created_at', 'desc')->paginate($perPage);

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Technician schedule history retrieved successfully.',
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'last_page' => $paginated->lastPage(),
                ],
                'data' => $paginated->items(),
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Error retrieving schedule history: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * List all technician schedules with filtering and pagination.
     *
     * Route: GET /api/admin/technician-schedule/list
     */
    public function listSchedules(Request $request): JsonResponse
    {
        try {
            $query = TechnicianScheduled::with([
                'order:id,order_number,customer_name,customer_phone,status',
                'orderItem:id,product_name,product_code,status',
                'installation',
                'technician:id,name,email,phone',
            ]);

            if ($request->has('technician_id')) {
                $query->where('technician_id', $request->input('technician_id'));
            }

            if ($request->has('scheduled_date')) {
                $query->whereDate('scheduled_date', $request->input('scheduled_date'));
            }

            if ($request->has('status') && $request->input('status') !== 'all') {
                $query->where('status', $request->input('status'));
            }

            if ($request->has('order_id')) {
                $query->where('order_id', $request->input('order_id'));
            }

            $perPage = max(1, min((int) $request->input('per_page', 15), 100));
            $paginated = $query->orderBy('scheduled_date', 'desc')
                ->orderBy('start_time', 'asc')
                ->paginate($perPage);

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Technician schedules retrieved successfully.',
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'last_page' => $paginated->lastPage(),
                ],
                'data' => $paginated->items(),
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Error retrieving schedules: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Helper to normalize start time, end time, and duration in minutes into Carbon instances and strings.
     *
     * @param string $dateStr (YYYY-MM-DD)
     * @param string|null $startTimeStr
     * @param string|null $endTimeStr
     * @param int|null $takenTimeMins
     * @return array{start_dt: Carbon, end_dt: Carbon, start_str: string, end_str: string, duration_mins: int}
     */
    protected function resolveNormalizedTimes(
        string $dateStr,
        ?string $startTimeStr,
        ?string $endTimeStr,
        ?int $takenTimeMins
    ): array {
        $cleanStart = !empty($startTimeStr) ? trim($startTimeStr) : '09:00:00';
        $startDt = Carbon::parse("{$dateStr} {$cleanStart}");

        if (!empty($endTimeStr)) {
            $cleanEnd = trim($endTimeStr);
            $endDt = Carbon::parse("{$dateStr} {$cleanEnd}");

            if ($endDt->lessThanOrEqualTo($startDt)) {
                // If end time is earlier than start time, treat as cross-midnight or add default 60 mins
                $endDt = (clone $startDt)->addMinutes(60);
            }

            $duration = (int) $startDt->diffInMinutes($endDt);
        } elseif (!empty($takenTimeMins) && $takenTimeMins > 0) {
            $duration = $takenTimeMins;
            $endDt = (clone $startDt)->addMinutes($takenTimeMins);
        } else {
            // Default slot duration: 60 minutes
            $duration = 60;
            $endDt = (clone $startDt)->addMinutes(60);
        }

        return [
            'start_dt' => $startDt,
            'end_dt' => $endDt,
            'start_str' => $startDt->format('H:i:s'),
            'end_str' => $endDt->format('H:i:s'),
            'duration_mins' => $duration,
        ];
    }

    /**
     * Technician Receive Item
     * POST /api/admin/technician-schedule/receive
     */
    public function receiveSchedule(Request $request): JsonResponse
    {
        if ($request->isMethod('get')) {
            return $this->listSchedulesByStage($request, ['received'], 'Received schedules');
        }

        return $this->transitionScheduleStage($request, 'received', function (TechnicianScheduled $schedule, Request $request) {
            $techId = $request->input('technician_id');
            $update = [
                'status' => 'received',
                'received_at' => now(),
                'updated_by' => Auth::id() ?? ($request->input('updated_by') ?? $techId),
            ];
            if (!empty($techId)) {
                $tech = User::find($techId);
                $update['technician_id'] = $techId;
                if ($tech) {
                    $update['technician_name'] = $tech->name;
                }
            }
            if ($request->filled('notes')) {
                $update['notes'] = $request->input('notes');
            }
            $schedule->update($update);
        });
    }

    /**
     * Start Installation
     * POST /api/admin/technician-schedule/start
     */
    public function startInstallation(Request $request): JsonResponse
    {
        if ($request->isMethod('get')) {
            return $this->listSchedulesByStage($request, ['in_progress', 'started'], 'Technician started installations');
        }

        return $this->transitionScheduleStage($request, 'in_progress', function (TechnicianScheduled $schedule, Request $request) {

            $techId = $request->input('technician_id');

            $update = [
                'status' => 'in_progress',
                'started_at' => now(),
                'updated_by' => Auth::id() ?? ($request->input('updated_by') ?? $techId),
            ];

            if (!empty($techId)) {
                $tech = User::find($techId);

                $update['technician_id'] = $techId;

                if ($tech) {
                    $update['technician_name'] = $tech->name;
                }
            }

            if ($request->filled('notes')) {
                $update['notes'] = $request->input('notes');
            }

            $schedule->update($update);
        });
    }

    /**
     * Complete Installation (Admin / Operations)
     * POST /api/admin/technician-schedule/complete
     */
    public function completeInstallation(Request $request): JsonResponse
    {
        if ($request->isMethod('get')) {
            return $this->listSchedulesByStage($request, ['completed'], 'Completed installations');
        }

        return $this->transitionScheduleStage($request, 'completed', function (TechnicianScheduled $schedule, Request $request) {
            $now = now();
            $images = $request->input('images', []);
            if (!is_array($images)) {
                $images = array_filter([$images]);
            }

            $existingImages = is_array($schedule->images) ? $schedule->images : [];
            $mergedImages = array_values(array_unique(array_filter(array_merge($existingImages, $images))));

            $schedule->update([
                'status' => 'completed',
                'completed_at' => $now,
                'notes' => $request->input('notes') ?? $schedule->notes,
                'images' => !empty($mergedImages) ? $mergedImages : $schedule->images,
                'updated_by' => Auth::id() ?? $request->input('updated_by'),
            ]);

            if (!empty($images) && Schema::hasTable('installation_images')) {
                foreach ($images as $imgUrl) {
                    if (empty($imgUrl)) {
                        continue;
                    }
                    InstallationImage::create([
                        'order_id' => $schedule->order_id,
                        'order_number' => $schedule->order_number,
                        'order_item_id' => $schedule->order_item_id,
                        'order_installation_id' => $schedule->order_installation_id,
                        'after_install_image' => (string) $imgUrl,
                        'notes' => $request->input('notes'),
                    ]);
                }
            }

            if ($schedule->order_installation_id) {
                $instUpdate = ['completed_at' => $now];
                if (Schema::hasColumn('order_installations', 'status')) {
                    $instUpdate['status'] = 'completed';
                }
                if ($request->filled('notes') && Schema::hasColumn('order_installations', 'notes')) {
                    $instUpdate['notes'] = $request->input('notes');
                }
                if (!empty($mergedImages) && Schema::hasColumn('order_installations', 'images')) {
                    $instUpdate['images'] = $mergedImages;
                }
                OrderInstallation::where('id', $schedule->order_installation_id)->update($instUpdate);
            }

            if ($schedule->order_item_id) {
                OrderItem::where('id', $schedule->order_item_id)->update([
                    'status' => 'completed',
                ]);
            }
        });
    }

    /**
     * Mark Installation Pending (Exception Handling)
     * POST /api/admin/technician-schedule/mark-pending
     */
    public function markPending(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'pending_reason' => 'required|string|max:255',
            'pending_remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        return $this->transitionScheduleStage($request, 'installation_pending', function (TechnicianScheduled $schedule, Request $request) {
            $lastStage = $schedule->status !== 'installation_pending'
                ? $schedule->status
                : ($schedule->last_completed_stage ?: 'scheduled');

            $schedule->update([
                'last_completed_stage' => $lastStage,
                'status' => 'installation_pending',
                'pending_reason' => $request->input('pending_reason'),
                'pending_remarks' => $request->input('pending_remarks'),
                'updated_by' => Auth::id() ?? $request->input('updated_by'),
            ]);
        });
    }

    /**
     * Cancel / Unschedule Technician Schedule
     * POST /api/admin/technician-schedule/cancel
     */
    public function cancelSchedule(Request $request): JsonResponse
    {
        return $this->transitionScheduleStage($request, 'cancelled', function (TechnicianScheduled $schedule, Request $request) {
            $schedule->update([
                'status' => 'cancelled',
                'notes' => $request->input('notes') ?? $schedule->notes,
                'updated_by' => Auth::id() ?? $request->input('updated_by'),
            ]);

            if ($schedule->order_installation_id) {
                $instUpdate = ['is_scheduled_assigned' => false];
                if (Schema::hasColumn('order_installations', 'status')) {
                    $instUpdate['status'] = 'cancelled';
                }
                OrderInstallation::where('id', $schedule->order_installation_id)->update($instUpdate);
            }
        });
    }

    /**
     * Installation Pending Listing
     * GET /api/admin/installation-pending
     */
    public function installationPending(Request $request): JsonResponse
    {
        try {
            $perPage = max(1, min((int) ($request->input('per_page') ?? $request->query('per_page', 15)), 100));
            $today = Carbon::today()->toDateString();

            $query = TechnicianScheduled::with([
                'order:id,order_number,customer_name,customer_phone,delivery_address,status,total_amount,notes,created_at',
                'orderItem:id,order_id,line_item_id,product_id,product_name,product_code,barcode,image,quantity,unit_price,status,is_installable,assigned_to,assigned_user_name,picked_by,picked_user_name,picked_at',
                'installation:id,order_item_id,installation_type,installation_level,is_scheduled_assigned,status,created_at',
                'technician:id,name,email,phone,status',
            ])->where(function ($q) use ($today) {
                $q->where('status', 'installation_pending')
                    ->orWhere(function ($overdue) use ($today) {
                        $overdue->whereDate('scheduled_date', '<', $today)
                            ->whereNotIn('status', ['completed', 'cancelled']);
                    });
            });

            if ($request->filled('technician_id')) {
                $query->where('technician_id', $request->input('technician_id'));
            }

            $date = $request->input('scheduled_date') ?? $request->input('date');
            if (!empty($date)) {
                $query->whereDate('scheduled_date', $date);
            }

            $search = trim((string) ($request->input('search') ?? $request->input('q') ?? ''));
            if ($search !== '') {
                $cleanSearch = ltrim($search, '#');
                $query->where(function ($q) use ($search, $cleanSearch) {
                    $q->where('order_number', 'like', "%{$search}%")
                        ->orWhere('order_number', 'like', "%{$cleanSearch}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_phone', 'like', "%{$search}%")
                        ->orWhere('technician_name', 'like', "%{$search}%")
                        ->orWhere('pending_reason', 'like', "%{$search}%")
                        ->orWhereHas('orderItem', function ($iq) use ($search) {
                            $iq->where('product_name', 'like', "%{$search}%")
                                ->orWhere('product_code', 'like', "%{$search}%")
                                ->orWhere('barcode', 'like', "%{$search}%");
                        });
                });
            }

            $paginator = $query->orderBy('scheduled_date', 'asc')->orderBy('id', 'desc')->paginate($perPage);

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Installation pending items retrieved successfully.',
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                    'has_more_pages' => $paginator->hasMorePages(),
                ],
                'data' => $paginator->items(),
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Failed to fetch installation pending items: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Installation Status History
     * GET /api/admin/installation-history/{order_item_id}
     */
    public function installationHistory(Request $request, $orderItemId): JsonResponse
    {
        try {
            $orderItem = OrderItem::with(['order:id,order_number', 'installation'])->find($orderItemId);
            if (!$orderItem) {
                $orderItem = OrderItem::with(['order:id,order_number', 'installation'])
                    ->where('line_item_id', (string) $orderItemId)
                    ->first();
            }

            if (!$orderItem) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => "Order item '{$orderItemId}' not found.",
                ], 404);
            }

            $timeline = collect();

            // 1. OrderStatusLog entries for this item
            if (class_exists(OrderStatusLog::class) && Schema::hasTable('order_status_logs')) {
                $logs = OrderStatusLog::where('order_item_id', $orderItem->id)
                    ->orderBy('created_at', 'asc')
                    ->get();

                foreach ($logs as $log) {
                    $stage = match ($log->action) {
                        'schedule_assigned' => 'schedule_enabled',
                        'technician_scheduled' => 'scheduled',
                        'technician_rescheduled' => 'rescheduled',
                        'picker_assigned' => 'picker_assigned',
                        default => $log->new_status ?: $log->action,
                    };

                    $timeline->push([
                        'source' => 'order_status_logs',
                        'stage' => $stage,
                        'action' => $log->action,
                        'actor_name' => $log->user_name ?? 'System',
                        'timestamp' => $log->created_at?->toIso8601String(),
                        'reason' => null,
                        'notes' => $log->notes,
                    ]);
                }
            }

            // 2. TechnicianScheduleHistory entries
            $scheduleIds = TechnicianScheduled::where('order_item_id', $orderItem->id)->pluck('id');
            if ($scheduleIds->isNotEmpty()) {
                $histories = TechnicianScheduleHistory::with('rescheduledByUser:id,name')
                    ->whereIn('technician_scheduled_id', $scheduleIds)
                    ->orderBy('created_at', 'asc')
                    ->get();

                foreach ($histories as $h) {
                    $timeline->push([
                        'source' => 'technician_scheduled_history',
                        'stage' => $h->action ?: $h->status,
                        'action' => $h->action ?: $h->status,
                        'actor_name' => $h->actor_name ?? $h->rescheduledByUser?->name ?? 'System',
                        'timestamp' => $h->created_at?->toIso8601String(),
                        'reason' => $h->reschedule_reason,
                        'notes' => $h->notes,
                        'technician_id' => $h->technician_id,
                        'technician_name' => $h->technician_name,
                        'scheduled_date' => $h->scheduled_date?->toDateString(),
                        'start_time' => $h->start_time,
                        'end_time' => $h->end_time,
                    ]);
                }
            }

            // 3. Include picked_at if not already in logs
            if (!empty($orderItem->picked_at)) {
                $hasPicked = $timeline->contains(fn ($entry) => ($entry['stage'] ?? '') === 'picked');
                if (!$hasPicked) {
                    $timeline->push([
                        'source' => 'order_items',
                        'stage' => 'picked',
                        'action' => 'picked',
                        'actor_name' => $orderItem->picked_user_name ?? 'Warehouse Picker',
                        'timestamp' => Carbon::parse($orderItem->picked_at)->toIso8601String(),
                        'reason' => null,
                        'notes' => 'Item picked in main warehouse',
                    ]);
                }
            }

            $sorted = $timeline->sortBy('timestamp')->values()->all();

            return response()->json([
                'success' => true,
                'status' => 'success',
                'order_item_id' => $orderItem->id,
                'order_number' => $orderItem->order?->order_number,
                'count' => count($sorted),
                'data' => $sorted,
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Failed to fetch installation history: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Shared helper to transition a technician_scheduled record and log both history and audit entries.
     */
    private function transitionScheduleStage(Request $request, string $targetStage, callable $mutator): JsonResponse
    {
        try {
            $scheduleId = $request->input('schedule_id');
            $orderItemId = $request->input('order_item_id');

            $schedule = null;
            if (!empty($scheduleId)) {
                $schedule = TechnicianScheduled::find($scheduleId);
            }
            if (!$schedule && !empty($orderItemId)) {
                $schedule = TechnicianScheduled::where('order_item_id', $orderItemId)
                    ->whereNotIn('status', ['cancelled'])
                    ->latest('id')
                    ->first();
            }

            if (!$schedule) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Technician schedule not found.',
                ], 404);
            }

            $actorId = Auth::id() ?? ($request->input('updated_by') ?? $request->input('technician_id'));
            $actorUser = $actorId ? User::find($actorId) : null;
            $actorName = Auth::user()?->name ?? $actorUser?->name ?? 'Admin';

            $updatedSchedule = DB::transaction(function () use ($schedule, $request, $targetStage, $mutator, $actorId, $actorName) {
                $previousStatus = $schedule->status;
                $mutator($schedule, $request);
                $schedule->refresh();

                $historyData = [
                    'technician_scheduled_id' => $schedule->id,
                    'technician_id' => $schedule->technician_id,
                    'technician_name' => $schedule->technician_name,
                    'scheduled_date' => $schedule->scheduled_date,
                    'start_time' => $schedule->start_time,
                    'end_time' => $schedule->end_time,
                    'taken_time_in_mins' => $schedule->taken_time_in_mins,
                    'status' => $schedule->status,
                    'notes' => $request->input('notes') ?? $request->input('pending_remarks') ?? $schedule->notes,
                    'reschedule_reason' => $request->input('pending_reason') ?? $request->input('reason'),
                    'rescheduled_by' => $actorId,
                ];
                if (Schema::hasColumn('technician_scheduled_history', 'action')) {
                    $historyData['action'] = $targetStage;
                }
                if (Schema::hasColumn('technician_scheduled_history', 'actor_name')) {
                    $historyData['actor_name'] = $actorName;
                }
                TechnicianScheduleHistory::create($historyData);

                if (class_exists(OrderStatusLog::class)) {
                    OrderStatusLog::create([
                        'order_id' => $schedule->order_id,
                        'order_item_id' => $schedule->order_item_id,
                        'user_id' => $actorId ?? $schedule->technician_id,
                        'user_name' => $actorName,
                        'action' => $targetStage,
                        'old_status' => $previousStatus,
                        'new_status' => $schedule->status,
                        'notes' => $request->input('notes')
                            ?? $request->input('pending_remarks')
                            ?? $request->input('pending_reason')
                            ?? "Schedule transitioned from {$previousStatus} to {$targetStage}",
                    ]);
                }

                return $schedule;
            });

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => "Schedule updated to {$targetStage} successfully.",
                'data' => $updatedSchedule->fresh(['order', 'orderItem', 'installation', 'technician:id,name,email,phone']),
            ], 200);
        } catch (Throwable $e) {
            Log::error("Error in ScheduleTechnicianController stage transition ({$targetStage}): " . $e->getMessage());

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Failed to update schedule: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Shared helper to list all schedules for a given stage across all technicians and dates,
     * with optional filters (technician_id, schedule_id, order_item_id, scheduled_date, search).
     */
    private function listSchedulesByStage(Request $request, array $statuses, string $label): JsonResponse
    {
        try {
            $perPage = max(1, min((int) ($request->input('per_page') ?? $request->query('per_page', 15)), 100));
            $isAll = $request->boolean('all') || $request->input('per_page') === 'all';

            $query = TechnicianScheduled::with([
                'order:id,order_number,customer_name,customer_phone,delivery_address,status,total_amount,notes,created_at',
                'orderItem:id,order_id,line_item_id,product_id,product_name,product_code,barcode,image,quantity,unit_price,status,is_installable,assigned_to,assigned_user_name,picked_by,picked_user_name,picked_at',
                'installation:id,order_item_id,installation_type,installation_level,is_scheduled_assigned,status,created_at',
                'technician:id,name,email,phone,status',
            ])->whereIn('status', $statuses);

            if ($request->filled('schedule_id') || $request->filled('id')) {
                $query->where('id', $request->input('schedule_id') ?? $request->input('id'));
            }
            if ($request->filled('order_item_id')) {
                $query->where('order_item_id', $request->input('order_item_id'));
            }
            if ($request->filled('order_id')) {
                $query->where('order_id', $request->input('order_id'));
            }
            if ($request->filled('order_number')) {
                $orderNum = trim((string) $request->input('order_number'));
                $cleanNum = ltrim($orderNum, '#');
                $query->where(function ($q) use ($orderNum, $cleanNum) {
                    $q->where('order_number', $orderNum)
                        ->orWhere('order_number', $cleanNum)
                        ->orWhere('order_number', '#' . $cleanNum);
                });
            }
            if ($request->filled('technician_id')) {
                $query->where('technician_id', $request->input('technician_id'));
            }
            $date = $request->input('scheduled_date') ?? $request->input('date');
            if (!empty($date)) {
                $query->whereDate('scheduled_date', $date);
            }

            $search = trim((string) ($request->input('search') ?? $request->input('q') ?? ''));
            if ($search !== '') {
                $cleanSearch = ltrim($search, '#');
                $query->where(function ($q) use ($search, $cleanSearch) {
                    $q->where('order_number', 'like', "%{$search}%")
                        ->orWhere('order_number', 'like', "%{$cleanSearch}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_phone', 'like', "%{$search}%")
                        ->orWhere('technician_name', 'like', "%{$search}%")
                        ->orWhereHas('orderItem', function ($iq) use ($search) {
                            $iq->where('product_name', 'like', "%{$search}%")
                                ->orWhere('product_code', 'like', "%{$search}%")
                                ->orWhere('barcode', 'like', "%{$search}%");
                        });
                });
            }

            $query->orderBy('updated_at', 'desc')->orderBy('id', 'desc');

            $addStatusLabel = function (TechnicianScheduled $row) {
                $row->setAttribute('status_label', match ($row->status) {
                    'in_progress', 'started' => 'Technician Start',
                    'completed' => 'Completed',
                    'received' => 'Received',
                    default => ucfirst(str_replace('_', ' ', (string) $row->status)),
                });
                return $row;
            };

            if ($isAll) {
                $items = $query->get()->map($addStatusLabel);
                return response()->json([
                    'success' => true,
                    'status' => 'success',
                    'message' => "{$label} retrieved successfully.",
                    'total' => $items->count(),
                    'data' => $items,
                ], 200);
            }

            $paginator = $query->paginate($perPage);
            $items = collect($paginator->items())->map($addStatusLabel)->values();

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => "{$label} retrieved successfully.",
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                    'has_more_pages' => $paginator->hasMorePages(),
                ],
                'data' => $items,
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => "Failed to retrieve {$label}: " . $e->getMessage(),
            ], 500);
        }
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TechnicianScheduled extends Model
{
    use HasFactory;

    protected $table = 'technician_scheduled';

    protected $fillable = [
        'order_id',
        'order_number',
        'order_item_id',
        'order_installation_id',
        'technician_id',
        'technician_name',
        'scheduled_date',
        'start_time',
        'end_time',
        'taken_time_in_mins',
        'scheduled_at',
        'received_at',
        'started_at',
        'rescheduled_at',
        'zone',
        'building',
        'unit',
        'street',
        'address',
        'customer_name',
        'customer_phone',
        'status',
        'pending_reason',
        'pending_remarks',
        'last_completed_stage',
        'notes',
        'images',
        'completed_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'scheduled_date'     => 'date',
        'scheduled_at'       => 'datetime',
        'received_at'        => 'datetime',
        'started_at'         => 'datetime',
        'rescheduled_at'     => 'datetime',
        'taken_time_in_mins' => 'integer',
        'completed_at'       => 'datetime',
        'images'             => 'array',
    ];

    /**
     * Get the order associated with this schedule.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * Get the order item (installation required item) associated with this schedule.
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    /**
     * Get the order installation details if linked.
     */
    public function installation(): BelongsTo
    {
        return $this->belongsTo(OrderInstallation::class, 'order_installation_id');
    }

    /**
     * Get the technician user assigned to this schedule.
     */
    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    /**
     * Get previous schedule records before rescheduling.
     */
    public function histories(): HasMany
    {
        return $this->hasMany(TechnicianScheduleHistory::class, 'technician_scheduled_id')->orderBy('id', 'desc');
    }

    /**
     * Get the user who created this schedule.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the user who last updated this schedule.
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Dynamically count reschedules from history without extra database columns.
     */
    public function getRescheduleCountAttribute(): int
    {
        return $this->histories()->count();
    }

    /**
     * Retrieve reschedule timestamp from column or fall back to latest history record.
     */
    public function getRescheduledAtAttribute($value = null)
    {
        if (!empty($value)) {
            return \Carbon\Carbon::parse($value);
        }

        return $this->histories()->latest()->value('created_at');
    }
}

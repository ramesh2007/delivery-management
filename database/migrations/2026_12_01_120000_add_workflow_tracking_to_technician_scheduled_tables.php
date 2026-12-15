<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('technician_scheduled')) {
            Schema::table('technician_scheduled', function (Blueprint $table) {
                if (!Schema::hasColumn('technician_scheduled', 'received_at')) {
                    $table->timestamp('received_at')->nullable()->after('scheduled_at');
                }
                if (!Schema::hasColumn('technician_scheduled', 'started_at')) {
                    $table->timestamp('started_at')->nullable()->after('received_at');
                }
                if (!Schema::hasColumn('technician_scheduled', 'rescheduled_at')) {
                    $table->timestamp('rescheduled_at')->nullable()->after('started_at');
                }
                if (!Schema::hasColumn('technician_scheduled', 'pending_reason')) {
                    $table->string('pending_reason')->nullable()->after('status');
                }
                if (!Schema::hasColumn('technician_scheduled', 'pending_remarks')) {
                    $table->text('pending_remarks')->nullable()->after('pending_reason');
                }
                if (!Schema::hasColumn('technician_scheduled', 'last_completed_stage')) {
                    $table->string('last_completed_stage')->nullable()->after('pending_remarks');
                }
                if (!Schema::hasColumn('technician_scheduled', 'created_by')) {
                    $table->unsignedBigInteger('created_by')->nullable()->after('completed_at');
                }
                if (!Schema::hasColumn('technician_scheduled', 'updated_by')) {
                    $table->unsignedBigInteger('updated_by')->nullable()->after('created_by');
                }
            });

            Schema::table('technician_scheduled', function (Blueprint $table) {
                $table->index(['scheduled_date', 'status'], 'idx_ts_date_status');
                $table->index(['technician_id', 'scheduled_date'], 'idx_ts_tech_date');
                $table->index('order_item_id', 'idx_ts_order_item');
            });
        }

        if (Schema::hasTable('technician_scheduled_history')) {
            Schema::table('technician_scheduled_history', function (Blueprint $table) {
                if (!Schema::hasColumn('technician_scheduled_history', 'action')) {
                    $table->string('action')->nullable()->after('status');
                }
                if (!Schema::hasColumn('technician_scheduled_history', 'actor_name')) {
                    $table->string('actor_name')->nullable()->after('rescheduled_by');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('technician_scheduled')) {
            Schema::table('technician_scheduled', function (Blueprint $table) {
                $table->dropIndex('idx_ts_date_status');
                $table->dropIndex('idx_ts_tech_date');
                $table->dropIndex('idx_ts_order_item');

                $cols = [
                    'received_at',
                    'started_at',
                    'rescheduled_at',
                    'pending_reason',
                    'pending_remarks',
                    'last_completed_stage',
                    'created_by',
                    'updated_by',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('technician_scheduled', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('technician_scheduled_history')) {
            Schema::table('technician_scheduled_history', function (Blueprint $table) {
                foreach (['action', 'actor_name'] as $col) {
                    if (Schema::hasColumn('technician_scheduled_history', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};


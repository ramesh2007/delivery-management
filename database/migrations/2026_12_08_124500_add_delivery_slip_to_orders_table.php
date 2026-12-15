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
        if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'delivery_slip')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->text('delivery_slip')->nullable()->after('delivered_at');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'delivery_slip')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('delivery_slip');
            });
        }
    }
};

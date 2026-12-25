<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('order_sync_settings')) {
            return;
        }

        Schema::table('order_sync_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('order_sync_settings', 'last_run_at')) {
                $table->timestamp('last_run_at')->nullable()->after('carrier_id');
            }
            if (!Schema::hasColumn('order_sync_settings', 'last_status')) {
                $table->string('last_status', 20)->nullable()->after('last_run_at');
            }
            if (!Schema::hasColumn('order_sync_settings', 'last_failed_at')) {
                $table->timestamp('last_failed_at')->nullable()->after('last_status');
            }
            if (!Schema::hasColumn('order_sync_settings', 'last_error')) {
                $table->text('last_error')->nullable()->after('last_failed_at');
            }
            if (!Schema::hasColumn('order_sync_settings', 'last_order_id')) {
                $table->unsignedBigInteger('last_order_id')->nullable()->after('last_error');
            }
        });
    }

    public function down(): void
    {
        // Additive migration: keep tracking columns intact on rollback.
    }
};

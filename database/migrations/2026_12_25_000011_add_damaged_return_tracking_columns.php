<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_pva')) {
            Schema::table('order_pva', function (Blueprint $table) {
                if (!Schema::hasColumn('order_pva', 'damaged_quantity')) {
                    $table->decimal('damaged_quantity', 10, 2)->default(0)->after('quantity');
                }
            });
        }

        if (Schema::hasTable('shipments')) {
            Schema::table('shipments', function (Blueprint $table) {
                if (!Schema::hasColumn('shipments', 'damaged_mouvement_id')) {
                    $table->unsignedBigInteger('damaged_mouvement_id')->nullable()->index()->after('mouvement_id');
                }
            });
        }
    }

    public function down(): void
    {
        // Additive migration: keep return tracking columns intact on rollback.
    }
};

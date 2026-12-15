<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Extend the existing finance tables only.
     *
     * The live database contains columns from migrations that are no longer
     * present in this checkout. Every addition is therefore guarded so this
     * migration is safe on both the live schema and a clean installation.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (!Schema::hasColumn('payments', 'payment_type')) {
                $table->string('payment_type', 32)->nullable();
            }
            if (!Schema::hasColumn('payments', 'payee_type')) {
                $table->string('payee_type', 120)->nullable();
            }
            if (!Schema::hasColumn('payments', 'payee_id')) {
                $table->unsignedBigInteger('payee_id')->nullable();
            }
            if (!Schema::hasColumn('payments', 'batch_code')) {
                $table->string('batch_code', 120)->nullable()->index();
            }
            if (!Schema::hasColumn('payments', 'settlement_amount')) {
                $table->decimal('settlement_amount', 15, 2)->nullable();
            }
            if (!Schema::hasColumn('payments', 'settlement_reference')) {
                $table->string('settlement_reference', 120)->nullable()->unique();
            }
            if (!Schema::hasColumn('payments', 'event_type')) {
                $table->string('event_type', 32)->nullable();
            }
        });

        Schema::table('paymentables', function (Blueprint $table) {
            if (!Schema::hasColumn('paymentables', 'line_type')) {
                $table->string('line_type', 32)->nullable();
            }
            $table->decimal('amount', 15, 2)->default(0)->change();
            $table->decimal('commission', 15, 2)->default(0)->change();
            $table->unsignedBigInteger('compensationable_id')->nullable()->change();
        });

        Schema::table('transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('transactions', 'supplier_id')) {
                $table->unsignedBigInteger('supplier_id')->nullable()->index();
            }
            if (!Schema::hasColumn('transactions', 'carrier_id')) {
                $table->unsignedBigInteger('carrier_id')->nullable()->index();
            }
            if (!Schema::hasColumn('transactions', 'direction')) {
                $table->string('direction', 3)->nullable()->index();
            }
            if (!Schema::hasColumn('transactions', 'category')) {
                $table->string('category', 50)->nullable()->index();
            }
            $table->decimal('amount', 15, 2)->change();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->decimal('amount', 15, 2)->change();
        });
    }

    public function down(): void
    {
        // Finance data is append-only after rollout. Do not remove columns
        // because the live database already contains legacy finance data.
    }
};

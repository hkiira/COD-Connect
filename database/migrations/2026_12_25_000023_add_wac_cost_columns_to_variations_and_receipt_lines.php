<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_variation_attribute')) {
            $hasWac = Schema::hasColumn('product_variation_attribute', 'wac_cost');
            $hasLastReceipt = Schema::hasColumn('product_variation_attribute', 'last_receipt_cost');

            if (!$hasWac || !$hasLastReceipt) {
                Schema::table('product_variation_attribute', function (Blueprint $table) use ($hasWac, $hasLastReceipt) {
                    if (!$hasWac) {
                        $table->decimal('wac_cost', 12, 4)->nullable();
                    }
                    if (!$hasLastReceipt) {
                        $table->decimal('last_receipt_cost', 12, 4)->nullable();
                    }
                });
            }
        }

        if (Schema::hasTable('supplier_order_pva')) {
            $hasWacBefore = Schema::hasColumn('supplier_order_pva', 'wac_before');
            $hasWacAfter = Schema::hasColumn('supplier_order_pva', 'wac_after');
            $hasStockBefore = Schema::hasColumn('supplier_order_pva', 'stock_before_wac');

            if (!$hasWacBefore || !$hasWacAfter || !$hasStockBefore) {
                Schema::table('supplier_order_pva', function (Blueprint $table) use ($hasWacBefore, $hasWacAfter, $hasStockBefore) {
                    if (!$hasWacBefore) {
                        $table->decimal('wac_before', 12, 4)->nullable();
                    }
                    if (!$hasWacAfter) {
                        $table->decimal('wac_after', 12, 4)->nullable();
                    }
                    if (!$hasStockBefore) {
                        $table->decimal('stock_before_wac', 12, 2)->nullable();
                    }
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('supplier_order_pva')) {
            $drops = [];
            foreach (['wac_before', 'wac_after', 'stock_before_wac'] as $col) {
                if (Schema::hasColumn('supplier_order_pva', $col)) {
                    $drops[] = $col;
                }
            }
            if ($drops !== []) {
                Schema::table('supplier_order_pva', function (Blueprint $table) use ($drops) {
                    $table->dropColumn($drops);
                });
            }
        }

        if (Schema::hasTable('product_variation_attribute')) {
            $drops = [];
            foreach (['wac_cost', 'last_receipt_cost'] as $col) {
                if (Schema::hasColumn('product_variation_attribute', $col)) {
                    $drops[] = $col;
                }
            }
            if ($drops !== []) {
                Schema::table('product_variation_attribute', function (Blueprint $table) use ($drops) {
                    $table->dropColumn($drops);
                });
            }
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supplier_receipts')) {
            $hasTargetOrder = Schema::hasColumn('supplier_receipts', 'target_supplier_order_id');
            $hasDamagedMvt = Schema::hasColumn('supplier_receipts', 'damaged_mouvement_id');

            if (!$hasTargetOrder || !$hasDamagedMvt) {
                Schema::table('supplier_receipts', function (Blueprint $table) use ($hasTargetOrder, $hasDamagedMvt) {
                    if (!$hasTargetOrder) {
                        $table->unsignedBigInteger('target_supplier_order_id')->nullable()->index('idx_sr_target_po');
                    }
                    if (!$hasDamagedMvt) {
                        $table->unsignedBigInteger('damaged_mouvement_id')->nullable()->index('idx_sr_damaged_mvt');
                    }
                });
            }
        }

        if (Schema::hasTable('supplier_order_pva')) {
            $hasExpected = Schema::hasColumn('supplier_order_pva', 'expected_quantity');
            $hasDamaged = Schema::hasColumn('supplier_order_pva', 'damaged_quantity');
            $hasReason = Schema::hasColumn('supplier_order_pva', 'discrepancy_reason');
            $hasNote = Schema::hasColumn('supplier_order_pva', 'discrepancy_note');
            $hasPoPrice = Schema::hasColumn('supplier_order_pva', 'po_unit_price');
            $hasVariance = Schema::hasColumn('supplier_order_pva', 'price_variance_pct');

            if (!$hasExpected || !$hasDamaged || !$hasReason || !$hasNote || !$hasPoPrice || !$hasVariance) {
                Schema::table('supplier_order_pva', function (Blueprint $table) use (
                    $hasExpected,
                    $hasDamaged,
                    $hasReason,
                    $hasNote,
                    $hasPoPrice,
                    $hasVariance
                ) {
                    if (!$hasExpected) {
                        $table->decimal('expected_quantity', 10, 2)->nullable();
                    }
                    if (!$hasDamaged) {
                        $table->decimal('damaged_quantity', 10, 2)->default(0);
                    }
                    if (!$hasReason) {
                        $table->string('discrepancy_reason', 64)->nullable();
                    }
                    if (!$hasNote) {
                        $table->string('discrepancy_note', 255)->nullable();
                    }
                    if (!$hasPoPrice) {
                        $table->decimal('po_unit_price', 12, 4)->nullable();
                    }
                    if (!$hasVariance) {
                        $table->decimal('price_variance_pct', 8, 2)->nullable();
                    }
                });
            }
        }

        if (!Schema::hasTable('supplier_pva_price_history')) {
            Schema::create('supplier_pva_price_history', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('account_id');
                $table->unsignedBigInteger('supplier_id');
                $table->unsignedBigInteger('product_variation_attribute_id');
                $table->decimal('previous_price', 12, 4)->nullable();
                $table->decimal('new_price', 12, 4);
                $table->decimal('change_pct', 8, 2)->nullable();
                $table->string('source_type', 32);
                $table->unsignedBigInteger('source_id')->nullable();
                $table->unsignedBigInteger('account_user_id')->nullable();
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->index(['account_id', 'supplier_id', 'product_variation_attribute_id'], 'idx_sup_pva_price_hist_lookup');
                $table->index(['source_type', 'source_id'], 'idx_sup_pva_price_hist_src');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_pva_price_history');

        if (Schema::hasTable('supplier_order_pva')) {
            $drops = [];
            foreach ([
                'expected_quantity',
                'damaged_quantity',
                'discrepancy_reason',
                'discrepancy_note',
                'po_unit_price',
                'price_variance_pct',
            ] as $col) {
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

        if (Schema::hasTable('supplier_receipts')) {
            $hasTargetOrder = Schema::hasColumn('supplier_receipts', 'target_supplier_order_id');
            $hasDamagedMvt = Schema::hasColumn('supplier_receipts', 'damaged_mouvement_id');

            if ($hasTargetOrder || $hasDamagedMvt) {
                Schema::table('supplier_receipts', function (Blueprint $table) use ($hasTargetOrder, $hasDamagedMvt) {
                    if ($hasTargetOrder) {
                        $table->dropIndex('idx_sr_target_po');
                        $table->dropColumn('target_supplier_order_id');
                    }
                    if ($hasDamagedMvt) {
                        $table->dropIndex('idx_sr_damaged_mvt');
                        $table->dropColumn('damaged_mouvement_id');
                    }
                });
            }
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $database = DB::getDatabaseName();

            return DB::table('information_schema.STATISTICS')
                ->where('TABLE_SCHEMA', $database)
                ->where('TABLE_NAME', $table)
                ->where('INDEX_NAME', $indexName)
                ->exists();
        }

        if ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list(\"{$table}\")");
            foreach ($indexes as $index) {
                if (($index->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        try {
            $indexes = Schema::getIndexes($table);
            foreach ($indexes as $index) {
                if (($index['name'] ?? null) === $indexName) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    public function up(): void
    {
        // 1. Deduplicate warehouse_pva and enforce unique index on (warehouse_id, product_variation_attribute_id)
        if (Schema::hasTable('warehouse_pva')) {
            $duplicates = DB::table('warehouse_pva')
                ->select(
                    'warehouse_id',
                    'product_variation_attribute_id',
                    DB::raw('MIN(id) as keep_id'),
                    DB::raw('SUM(quantity) as total_qty'),
                    DB::raw('COUNT(*) as cnt')
                )
                ->groupBy('warehouse_id', 'product_variation_attribute_id')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($duplicates as $dup) {
                DB::table('warehouse_pva')
                    ->where('id', $dup->keep_id)
                    ->update([
                        'quantity' => (float) $dup->total_qty,
                        'updated_at' => now(),
                    ]);

                DB::table('warehouse_pva')
                    ->where('warehouse_id', $dup->warehouse_id)
                    ->where('product_variation_attribute_id', $dup->product_variation_attribute_id)
                    ->where('id', '!=', $dup->keep_id)
                    ->delete();
            }

            if (!$this->indexExists('warehouse_pva', 'warehouse_pva_wh_pva_unique')) {
                Schema::table('warehouse_pva', function (Blueprint $table) {
                    $table->unique(
                        ['warehouse_id', 'product_variation_attribute_id'],
                        'warehouse_pva_wh_pva_unique'
                    );
                });
            }
        }

        // 2. Create inventory_settings (InnoDB)
        if (!Schema::hasTable('inventory_settings')) {
            Schema::create('inventory_settings', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('account_id')->unique();
                $table->boolean('block_negative_stock')->nullable();
                $table->boolean('allow_negative_stock_override')->default(true);
                $table->unsignedSmallInteger('default_low_stock_threshold')->nullable();
                $table->timestamps();
            });
        }

        // 3. Extend stock_adjustments with event metadata & index
        if (Schema::hasTable('stock_adjustments')) {
            $hasEventType = Schema::hasColumn('stock_adjustments', 'event_type');
            $hasRefType = Schema::hasColumn('stock_adjustments', 'reference_type');
            $hasRefId = Schema::hasColumn('stock_adjustments', 'reference_id');

            if (!$hasEventType || !$hasRefType || !$hasRefId) {
                Schema::table('stock_adjustments', function (Blueprint $table) use ($hasEventType, $hasRefType, $hasRefId) {
                    if (!$hasEventType) {
                        $table->string('event_type', 40)->default('adjustment')->after('reason');
                    }
                    if (!$hasRefType) {
                        $table->string('reference_type', 80)->nullable()->after('event_type');
                    }
                    if (!$hasRefId) {
                        $table->unsignedBigInteger('reference_id')->nullable()->after('reference_type');
                    }
                });
            }

            if (
                Schema::hasColumn('stock_adjustments', 'account_id')
                && Schema::hasColumn('stock_adjustments', 'event_type')
                && !$this->indexExists('stock_adjustments', 'stock_adjustments_account_event_idx')
            ) {
                Schema::table('stock_adjustments', function (Blueprint $table) {
                    $table->index(['account_id', 'event_type'], 'stock_adjustments_account_event_idx');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_adjustments')) {
            if ($this->indexExists('stock_adjustments', 'stock_adjustments_account_event_idx')) {
                Schema::table('stock_adjustments', function (Blueprint $table) {
                    $table->dropIndex('stock_adjustments_account_event_idx');
                });
            }

            $drops = [];
            foreach (['event_type', 'reference_type', 'reference_id'] as $col) {
                if (Schema::hasColumn('stock_adjustments', $col)) {
                    $drops[] = $col;
                }
            }
            if ($drops !== []) {
                Schema::table('stock_adjustments', function (Blueprint $table) use ($drops) {
                    $table->dropColumn($drops);
                });
            }
        }

        Schema::dropIfExists('inventory_settings');

        if (Schema::hasTable('warehouse_pva') && $this->indexExists('warehouse_pva', 'warehouse_pva_wh_pva_unique')) {
            Schema::table('warehouse_pva', function (Blueprint $table) {
                $table->dropUnique('warehouse_pva_wh_pva_unique');
            });
        }
    }
};

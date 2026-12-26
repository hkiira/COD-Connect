<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function ensureInnoDb(string $table): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $row = DB::selectOne(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );

        $engine = $row ? strtoupper((string) ($row->ENGINE ?? $row->engine ?? '')) : '';
        if ($engine !== '' && $engine !== 'INNODB') {
            DB::statement("ALTER TABLE `{$table}` ENGINE=InnoDB");
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return DB::table('information_schema.STATISTICS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', $table)
                ->where('INDEX_NAME', $indexName)
                ->exists();
        }

        if ($driver === 'sqlite') {
            foreach (DB::select("PRAGMA index_list(\"{$table}\")") as $index) {
                if (($index->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        try {
            foreach (Schema::getIndexes($table) as $index) {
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
        // Safeguard 1: Guarantee transactional InnoDB storage engine on stock movement & audit tables.
        foreach (['mouvements', 'mouvement_pva', 'stock_adjustments'] as $table) {
            $this->ensureInnoDb($table);
        }

        if (Schema::hasTable('mouvements')) {
            Schema::table('mouvements', function (Blueprint $table) {
                if (!Schema::hasColumn('mouvements', 'account_id')) {
                    $table->unsignedBigInteger('account_id')->nullable()->after('id');
                }
                if (!Schema::hasColumn('mouvements', 'transfer_status')) {
                    $table->string('transfer_status', 24)->nullable()->after('statut');
                }
                if (!Schema::hasColumn('mouvements', 'dispatched_at')) {
                    $table->timestamp('dispatched_at')->nullable()->after('transfer_status');
                }
                if (!Schema::hasColumn('mouvements', 'received_at')) {
                    $table->timestamp('received_at')->nullable()->after('dispatched_at');
                }
                if (!Schema::hasColumn('mouvements', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('received_at');
                }
                if (!Schema::hasColumn('mouvements', 'dispatched_by')) {
                    $table->unsignedBigInteger('dispatched_by')->nullable()->after('cancelled_at');
                }
                if (!Schema::hasColumn('mouvements', 'received_by')) {
                    $table->unsignedBigInteger('received_by')->nullable()->after('dispatched_by');
                }
                if (!Schema::hasColumn('mouvements', 'cancelled_by')) {
                    $table->unsignedBigInteger('cancelled_by')->nullable()->after('received_by');
                }
                if (!Schema::hasColumn('mouvements', 'source_stock_applied')) {
                    $table->boolean('source_stock_applied')->default(false)->after('cancelled_by');
                }
                if (!Schema::hasColumn('mouvements', 'destination_stock_applied')) {
                    $table->boolean('destination_stock_applied')->default(false)->after('source_stock_applied');
                }
                if (!Schema::hasColumn('mouvements', 'discrepancy_mouvement_id')) {
                    $table->unsignedBigInteger('discrepancy_mouvement_id')->nullable()->after('destination_stock_applied');
                }
            });

            if (Schema::hasColumn('mouvements', 'account_id') && !$this->indexExists('mouvements', 'mouvements_account_id_index')) {
                Schema::table('mouvements', function (Blueprint $table) {
                    $table->index('account_id', 'mouvements_account_id_index');
                });
            }

            if (Schema::hasColumn('mouvements', 'transfer_status') && !$this->indexExists('mouvements', 'mouvements_transfer_status_index')) {
                Schema::table('mouvements', function (Blueprint $table) {
                    $table->index('transfer_status', 'mouvements_transfer_status_index');
                });
            }

            // Backfill mouvements.account_id from account_user, then fallback from warehouses.
            if (Schema::hasColumn('mouvements', 'account_id')) {
                if (Schema::hasTable('account_user')) {
                    DB::table('mouvements')
                        ->whereNull('account_id')
                        ->whereNotNull('account_user_id')
                        ->update([
                            'account_id' => DB::raw('(SELECT au.account_id FROM account_user au WHERE au.id = mouvements.account_user_id LIMIT 1)'),
                        ]);
                }

                if (Schema::hasTable('warehouses')) {
                    DB::table('mouvements')
                        ->whereNull('account_id')
                        ->whereNotNull('from_warehouse')
                        ->update([
                            'account_id' => DB::raw('(SELECT w.account_id FROM warehouses w WHERE w.id = mouvements.from_warehouse LIMIT 1)'),
                        ]);

                    DB::table('mouvements')
                        ->whereNull('account_id')
                        ->whereNotNull('to_warehouse')
                        ->update([
                            'account_id' => DB::raw('(SELECT w.account_id FROM warehouses w WHERE w.id = mouvements.to_warehouse LIMIT 1)'),
                        ]);
                }
            }

            // Backfill legacy applied warehouse transfers.
            if (
                Schema::hasColumn('mouvements', 'transfer_status')
                && Schema::hasColumn('mouvements', 'source_stock_applied')
                && Schema::hasColumn('mouvements', 'destination_stock_applied')
            ) {
                DB::table('mouvements')
                    ->whereIn('mouvement_type_id', [1, 4])
                    ->whereNotNull('from_warehouse')
                    ->whereNotNull('to_warehouse')
                    ->where('statut', 1)
                    ->whereNull('transfer_status')
                    ->update([
                        'transfer_status' => 'received',
                        'source_stock_applied' => true,
                        'destination_stock_applied' => true,
                    ]);
            }
        }

        if (Schema::hasTable('mouvement_pva')) {
            Schema::table('mouvement_pva', function (Blueprint $table) {
                if (!Schema::hasColumn('mouvement_pva', 'received_quantity')) {
                    $table->decimal('received_quantity', 12, 2)->nullable()->after('quantity');
                }
                if (!Schema::hasColumn('mouvement_pva', 'damaged_quantity')) {
                    $table->decimal('damaged_quantity', 12, 2)->default(0)->after('received_quantity');
                }
                if (!Schema::hasColumn('mouvement_pva', 'discrepancy_reason')) {
                    $table->string('discrepancy_reason', 255)->nullable()->after('damaged_quantity');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mouvement_pva')) {
            $drops = [];
            foreach (['received_quantity', 'damaged_quantity', 'discrepancy_reason'] as $col) {
                if (Schema::hasColumn('mouvement_pva', $col)) {
                    $drops[] = $col;
                }
            }
            if ($drops !== []) {
                Schema::table('mouvement_pva', function (Blueprint $table) use ($drops) {
                    $table->dropColumn($drops);
                });
            }
        }

        if (Schema::hasTable('mouvements')) {
            if ($this->indexExists('mouvements', 'mouvements_account_id_index')) {
                Schema::table('mouvements', function (Blueprint $table) {
                    $table->dropIndex('mouvements_account_id_index');
                });
            }
            if ($this->indexExists('mouvements', 'mouvements_transfer_status_index')) {
                Schema::table('mouvements', function (Blueprint $table) {
                    $table->dropIndex('mouvements_transfer_status_index');
                });
            }

            $drops = [];
            foreach ([
                'account_id',
                'transfer_status',
                'dispatched_at',
                'received_at',
                'cancelled_at',
                'dispatched_by',
                'received_by',
                'cancelled_by',
                'source_stock_applied',
                'destination_stock_applied',
                'discrepancy_mouvement_id',
            ] as $col) {
                if (Schema::hasColumn('mouvements', $col)) {
                    $drops[] = $col;
                }
            }
            if ($drops !== []) {
                Schema::table('mouvements', function (Blueprint $table) use ($drops) {
                    $table->dropColumn($drops);
                });
            }
        }
    }
};

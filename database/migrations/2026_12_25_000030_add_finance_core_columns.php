<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $tables = ['payments', 'paymentables', 'expenses', 'shipments', 'transactions', 'account_user'];
            foreach ($tables as $table) {
                if (!Schema::hasTable($table)) {
                    continue;
                }
                $info = DB::selectOne(
                    'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                    [$table]
                );
                $engine = $info->ENGINE ?? null;
                if ($engine !== null && strcasecmp($engine, 'InnoDB') !== 0) {
                    DB::statement("ALTER TABLE `{$table}` ENGINE=InnoDB");
                }
            }
        }

        if (Schema::hasTable('paymentables')) {
            Schema::table('paymentables', function (Blueprint $table) {
                if (!Schema::hasColumn('paymentables', 'base_amount')) {
                    $table->decimal('base_amount', 10, 2)->nullable()->after('amount');
                }
                if (!Schema::hasColumn('paymentables', 'is_manual_override')) {
                    $table->boolean('is_manual_override')->default(false)->after('base_amount');
                }
            });
        }

        if (Schema::hasTable('account_user')) {
            Schema::table('account_user', function (Blueprint $table) {
                if (!Schema::hasColumn('account_user', 'hired_at')) {
                    $table->date('hired_at')->nullable()->after('statut');
                }
                if (!Schema::hasColumn('account_user', 'terminated_at')) {
                    $table->date('terminated_at')->nullable()->after('hired_at');
                }
            });
        }

        if (Schema::hasTable('shipments')) {
            Schema::table('shipments', function (Blueprint $table) {
                if (!Schema::hasColumn('shipments', 'adjustment_amount')) {
                    $table->decimal('adjustment_amount', 10, 2)->default(0)->after('comment');
                }
                if (!Schema::hasColumn('shipments', 'adjustment_reason')) {
                    $table->string('adjustment_reason', 255)->nullable()->after('adjustment_amount');
                }
            });
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                if (!Schema::hasColumn('expenses', 'receipt_path')) {
                    $table->string('receipt_path', 255)->nullable()->after('description');
                }
                if (!Schema::hasColumn('expenses', 'void_reason')) {
                    $table->string('void_reason', 255)->nullable()->after('receipt_path');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('paymentables')) {
            Schema::table('paymentables', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('paymentables', 'is_manual_override')) {
                    $cols[] = 'is_manual_override';
                }
                if (Schema::hasColumn('paymentables', 'base_amount')) {
                    $cols[] = 'base_amount';
                }
                if ($cols) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('account_user')) {
            Schema::table('account_user', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('account_user', 'terminated_at')) {
                    $cols[] = 'terminated_at';
                }
                if (Schema::hasColumn('account_user', 'hired_at')) {
                    $cols[] = 'hired_at';
                }
                if ($cols) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('shipments')) {
            Schema::table('shipments', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('shipments', 'adjustment_reason')) {
                    $cols[] = 'adjustment_reason';
                }
                if (Schema::hasColumn('shipments', 'adjustment_amount')) {
                    $cols[] = 'adjustment_amount';
                }
                if ($cols) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('expenses', 'void_reason')) {
                    $cols[] = 'void_reason';
                }
                if (Schema::hasColumn('expenses', 'receipt_path')) {
                    $cols[] = 'receipt_path';
                }
                if ($cols) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};

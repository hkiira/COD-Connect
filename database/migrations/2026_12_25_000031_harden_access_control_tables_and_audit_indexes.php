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
            $tables = [
                'access_audit_logs',
                'access_permission_overrides',
                'access_user_scopes',
                'user_activation_tokens',
                'roles',
                'permissions',
                'role_has_permissions',
                'model_has_roles',
                'model_has_permissions',
            ];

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

        if (Schema::hasTable('access_audit_logs')
            && !$this->hasIndex('access_audit_logs', 'access_audit_logs_account_created_idx')) {
            Schema::table('access_audit_logs', function (Blueprint $table) {
                $table->index(['account_id', 'created_at'], 'access_audit_logs_account_created_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('access_audit_logs')
            && $this->hasIndex('access_audit_logs', 'access_audit_logs_account_created_idx')) {
            Schema::table('access_audit_logs', function (Blueprint $table) {
                $table->dropIndex('access_audit_logs_account_created_idx');
            });
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        if (DB::getDriverName() === 'mysql') {
            $row = DB::selectOne(
                'SELECT COUNT(1) AS cnt FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
                [$table, $indexName]
            );
            return (int) ($row->cnt ?? 0) > 0;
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
};

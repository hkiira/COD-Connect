<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_preferences')) {
            Schema::create('notification_preferences', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('account_user_id')->unique();
                $table->boolean('order_created_external')->default(true);
                $table->boolean('order_status_confirmed')->default(true);
                $table->boolean('order_status_delivered')->default(true);
                $table->boolean('order_status_cancelled')->default(true);
                $table->boolean('order_status_in_trouble')->default(true);
                $table->boolean('sound_enabled')->default(true);
                $table->boolean('browser_desktop_enabled')->default(false);
                $table->boolean('mobile_push_enabled')->default(true);
                $table->string('locale', 8)->default('fr');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('notification_push_tokens')) {
            Schema::create('notification_push_tokens', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('account_user_id')->index();
                $table->string('token', 255)->unique();
                $table->string('platform', 20)->nullable();
                $table->string('device_name', 120)->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('notifications')) {
            $this->ensureIndex('notifications', 'notifications_created_at_idx', function (Blueprint $table) {
                $table->index('created_at', 'notifications_created_at_idx');
            });
            $this->ensureIndex('notifications', 'notifications_notifiable_read_created_idx', function (Blueprint $table) {
                $table->index(['notifiable_id', 'read_at', 'created_at'], 'notifications_notifiable_read_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_push_tokens');
        Schema::dropIfExists('notification_preferences');

        if (Schema::hasTable('notifications')) {
            $this->dropIndexIfExists('notifications', 'notifications_created_at_idx');
            $this->dropIndexIfExists('notifications', 'notifications_notifiable_read_created_idx');
        }
    }

    private function ensureIndex(string $tableName, string $indexName, callable $callback): void
    {
        if ($this->indexExists($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, $callback);
    }

    private function dropIndexIfExists(string $tableName, string $indexName): void
    {
        if (! $this->indexExists($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($indexName) {
            $table->dropIndex($indexName);
        });
    }

    private function indexExists(string $tableName, string $indexName): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $rows = DB::select("SHOW INDEX FROM `{$tableName}` WHERE Key_name = ?", [$indexName]);

            return count($rows) > 0;
        }

        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$tableName}')");
            foreach ($rows as $row) {
                if (($row->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }
};

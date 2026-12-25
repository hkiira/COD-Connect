<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('afra_status_mappings')) {
            Schema::table('afra_status_mappings', function (Blueprint $table) {
                if (!Schema::hasColumn('afra_status_mappings', 'failure_category')) {
                    $table->string('failure_category', 32)->nullable()->after('is_return');
                }
                if (!Schema::hasColumn('afra_status_mappings', 'attempt_count')) {
                    $table->unsignedTinyInteger('attempt_count')->nullable()->after(
                        Schema::hasColumn('afra_status_mappings', 'failure_category') ? 'failure_category' : 'is_return'
                    );
                }
            });
        }

        if (Schema::hasTable('afra_order_operations')) {
            Schema::table('afra_order_operations', function (Blueprint $table) {
                if (!Schema::hasColumn('afra_order_operations', 'failure_category')) {
                    $table->string('failure_category', 32)->nullable()->after('applied_status');
                }
                if (!Schema::hasColumn('afra_order_operations', 'attempt_count')) {
                    $table->unsignedTinyInteger('attempt_count')->nullable()->after(
                        Schema::hasColumn('afra_order_operations', 'failure_category') ? 'failure_category' : 'applied_status'
                    );
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('afra_status_mappings')) {
            $columns = array_values(array_filter([
                Schema::hasColumn('afra_status_mappings', 'failure_category') ? 'failure_category' : null,
                Schema::hasColumn('afra_status_mappings', 'attempt_count') ? 'attempt_count' : null,
            ]));
            if ($columns) {
                Schema::table('afra_status_mappings', fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }

        if (Schema::hasTable('afra_order_operations')) {
            $columns = array_values(array_filter([
                Schema::hasColumn('afra_order_operations', 'failure_category') ? 'failure_category' : null,
                Schema::hasColumn('afra_order_operations', 'attempt_count') ? 'attempt_count' : null,
            ]));
            if ($columns) {
                Schema::table('afra_order_operations', fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }
    }
};

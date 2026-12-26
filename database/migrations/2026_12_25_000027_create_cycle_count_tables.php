<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cycle_count_sessions')) {
            Schema::create('cycle_count_sessions', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('account_id')->index();
                $table->string('code', 40);
                $table->unsignedBigInteger('warehouse_id');
                $table->unsignedBigInteger('operational_warehouse_id');
                $table->string('scope_type', 24);
                $table->json('scope_filters')->nullable();
                $table->string('status', 24)->default('in_progress');
                $table->string('notes', 500)->nullable();
                $table->unsignedBigInteger('started_by')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->unsignedBigInteger('posted_mouvement_in_id')->nullable();
                $table->unsignedBigInteger('posted_mouvement_out_id')->nullable();
                $table->unsignedInteger('total_items')->default(0);
                $table->unsignedInteger('counted_items')->default(0);
                $table->unsignedInteger('variance_items')->default(0);
                $table->decimal('net_variance_qty', 12, 2)->default(0);
                $table->decimal('variance_value', 14, 2)->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['account_id', 'status'], 'cycle_count_sessions_account_status_idx');
                $table->index(['account_id', 'warehouse_id'], 'cycle_count_sessions_account_warehouse_idx');
                $table->unique(['account_id', 'code'], 'cycle_count_sessions_account_code_unique');
            });
        }

        if (!Schema::hasTable('cycle_count_lines')) {
            Schema::create('cycle_count_lines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('session_id')->index();
                $table->unsignedBigInteger('account_id');
                $table->unsignedBigInteger('product_variation_attribute_id');
                $table->unsignedBigInteger('warehouse_pva_id')->nullable();
                $table->decimal('expected_quantity', 12, 2);
                $table->decimal('counted_quantity', 12, 2)->nullable();
                $table->decimal('variance_quantity', 12, 2)->nullable();
                $table->decimal('unit_cost', 12, 4)->default(0);
                $table->string('cost_source', 20)->default('none');
                $table->decimal('variance_value', 14, 2)->nullable();
                $table->string('reason', 255)->nullable();
                $table->unsignedBigInteger('counted_by')->nullable();
                $table->timestamp('counted_at')->nullable();
                $table->decimal('posted_delta', 12, 2)->nullable();
                $table->decimal('stock_before_post', 12, 2)->nullable();
                $table->decimal('stock_after_post', 12, 2)->nullable();
                $table->timestamps();

                $table->unique(
                    ['session_id', 'product_variation_attribute_id'],
                    'cycle_count_lines_session_pva_unique'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cycle_count_lines');
        Schema::dropIfExists('cycle_count_sessions');
    }
};

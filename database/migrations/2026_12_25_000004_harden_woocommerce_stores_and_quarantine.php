<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('woocommerce_stores')) {
            Schema::table('woocommerce_stores', function (Blueprint $table) {
                if (! Schema::hasColumn('woocommerce_stores', 'block_partial_item_imports')) {
                    $table->boolean('block_partial_item_imports')->default(true)->after('auto_import');
                }
                if (! Schema::hasColumn('woocommerce_stores', 'webhook_secret')) {
                    $table->text('webhook_secret')->nullable()->after('consumer_secret');
                }
                if (! Schema::hasColumn('woocommerce_stores', 'last_sync_cursor')) {
                    $table->timestamp('last_sync_cursor')->nullable()->after('last_checked_at');
                }
            });
        }

        if (! Schema::hasTable('woocommerce_order_quarantines')) {
            Schema::create('woocommerce_order_quarantines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('account_id')->index('wc_order_quarantines_account_idx');
                $table->unsignedBigInteger('wc_order_id');
                $table->string('reason', 40);
                $table->string('raw_city', 190)->nullable();
                $table->string('customer_name')->nullable();
                $table->string('customer_phone')->nullable();
                $table->decimal('total', 12, 2)->nullable();
                $table->string('currency', 10)->nullable();
                $table->json('payload')->nullable();
                $table->unsignedBigInteger('resolved_city_id')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();

                $table->unique(['store_id', 'wc_order_id'], 'wc_order_quarantines_store_wc_unique');
                $table->index(['store_id', 'resolved_at'], 'wc_order_quarantines_store_resolved_idx');
                $table->index(['store_id', 'reason'], 'wc_order_quarantines_store_reason_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('woocommerce_order_quarantines');

        if (Schema::hasTable('woocommerce_stores')) {
            Schema::table('woocommerce_stores', function (Blueprint $table) {
                foreach (['block_partial_item_imports', 'webhook_secret', 'last_sync_cursor'] as $col) {
                    if (Schema::hasColumn('woocommerce_stores', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('order_import_batches')) {
            Schema::create('order_import_batches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
                $table->unsignedBigInteger('created_by_account_user_id')->nullable();
                $table->string('source', 40)->default('tiktok');
                $table->string('original_filename');
                $table->string('source_sheet')->nullable();
                $table->json('headers')->nullable();
                $table->json('mapping')->nullable();
                $table->string('mapping_source', 30)->default('automatic');
                $table->json('defaults')->nullable();
                $table->string('status', 30)->default('draft');
                $table->timestamps();

                $table->foreign('created_by_account_user_id')
                    ->references('id')
                    ->on('account_user')
                    ->nullOnDelete();
                $table->index(['account_id', 'status']);
                $table->index(['account_id', 'created_at']);
            });
        }

        if (!Schema::hasTable('order_import_rows')) {
            Schema::create('order_import_rows', function (Blueprint $table) {
                $table->id();
                $table->foreignId('batch_id')->constrained('order_import_batches')->cascadeOnDelete();
                $table->unsignedInteger('row_number');
                // 191 keeps the composite utf8mb4 index below MySQL's 1000-byte limit.
                $table->string('external_id', 191)->nullable();
                $table->json('raw_data');
                $table->json('normalized_data')->nullable();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->unsignedBigInteger('product_variation_attribute_id')->nullable();
                $table->unsignedBigInteger('city_id')->nullable();
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('price', 12, 2)->nullable();
                $table->string('status', 30)->default('unprepared');
                $table->json('errors')->nullable();
                $table->unsignedBigInteger('order_id')->nullable();
                $table->timestamps();

                $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
                $table->foreign('product_variation_attribute_id')
                    ->references('id')
                    ->on('product_variation_attribute')
                    ->nullOnDelete();
                $table->foreign('city_id')->references('id')->on('cities')->nullOnDelete();
                $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
                $table->unique(['batch_id', 'row_number']);
                $table->index(['batch_id', 'status']);
                $table->index(['batch_id', 'external_id']);
            });
        } else {
            // The first run can leave both tables behind if MySQL rejects the last index.
            // Repair that partial state so the user can safely run `php artisan migrate` again.
            Schema::table('order_import_rows', function (Blueprint $table) {
                $table->string('external_id', 191)->nullable()->change();
            });

            $indexNames = array_map(
                fn (array $index) => $index['name'] ?? null,
                Schema::getIndexes('order_import_rows')
            );
            if (!in_array('order_import_rows_batch_id_external_id_index', $indexNames, true)) {
                Schema::table('order_import_rows', function (Blueprint $table) {
                    $table->index(['batch_id', 'external_id']);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_import_rows');
        Schema::dropIfExists('order_import_batches');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_import_templates')) {
            return;
        }

        Schema::create('order_import_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('account_id')->index();
            $table->string('name', 120);
            $table->string('source', 40)->default('csv');
            $table->json('mapping');
            $table->json('header_mapping')->nullable();
            $table->unsignedBigInteger('default_warehouse_id')->nullable();
            $table->unsignedBigInteger('default_brand_source_id')->nullable();
            $table->decimal('default_carrier_price', 10, 2)->default(0);
            $table->unsignedBigInteger('created_by_account_user_id')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'name']);

            if (Schema::hasTable('accounts')) {
                $table->foreign('account_id')
                    ->references('id')
                    ->on('accounts')
                    ->cascadeOnDelete();
            }

            if (Schema::hasTable('warehouses')) {
                $table->foreign('default_warehouse_id')
                    ->references('id')
                    ->on('warehouses')
                    ->nullOnDelete();
            }

            if (Schema::hasTable('brand_source')) {
                $table->foreign('default_brand_source_id')
                    ->references('id')
                    ->on('brand_source')
                    ->nullOnDelete();
            }

            if (Schema::hasTable('account_user')) {
                $table->foreign('created_by_account_user_id')
                    ->references('id')
                    ->on('account_user')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_import_templates');
    }
};

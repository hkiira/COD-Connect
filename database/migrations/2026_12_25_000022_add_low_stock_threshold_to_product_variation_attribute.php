<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasTable('product_variation_attribute')
            && !Schema::hasColumn('product_variation_attribute', 'low_stock_threshold')
        ) {
            Schema::table('product_variation_attribute', function (Blueprint $table) {
                $table->unsignedInteger('low_stock_threshold')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('product_variation_attribute')
            && Schema::hasColumn('product_variation_attribute', 'low_stock_threshold')
        ) {
            Schema::table('product_variation_attribute', function (Blueprint $table) {
                $table->dropColumn('low_stock_threshold');
            });
        }
    }
};

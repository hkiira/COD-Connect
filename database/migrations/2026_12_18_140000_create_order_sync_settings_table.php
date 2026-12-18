<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_sync_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('carrier_id')->nullable();
            $table->timestamps();

            $table->index('carrier_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_sync_settings');
    }
};

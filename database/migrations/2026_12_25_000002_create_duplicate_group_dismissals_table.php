<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('duplicate_group_dismissals')) {
            Schema::create('duplicate_group_dismissals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
                $table->string('group_key', 191);
                $table->string('order_signature', 64);
                $table->json('order_ids');
                $table->string('reason', 255)->nullable();
                $table->unsignedBigInteger('dismissed_by')->nullable();
                $table->foreign('dismissed_by')->references('id')->on('account_user')->nullOnDelete();
                $table->timestamp('dismissed_at')->useCurrent();
                $table->timestamps();

                $table->index('account_id', 'dup_group_dismissals_account_id_idx');
                $table->unique(['account_id', 'order_signature'], 'dup_group_dismissals_account_sig_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('duplicate_group_dismissals');
    }
};

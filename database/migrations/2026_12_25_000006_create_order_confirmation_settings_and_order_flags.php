<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('order_confirmation_settings')) {
            Schema::create('order_confirmation_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('account_id')->unique();
                $table->unsignedTinyInteger('max_no_answer_attempts')->default(4);
                $table->unsignedTinyInteger('retry_cooldown_hours')->default(2);
                $table->unsignedTinyInteger('abandoned_recent_days')->default(7);
                $table->unsignedSmallInteger('claim_minutes')->default(10);
                $table->string('priority_mode', 30)->default('callbacks_first');
                $table->string('exhausted_action', 30)->default('auto_archive');
                $table->unsignedTinyInteger('risk_return_rate_threshold')->default(50);
                $table->boolean('auto_requeue_restocked')->default(true);
                $table->timestamps();

                if (Schema::hasTable('accounts')) {
                    $table->foreign('account_id')
                        ->references('id')
                        ->on('accounts')
                        ->cascadeOnDelete();
                }
            });
        }

        if (Schema::hasTable('orders')) {
            $hasClaimedUntil = Schema::hasColumn('orders', 'claimed_until');
            $hasRestockedAt = Schema::hasColumn('orders', 'restocked_at');
            $hasExhaustedAt = Schema::hasColumn('orders', 'exhausted_at');

            if (!$hasRestockedAt || !$hasExhaustedAt) {
                Schema::table('orders', function (Blueprint $table) use ($hasClaimedUntil, $hasRestockedAt, $hasExhaustedAt) {
                    if (!$hasRestockedAt) {
                        $column = $table->timestamp('restocked_at')->nullable();
                        if ($hasClaimedUntil) {
                            $column->after('claimed_until');
                        }
                    }

                    if (!$hasExhaustedAt) {
                        $column = $table->timestamp('exhausted_at')->nullable();
                        if (!$hasRestockedAt) {
                            $column->after('restocked_at');
                        } elseif ($hasClaimedUntil) {
                            $column->after('claimed_until');
                        }
                    }
                });
            }

            if (Schema::hasColumn('orders', 'account_id')
                && Schema::hasColumn('orders', 'order_status_id')
                && Schema::hasColumn('orders', 'restocked_at')) {
                $hasIndex = false;
                try {
                    $indexNames = array_map(
                        fn (array $index) => $index['name'] ?? null,
                        Schema::getIndexes('orders')
                    );
                    $hasIndex = in_array('orders_account_status_restocked_idx', $indexNames, true);
                } catch (\Throwable) {
                    $hasIndex = false;
                }

                if (!$hasIndex) {
                    Schema::table('orders', function (Blueprint $table) {
                        $table->index(['account_id', 'order_status_id', 'restocked_at'], 'orders_account_status_restocked_idx');
                    });
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders')) {
            try {
                $indexNames = array_map(
                    fn (array $index) => $index['name'] ?? null,
                    Schema::getIndexes('orders')
                );
                if (in_array('orders_account_status_restocked_idx', $indexNames, true)) {
                    Schema::table('orders', function (Blueprint $table) {
                        $table->dropIndex('orders_account_status_restocked_idx');
                    });
                }
            } catch (\Throwable) {
                // Ignore if index does not exist on the active driver.
            }

            Schema::table('orders', function (Blueprint $table) {
                $drops = [];
                if (Schema::hasColumn('orders', 'restocked_at')) {
                    $drops[] = 'restocked_at';
                }
                if (Schema::hasColumn('orders', 'exhausted_at')) {
                    $drops[] = 'exhausted_at';
                }
                if ($drops !== []) {
                    $table->dropColumn($drops);
                }
            });
        }

        Schema::dropIfExists('order_confirmation_settings');
    }
};

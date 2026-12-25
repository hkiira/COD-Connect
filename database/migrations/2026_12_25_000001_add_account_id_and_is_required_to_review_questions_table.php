<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_questions', function (Blueprint $table) {
            if (!Schema::hasColumn('review_questions', 'account_id')) {
                $table->unsignedBigInteger('account_id')->nullable()->after('id')->index();
            }

            if (!Schema::hasColumn('review_questions', 'is_required')) {
                $table->boolean('is_required')->default(true)->after('is_active');
            }
        });

        // Conservative backfill: preserve legacy shared templates (account_id = NULL)
        // unless ownership can be unambiguously resolved.
        $questions = DB::table('review_questions')->whereNull('account_id')->pluck('id');
        $soleAccountId = DB::table('accounts')->count() === 1
            ? DB::table('accounts')->value('id')
            : null;

        foreach ($questions as $questionId) {
            $answerCount = DB::table('review_answers')
                ->where('review_question_id', $questionId)
                ->count();

            if ($answerCount > 0) {
                $distinctAccountIds = DB::table('review_answers')
                    ->join('reviews', 'reviews.id', '=', 'review_answers.review_id')
                    ->join('orders', 'orders.id', '=', 'reviews.order_id')
                    ->where('review_answers.review_question_id', $questionId)
                    ->whereNotNull('orders.account_id')
                    ->distinct()
                    ->pluck('orders.account_id');

                if ($distinctAccountIds->count() === 1) {
                    DB::table('review_questions')
                        ->where('id', $questionId)
                        ->update(['account_id' => $distinctAccountIds->first()]);
                }
            } elseif ($soleAccountId !== null) {
                DB::table('review_questions')
                    ->where('id', $questionId)
                    ->update(['account_id' => $soleAccountId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('review_questions', function (Blueprint $table) {
            if (Schema::hasColumn('review_questions', 'account_id')) {
                $table->dropIndex(['account_id']);
                $table->dropColumn('account_id');
            }

            if (Schema::hasColumn('review_questions', 'is_required')) {
                $table->dropColumn('is_required');
            }
        });
    }
};

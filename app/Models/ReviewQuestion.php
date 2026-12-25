<?php

namespace App\Models;

use App\Support\AccountContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReviewQuestion extends Model
{
    use HasFactory;

    protected $fillable = ['account_id', 'text', 'type', 'is_active', 'is_required'];

    protected $casts = [
        'is_active' => 'boolean',
        'is_required' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (ReviewQuestion $question) {
            if ($question->account_id === null && AccountContext::id() !== null) {
                $question->account_id = AccountContext::id();
            }
        });
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where(function (Builder $q) use ($accountId) {
            $q->where('review_questions.account_id', $accountId)
                ->orWhereNull('review_questions.account_id');
        });
    }

    public function options()
    {
        return $this->hasMany(ReviewQuestionOption::class);
    }
}

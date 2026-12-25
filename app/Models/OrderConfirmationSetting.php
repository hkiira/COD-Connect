<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderConfirmationSetting extends Model
{
    public const PRIORITY_MODES = [
        'callbacks_first',
        'newest_first',
        'oldest_first',
        'highest_value_first',
    ];

    public const EXHAUSTED_ACTIONS = [
        'auto_archive',
        'whatsapp_nudge',
    ];

    public const DEFAULTS = [
        'max_no_answer_attempts' => 4,
        'retry_cooldown_hours' => 2,
        'abandoned_recent_days' => 7,
        'claim_minutes' => 10,
        'priority_mode' => 'callbacks_first',
        'exhausted_action' => 'auto_archive',
        'risk_return_rate_threshold' => 50,
        'auto_requeue_restocked' => true,
    ];

    protected $table = 'order_confirmation_settings';

    protected $fillable = [
        'account_id',
        'max_no_answer_attempts',
        'retry_cooldown_hours',
        'abandoned_recent_days',
        'claim_minutes',
        'priority_mode',
        'exhausted_action',
        'risk_return_rate_threshold',
        'auto_requeue_restocked',
    ];

    protected $casts = [
        'account_id' => 'integer',
        'max_no_answer_attempts' => 'integer',
        'retry_cooldown_hours' => 'integer',
        'abandoned_recent_days' => 'integer',
        'claim_minutes' => 'integer',
        'risk_return_rate_threshold' => 'integer',
        'auto_requeue_restocked' => 'boolean',
    ];
}

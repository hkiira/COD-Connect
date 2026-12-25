<?php

namespace App\Services;

use App\Models\OrderConfirmationSetting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class OrderConfirmationSettingsService
{
    /**
     * Return the effective confirmation workflow settings for an account,
     * falling back to defaults when no persisted row exists.
     *
     * @return array{
     *   max_no_answer_attempts: int,
     *   retry_cooldown_hours: int,
     *   abandoned_recent_days: int,
     *   claim_minutes: int,
     *   priority_mode: string,
     *   exhausted_action: string,
     *   risk_return_rate_threshold: int,
     *   auto_requeue_restocked: bool
     * }
     */
    public function forAccount(int $accountId): array
    {
        if ($accountId <= 0 || !$this->hasTable()) {
            return OrderConfirmationSetting::DEFAULTS;
        }

        $setting = OrderConfirmationSetting::query()
            ->where('account_id', $accountId)
            ->first();

        if (!$setting) {
            return OrderConfirmationSetting::DEFAULTS;
        }

        return $this->normalize($setting);
    }

    /**
     * Validate and persist confirmation settings for an account.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function save(int $accountId, array $data): array
    {
        $defaults = $this->forAccount($accountId);

        $validated = Validator::make($data, [
            'max_no_answer_attempts' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'retry_cooldown_hours' => ['sometimes', 'required', 'integer', 'min:0', 'max:72'],
            'abandoned_recent_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:60'],
            'claim_minutes' => ['sometimes', 'required', 'integer', 'min:1', 'max:120'],
            'priority_mode' => ['sometimes', 'required', 'string', Rule::in(OrderConfirmationSetting::PRIORITY_MODES)],
            'exhausted_action' => ['sometimes', 'required', 'string', Rule::in(OrderConfirmationSetting::EXHAUSTED_ACTIONS)],
            'risk_return_rate_threshold' => ['sometimes', 'required', 'integer', 'min:10', 'max:100'],
            'auto_requeue_restocked' => ['sometimes', 'required', 'boolean'],
        ])->validate();

        $merged = array_merge($defaults, $validated);
        $merged['max_no_answer_attempts'] = (int) $merged['max_no_answer_attempts'];
        $merged['retry_cooldown_hours'] = (int) $merged['retry_cooldown_hours'];
        $merged['abandoned_recent_days'] = (int) $merged['abandoned_recent_days'];
        $merged['claim_minutes'] = (int) $merged['claim_minutes'];
        $merged['risk_return_rate_threshold'] = (int) $merged['risk_return_rate_threshold'];
        $merged['auto_requeue_restocked'] = (bool) $merged['auto_requeue_restocked'];

        $setting = OrderConfirmationSetting::query()->updateOrCreate(
            ['account_id' => $accountId],
            $merged
        );

        return $this->normalize($setting);
    }

    /** @return array<string, mixed> */
    private function normalize(OrderConfirmationSetting $setting): array
    {
        return [
            'max_no_answer_attempts' => (int) $setting->max_no_answer_attempts,
            'retry_cooldown_hours' => (int) $setting->retry_cooldown_hours,
            'abandoned_recent_days' => (int) $setting->abandoned_recent_days,
            'claim_minutes' => (int) $setting->claim_minutes,
            'priority_mode' => in_array($setting->priority_mode, OrderConfirmationSetting::PRIORITY_MODES, true)
                ? (string) $setting->priority_mode
                : OrderConfirmationSetting::DEFAULTS['priority_mode'],
            'exhausted_action' => in_array($setting->exhausted_action, OrderConfirmationSetting::EXHAUSTED_ACTIONS, true)
                ? (string) $setting->exhausted_action
                : OrderConfirmationSetting::DEFAULTS['exhausted_action'],
            'risk_return_rate_threshold' => (int) $setting->risk_return_rate_threshold,
            'auto_requeue_restocked' => (bool) $setting->auto_requeue_restocked,
        ];
    }

    private function hasTable(): bool
    {
        try {
            return Schema::hasTable('order_confirmation_settings');
        } catch (\Throwable) {
            return false;
        }
    }
}

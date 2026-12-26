<?php

namespace App\Services;

use App\Models\InventorySetting;
use Illuminate\Support\Facades\Schema;

class InventorySettingsService
{
    /**
     * Resolve effective inventory settings for an account, falling back to config defaults
     * when the table or specific columns are not set.
     *
     * @return array{
     *   block_negative_stock: bool,
     *   allow_negative_stock_override: bool,
     *   default_low_stock_threshold: int
     * }
     */
    public function forAccount(int $accountId): array
    {
        $row = null;
        if ($accountId > 0 && Schema::hasTable('inventory_settings')) {
            $row = InventorySetting::where('account_id', $accountId)->first();
        }

        $blockNegative = ($row && $row->block_negative_stock !== null)
            ? (bool) $row->block_negative_stock
            : (bool) config('inventory.block_negative_stock', false);

        $allowOverride = $row
            ? (bool) $row->allow_negative_stock_override
            : true;

        $defaultThreshold = ($row && (int) $row->default_low_stock_threshold > 0)
            ? (int) $row->default_low_stock_threshold
            : (int) config('inventory.default_low_stock_threshold', 10);

        return [
            'block_negative_stock' => $blockNegative,
            'allow_negative_stock_override' => $allowOverride,
            'default_low_stock_threshold' => $defaultThreshold,
        ];
    }

    /**
     * Persist inventory settings for an account and return the effective values.
     *
     * @return array{
     *   block_negative_stock: bool,
     *   allow_negative_stock_override: bool,
     *   default_low_stock_threshold: int
     * }
     */
    public function update(int $accountId, array $input): array
    {
        $setting = InventorySetting::firstOrNew(['account_id' => $accountId]);

        if (array_key_exists('block_negative_stock', $input)) {
            $setting->block_negative_stock = $input['block_negative_stock'] === null
                ? null
                : (bool) $input['block_negative_stock'];
        }

        if (array_key_exists('allow_negative_stock_override', $input)) {
            $setting->allow_negative_stock_override = (bool) $input['allow_negative_stock_override'];
        } elseif (!$setting->exists) {
            $setting->allow_negative_stock_override = true;
        }

        if (array_key_exists('default_low_stock_threshold', $input)) {
            $val = $input['default_low_stock_threshold'];
            $setting->default_low_stock_threshold = ($val === null || $val === '' || (int) $val <= 0)
                ? null
                : (int) $val;
        }

        $setting->account_id = $accountId;
        $setting->save();

        return $this->forAccount($accountId);
    }
}

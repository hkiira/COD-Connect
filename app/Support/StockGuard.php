<?php

namespace App\Support;

use App\Exceptions\InsufficientStockException;
use App\Models\AccountUser;
use App\Models\Warehouse;
use App\Services\AccessPermissionService;
use App\Services\InventorySettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guard against outgoing stock movements that exceed what the source
 * warehouse holds, with per-account settings and audited RBAC overrides.
 */
class StockGuard
{
    /**
     * Resolve whether negative stock blocking is active for the account.
     */
    public static function shouldBlock(?int $accountId = null): bool
    {
        if ($accountId === null && function_exists('getAccountUser')) {
            $actor = getAccountUser();
            $accountId = $actor ? (int) $actor->account_id : null;
        }

        if ($accountId !== null && $accountId > 0) {
            return app(InventorySettingsService::class)->forAccount($accountId)['block_negative_stock'];
        }

        return (bool) config('inventory.block_negative_stock', false);
    }

    /**
     * Determine whether the actor may force a negative stock override for the account.
     */
    public static function canOverride(?int $accountId = null, $accountUser = null): bool
    {
        $actor = $accountUser;
        if ($actor === null && function_exists('getAccountUser')) {
            $actor = getAccountUser();
        }

        if (!$actor instanceof AccountUser) {
            return false;
        }

        $resolvedAccountId = $accountId !== null && $accountId > 0
            ? $accountId
            : (int) $actor->account_id;

        if ($resolvedAccountId <= 0) {
            return false;
        }

        $allowOverride = app(InventorySettingsService::class)->forAccount($resolvedAccountId)['allow_negative_stock_override'];
        if (!$allowOverride) {
            return false;
        }

        return app(AccessPermissionService::class)->can($actor, 'inventory.manage');
    }

    /**
     * Backward-compatible helper returning an error message when the movement
     * would make stock negative, else null.
     */
    public static function insufficient(
        ?int $warehouseId,
        int $pvaId,
        float $quantity,
        ?int $accountId = null,
        bool $forUpdate = false
    ): ?string {
        if (!$warehouseId || $quantity <= 0) {
            return null;
        }

        if ($accountId === null) {
            $accountId = (int) (Warehouse::where('id', $warehouseId)->value('account_id') ?? 0) ?: null;
        }

        if (!self::shouldBlock($accountId)) {
            return null;
        }

        $query = DB::table('warehouse_pva')
            ->where('warehouse_id', $warehouseId)
            ->where('product_variation_attribute_id', $pvaId);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $available = (float) $query->sum('quantity');

        return $quantity > $available
            ? "Insufficient stock: {$available} available, {$quantity} requested."
            : null;
    }

    /**
     * Validate a batch of outgoing demands against a warehouse with deterministic
     * row locking (pva_id ASC).
     *
     * Returns the shortage array when an authorized override with a non-empty
     * reason is used (so the caller can write audit rows), or [] when stock is
     * sufficient or blocking is disabled.
     *
     * @param array<int, float|int> $demandsByPvaId
     * @param array{
     *   account_id?: int|null,
     *   account_user?: AccountUser|null,
     *   force_negative_stock?: bool,
     *   override_reason?: string|null
     * } $options
     * @return array<int, array{warehouse_id: int, pva_id: int, available: float, requested: float, deficit: float}>
     *
     * @throws InsufficientStockException
     * @throws ValidationException
     */
    public static function checkOrFail(int $warehouseId, array $demandsByPvaId, array $options = []): array
    {
        $normalized = [];
        foreach ($demandsByPvaId as $pvaId => $qty) {
            $id = (int) $pvaId;
            $amount = (float) $qty;
            if ($id > 0 && $amount > 0) {
                $normalized[$id] = ($normalized[$id] ?? 0.0) + $amount;
            }
        }

        if ($warehouseId <= 0 || $normalized === []) {
            return [];
        }

        ksort($normalized);

        $accountId = isset($options['account_id']) && (int) $options['account_id'] > 0
            ? (int) $options['account_id']
            : ((int) (Warehouse::where('id', $warehouseId)->value('account_id') ?? 0) ?: null);

        $accountUser = $options['account_user'] ?? (function_exists('getAccountUser') ? getAccountUser() : null);

        if ($accountId === null && $accountUser instanceof AccountUser) {
            $accountId = (int) $accountUser->account_id;
        }

        if (!self::shouldBlock($accountId)) {
            return [];
        }

        // Lock rows in deterministic pva_id ASC order
        $lockedRows = DB::table('warehouse_pva')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_variation_attribute_id', array_keys($normalized))
            ->orderBy('product_variation_attribute_id', 'asc')
            ->select('product_variation_attribute_id', 'quantity')
            ->lockForUpdate()
            ->get();

        $availableByPva = [];
        foreach ($lockedRows as $row) {
            $pid = (int) $row->product_variation_attribute_id;
            $availableByPva[$pid] = ($availableByPva[$pid] ?? 0.0) + (float) $row->quantity;
        }

        $shortages = [];
        foreach ($normalized as $pvaId => $requested) {
            $available = (float) ($availableByPva[$pvaId] ?? 0.0);
            if ($requested > $available) {
                $shortages[] = [
                    'warehouse_id' => $warehouseId,
                    'pva_id' => $pvaId,
                    'available' => $available,
                    'requested' => $requested,
                    'deficit' => round($requested - $available, 4),
                ];
            }
        }

        if ($shortages === []) {
            return [];
        }

        $canOverride = self::canOverride($accountId, $accountUser);

        if (!empty($options['force_negative_stock'])) {
            if (!$canOverride) {
                throw new InsufficientStockException(
                    $shortages,
                    false,
                    'Insufficient stock and negative stock override is not permitted.'
                );
            }

            $reason = trim((string) ($options['override_reason'] ?? ''));
            if ($reason === '') {
                throw ValidationException::withMessages([
                    'override_reason' => 'Override reason is required when forcing negative stock.',
                ]);
            }

            return $shortages;
        }

        throw new InsufficientStockException($shortages, $canOverride);
    }
}

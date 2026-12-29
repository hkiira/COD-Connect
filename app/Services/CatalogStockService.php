<?php

namespace App\Services;

use App\Http\Controllers\DefaultCodeController;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\MouvementType;
use App\Support\DeliveryMetrics;
use App\Support\StockGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Stock monitoring for the account: low-stock alerts with days of cover,
 * reconciliation of negative stock against the movement ledger, and audited
 * manual adjustments.
 */
class CatalogStockService
{
    /** Order statuses that represent real demand (not abandoned / out of stock / cancelled / returned). */
    private const DEMAND_STATUSES = [1, 4, 5, 6, 7, 9, 10];

    /** Human label of a variation: "size: 42 · color: black". */
    private const VARIATION_LABEL_SQL = "(SELECT GROUP_CONCAT(CONCAT(ta.title, ': ', a.title) ORDER BY ta.title SEPARATOR ' · ')
        FROM variation_attributes va
        JOIN attributes a ON a.id = va.attribute_id
        JOIN type_attributes ta ON ta.id = a.types_attribute_id
        WHERE va.variation_attribute_id = pva.variation_attribute_id)";

    // region alerts

    /**
     * Variations at or below their threshold, most urgent first.
     * Integrates with Supplier Procurement FIFO logic by tracking open SupplierOrders
     * (statut 1 = En attente, 2 = Partiellement reçue) and subtracting pending order
     * quantities from suggested reorder amounts.
     *
     * @return array{summary: array<string,int|float>, items: array<int,array<string,mixed>>}
     */
    public function alerts(int $accountId, int $limit = 200, ?int $windowDays = null, ?int $targetCoverDays = null, ?int $warehouseId = null): array
    {
        $defaultThreshold = app(InventorySettingsService::class)->forAccount($accountId)['default_low_stock_threshold'];
        $window = max(1, $windowDays ?? (int) config('inventory.velocity_window_days', 30));
        $coverDays = max(1, $targetCoverDays ?? $window);
        $statuses = implode(',', self::DEMAND_STATUSES);
        $label = self::VARIATION_LABEL_SQL;

        $rows = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereNull('pva.deleted_at')->whereNull('p.deleted_at')
            ->where('p.statut', 1)->where('pva.statut', 1)
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
            ->groupBy('pva.id', 'p.id', 'p.title', 'p.low_stock_threshold', 'pva.low_stock_threshold', 'pva.variation_attribute_id', 'pva.code')
            ->selectRaw("pva.id as pva_id, pva.code as pva_code, p.id as product_id, p.title as product_title,
                COALESCE(NULLIF(pva.low_stock_threshold, 0), NULLIF(p.low_stock_threshold, 0), ?) as threshold,
                $label as variation,
                COALESCE(
                    (SELECT s.id FROM suppliers s JOIN supplier_pva sp ON sp.supplier_id = s.id WHERE sp.product_variation_attribute_id = pva.id AND sp.statut = 1 AND s.account_id = ? ORDER BY sp.id DESC LIMIT 1),
                    (SELECT so.supplier_id FROM supplier_order_pva sop JOIN supplier_orders so ON so.id = sop.supplier_order_id JOIN suppliers s ON s.id = so.supplier_id WHERE sop.product_variation_attribute_id = pva.id AND sop.deleted_at IS NULL AND so.deleted_at IS NULL AND s.account_id = ? ORDER BY sop.id DESC LIMIT 1),
                    (SELECT sr.supplier_id FROM supplier_order_pva sop JOIN supplier_receipts sr ON sr.id = sop.supplier_receipt_id JOIN suppliers s ON s.id = sr.supplier_id WHERE sop.product_variation_attribute_id = pva.id AND sop.deleted_at IS NULL AND sr.deleted_at IS NULL AND s.account_id = ? ORDER BY sop.id DESC LIMIT 1)
                ) as supplier_id,
                COALESCE(
                    (SELECT s.title FROM suppliers s JOIN supplier_pva sp ON sp.supplier_id = s.id WHERE sp.product_variation_attribute_id = pva.id AND sp.statut = 1 AND s.account_id = ? ORDER BY sp.id DESC LIMIT 1),
                    (SELECT s.title FROM supplier_order_pva sop JOIN supplier_orders so ON so.id = sop.supplier_order_id JOIN suppliers s ON s.id = so.supplier_id WHERE sop.product_variation_attribute_id = pva.id AND sop.deleted_at IS NULL AND so.deleted_at IS NULL AND s.account_id = ? ORDER BY sop.id DESC LIMIT 1),
                    (SELECT s.title FROM supplier_order_pva sop JOIN supplier_receipts sr ON sr.id = sop.supplier_receipt_id JOIN suppliers s ON s.id = sr.supplier_id WHERE sop.product_variation_attribute_id = pva.id AND sop.deleted_at IS NULL AND sr.deleted_at IS NULL AND s.account_id = ? ORDER BY sop.id DESC LIMIT 1)
                ) as supplier_name,
                COALESCE(
                    (SELECT sp.price FROM supplier_pva sp JOIN suppliers s ON s.id = sp.supplier_id WHERE sp.product_variation_attribute_id = pva.id AND sp.statut = 1 AND s.account_id = ? ORDER BY sp.id DESC LIMIT 1),
                    (SELECT sop.price FROM supplier_order_pva sop JOIN supplier_orders so ON so.id = sop.supplier_order_id JOIN suppliers s ON s.id = so.supplier_id WHERE sop.product_variation_attribute_id = pva.id AND sop.deleted_at IS NULL AND so.deleted_at IS NULL AND s.account_id = ? AND sop.price > 0 ORDER BY sop.id DESC LIMIT 1)
                ) as supplier_price,
                (SELECT COALESCE(SUM(op.quantity), 0) FROM order_pva op JOIN orders o ON o.id = op.order_id
                    WHERE op.product_variation_attribute_id = pva.id AND op.deleted_at IS NULL AND o.deleted_at IS NULL
                    AND o.account_id = ? AND o.order_status_id IN ($statuses)
                    AND o.created_at >= DATE_SUB(NOW(), INTERVAL $window DAY)) as sold,
                (SELECT COALESCE(SUM(op.quantity), 0) FROM order_pva op JOIN orders o ON o.id = op.order_id
                    WHERE op.product_variation_attribute_id = pva.id AND op.deleted_at IS NULL AND o.deleted_at IS NULL
                    AND o.account_id = ? AND o.order_status_id IN (7, 10)
                    AND o.created_at >= DATE_SUB(NOW(), INTERVAL $window DAY)) as delivered_units,
                (SELECT COALESCE(SUM(op.quantity), 0) FROM order_pva op JOIN orders o ON o.id = op.order_id
                    WHERE op.product_variation_attribute_id = pva.id AND op.deleted_at IS NULL AND o.deleted_at IS NULL
                    AND o.account_id = ? AND o.order_status_id = 11
                    AND o.created_at >= DATE_SUB(NOW(), INTERVAL $window DAY)) as returned_units,
                (SELECT COALESCE(SUM(op.quantity), 0) FROM order_pva op JOIN orders o ON o.id = op.order_id
                    WHERE op.product_variation_attribute_id = pva.id AND op.deleted_at IS NULL AND o.deleted_at IS NULL
                    AND o.account_id = ? AND o.order_status_id IN (5, 6, 9)) as in_delivery,
                (SELECT GROUP_CONCAT(DISTINCT so.code ORDER BY so.id ASC SEPARATOR ', ')
                    FROM supplier_order_pva sop
                    JOIN supplier_orders so ON so.id = sop.supplier_order_id
                    JOIN suppliers s ON s.id = so.supplier_id
                    WHERE sop.product_variation_attribute_id = pva.id
                    AND sop.supplier_receipt_id IS NULL
                    AND sop.deleted_at IS NULL
                    AND so.deleted_at IS NULL
                    AND s.account_id = ?
                    AND so.statut IN (1, 2)
                    AND (sop.quantity - COALESCE(sop.received_quantity, 0) - COALESCE(sop.cancelled_quantity, 0)) > 0) as open_order_codes", [
                $defaultThreshold,
                $accountId, $accountId, $accountId,
                $accountId, $accountId, $accountId,
                $accountId, $accountId,
                $accountId,
                $accountId,
                $accountId,
                $accountId,
                $accountId,
            ])
            ->get();

        $pvaIds = $rows->pluck('pva_id')->map(fn ($id) => (int) $id)->all();
        $availability = app(StockAvailabilityService::class)->forPvas($pvaIds, $accountId, $warehouseId);

        $items = $rows->map(function ($r) use ($window, $coverDays, $availability) {
            $pvaId = (int) $r->pva_id;
            $avail = $availability[$pvaId] ?? [
                'on_hand' => 0.0,
                'reserved' => 0.0,
                'incoming' => 0.0,
                'atp' => 0.0,
                'warehouses' => [],
            ];

            $onHand = (float) $avail['on_hand'];
            $reserved = (float) $avail['reserved'];
            $incoming = (float) $avail['incoming'];
            $atp = (float) $avail['atp'];
            $threshold = (int) $r->threshold;

            if ($atp > $threshold && $onHand > $threshold) {
                return null;
            }

            $sold = (float) $r->sold;
            $deliveredUnits = (float) ($r->delivered_units ?? 0);
            $returnedUnits = (float) ($r->returned_units ?? 0);
            $netVelocity = round($sold / $window, 2);
            $grossVelocity = round(($sold + $returnedUnits) / $window, 2);
            $returnRate = DeliveryMetrics::returnRate($deliveredUnits, $returnedUnits);
            $velocity = $netVelocity;

            $rawSuggested = $velocity > 0
                ? (int) max(0, ceil($velocity * $coverDays - $atp))
                : (int) max(0, $threshold - $atp);

            $suggestedAfterPending = (int) max(0, $rawSuggested - $incoming);

            $openCodes = $r->open_order_codes
                ? array_values(array_filter(explode(', ', (string) $r->open_order_codes)))
                : [];

            return [
                'pva_id'                 => $r->pva_id,
                'pva_code'               => $r->pva_code,
                'product_id'             => $r->product_id,
                'product_title'          => $r->product_title,
                'variation'              => $r->variation,
                'stock'                  => $onHand,
                'on_hand'                => $onHand,
                'reserved'               => $reserved,
                'incoming'               => $incoming,
                'atp'                    => $atp,
                'warehouses'             => $avail['warehouses'],
                'in_delivery'            => (float) $r->in_delivery,
                'pending_supplier_order' => $incoming,
                'open_order_codes'       => $openCodes,
                'threshold'              => $threshold,
                'daily_velocity'         => $netVelocity,
                'net_velocity'           => $netVelocity,
                'gross_velocity'         => $grossVelocity,
                'return_rate'            => $returnRate,
                'days_of_cover'          => $velocity > 0 && $atp > 0 ? round($atp / $velocity, 1) : null,
                'raw_suggested_reorder'  => $rawSuggested,
                'suggested_reorder'      => $suggestedAfterPending,
                'supplier_id'            => $r->supplier_id ? (int) $r->supplier_id : null,
                'supplier_name'          => $r->supplier_name,
                'supplier_price'         => $r->supplier_price !== null ? (float) $r->supplier_price : null,
                'level'                  => ($onHand < 0 || $atp < 0) ? 'negative' : ($atp == 0 ? 'out' : 'low'),
            ];
        })->filter()->values();

        $order = ['negative' => 0, 'out' => 1, 'low' => 2];
        $sorted = $items->sort(fn ($a, $b) => [$order[$a['level']], -$a['daily_velocity']] <=> [$order[$b['level']], -$b['daily_velocity']])->values();

        $atpDeficitUnits = (float) $items->sum(fn ($item) => $item['atp'] < 0 ? abs((float) $item['atp']) : 0.0);

        return [
            'summary' => [
                'negative'            => $items->where('level', 'negative')->count(),
                'out'                 => $items->where('level', 'out')->count(),
                'low'                 => $items->where('level', 'low')->count(),
                'reserved_units'      => (float) $items->sum('reserved'),
                'atp_deficit_units'   => $atpDeficitUnits,
                'pending_order_units' => (float) $items->sum('pending_supplier_order'),
            ],
            'items' => $sorted->take($limit)->all(),
            'window_days' => $window,
            'cover_days' => $coverDays,
        ];
    }

    // endregion

    // region reconciliation

    /**
     * Negative stock rows with the movement ledger that produced them.
     * "entries" and "exits" come from the applied (statut = 1) movement lines; whatever the
     * ledger cannot explain is what has to be received or adjusted.
     */
    public function reconciliation(int $accountId, int $limit = 100): array
    {
        $label = self::VARIATION_LABEL_SQL;

        $rows = DB::table('warehouse_pva as w')
            ->join('warehouses as wh', 'wh.id', '=', 'w.warehouse_id')
            ->join('product_variation_attribute as pva', 'pva.id', '=', 'w.product_variation_attribute_id')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->where('wh.account_id', $accountId)->whereNull('wh.deleted_at')
            ->where('w.quantity', '<', 0)
            ->orderBy('w.quantity')->limit($limit)
            ->selectRaw("w.id as warehouse_pva_id, w.warehouse_id, wh.title as warehouse, pva.id as pva_id, p.id as product_id,
                p.title as product_title, w.quantity as stock, $label as variation,
                (SELECT COALESCE(SUM(mp.quantity), 0) FROM mouvement_pva mp
                    JOIN mouvements m ON m.id = mp.mouvement_id
                    WHERE mp.product_variation_attribute_id = pva.id AND m.to_warehouse = w.warehouse_id
                    AND mp.statut = 1 AND m.statut = 1
                    AND mp.deleted_at IS NULL AND m.deleted_at IS NULL) as entries,
                (SELECT COALESCE(SUM(mp.quantity), 0) FROM mouvement_pva mp
                    JOIN mouvements m ON m.id = mp.mouvement_id
                    WHERE mp.product_variation_attribute_id = pva.id AND m.from_warehouse = w.warehouse_id
                    AND mp.statut = 1 AND m.statut = 1
                    AND mp.deleted_at IS NULL AND m.deleted_at IS NULL) as exits,
                (SELECT COALESCE(SUM(op.quantity), 0) FROM order_pva op JOIN orders o ON o.id = op.order_id
                    WHERE op.product_variation_attribute_id = pva.id AND o.account_id = ? AND o.order_status_id = 11
                    AND op.deleted_at IS NULL AND o.deleted_at IS NULL) as returned_units", [$accountId])
            ->get();

        $items = $rows->map(fn ($r) => [
            'warehouse_pva_id' => $r->warehouse_pva_id,
            'warehouse_id'     => $r->warehouse_id,
            'warehouse'        => $r->warehouse,
            'pva_id'           => $r->pva_id,
            'product_id'       => $r->product_id,
            'product_title'    => $r->product_title,
            'variation'        => $r->variation,
            'stock'            => (float) $r->stock,
            'entries'          => (float) $r->entries,
            'exits'            => (float) $r->exits,
            'returned_units'   => (float) $r->returned_units,
            // exits exceed what was ever received here: the missing quantity
            'missing'          => (float) max(0, -$r->stock),
        ]);

        return [
            'summary' => [
                'rows'          => $items->count(),
                'missing_units' => $items->sum('missing'),
                'returned_units' => $items->sum('returned_units'),
            ],
            'items' => $items->all(),
        ];
    }

    // endregion

    // region adjustment

    /**
     * Sets a warehouse stock line to a counted quantity and records both an audit row
     * in stock_adjustments AND a corresponding Mouvement in the movement ledger so
     * that WarehousePva and Mouvement stay 100% synchronized.
     *
     * @return array{old: float, new: float, mouvement_id: int|null}
     */
    public function adjust(int $accountId, int $warehousePvaId, float $newQuantity, string $reason, ?int $accountUserId, array $options = []): array
    {
        return DB::transaction(function () use ($accountId, $warehousePvaId, $newQuantity, $reason, $accountUserId, $options) {
            $line = DB::table('warehouse_pva as w')
                ->join('warehouses as wh', 'wh.id', '=', 'w.warehouse_id')
                ->where('w.id', $warehousePvaId)->where('wh.account_id', $accountId)
                ->lockForUpdate()
                ->first(['w.id', 'w.quantity', 'w.warehouse_id', 'w.product_variation_attribute_id']);

            if (! $line) {
                throw ValidationException::withMessages(['warehouse_pva_id' => 'Stock line not found for this account.']);
            }

            $oldQuantity = (float) $line->quantity;
            $diff = $newQuantity - $oldQuantity;

            if ($newQuantity < 0 && $diff < 0) {
                StockGuard::checkOrFail(
                    (int) $line->warehouse_id,
                    [(int) $line->product_variation_attribute_id => abs($diff)],
                    [
                        'account_id' => $accountId,
                        'account_user' => $options['account_user'] ?? (function_exists('getAccountUser') ? getAccountUser() : null),
                        'force_negative_stock' => !empty($options['force_negative_stock']),
                        'override_reason' => $options['override_reason'] ?? $reason,
                    ]
                );
            }

            DB::table('warehouse_pva')->where('id', $line->id)->update(['quantity' => $newQuantity, 'updated_at' => now()]);

            $auditRow = [
                'account_id'                      => $accountId,
                'warehouse_id'                    => $line->warehouse_id,
                'product_variation_attribute_id'  => $line->product_variation_attribute_id,
                'account_user_id'                 => $accountUserId,
                'old_quantity'                    => $oldQuantity,
                'new_quantity'                    => $newQuantity,
                'reason'                          => $reason,
                'created_at'                      => now(),
                'updated_at'                      => now(),
            ];
            if (Schema::hasColumn('stock_adjustments', 'event_type')) {
                $auditRow['event_type'] = 'adjustment';
            }

            DB::table('stock_adjustments')->insert($auditRow);

            $mouvementId = null;
            if (abs($diff) > 0) {
                $code = DefaultCodeController::getAccountCode('Mouvement', $accountId)
                    ?? ('ADJ-' . $accountId . '-' . now()->format('YmdHis') . '-' . strtoupper(substr(uniqid(), -4)));

                $mouvement = Mouvement::create([
                    'code'              => $code,
                    'mouvement_type_id' => MouvementType::ADJUSTMENT,
                    'from_warehouse'    => $diff < 0 ? $line->warehouse_id : null,
                    'to_warehouse'      => $diff > 0 ? $line->warehouse_id : null,
                    'description'       => "Ajustement d'inventaire: " . $reason . " ({$oldQuantity} -> {$newQuantity})",
                    'statut'            => 1,
                    'account_user_id'   => $accountUserId,
                ]);

                MouvementPva::create([
                    'mouvement_id'                   => $mouvement->id,
                    'product_variation_attribute_id' => $line->product_variation_attribute_id,
                    'quantity'                       => abs($diff),
                    'price'                          => 0,
                    'statut'                         => 1,
                    'account_user_id'                => $accountUserId,
                ]);

                $mouvementId = $mouvement->id;
            }

            if ($oldQuantity <= 0 && $newQuantity > 0) {
                $hookPvaIds = [(int) $line->product_variation_attribute_id];
                $hookWarehouseId = (int) $line->warehouse_id;
                DB::afterCommit(function () use ($accountId, $hookPvaIds, $hookWarehouseId) {
                    app(BackInStockTriggerService::class)->handleStockEntered($accountId, $hookPvaIds, $hookWarehouseId);
                });
            }

            NavBadgeService::forget($accountId, 'low_stock_alerts');
            return ['old' => $oldQuantity, 'new' => $newQuantity, 'mouvement_id' => $mouvementId];
        });
    }

    // endregion
}


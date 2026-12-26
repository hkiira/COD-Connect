<?php

namespace App\Services;

use App\Http\Controllers\DefaultCodeController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\WarehouseController;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\Order;
use App\Models\Pickup;
use App\Models\Shipment;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Support\StockGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StockMovementService
{
    /**
     * Resolve the operational sub-warehouse (level-3 rayon, warehouse_type_id = 3)
     * for any given warehouse ID and nature (1 = Normal sellable, 2 = ENDM / Damaged quarantine).
     * If the warehouse is a root warehouse (type 1) or partition (type 2) without a matching
     * child rayon yet, it auto-provisions the partition/rayon so Pickups, Returns, Exitslips,
     * and SupplierReceipts always operate on the exact same stock location.
     */
    public function resolveOperationalWarehouseId(int $warehouseId, ?int $accountId = null, int $natureId = 1): int
    {
        $accountUser = function_exists('getAccountUser') ? getAccountUser() : null;
        $accountId = $accountId ?? ($accountUser?->account_id ?? 1);

        $warehouse = Warehouse::where('id', $warehouseId)->first();
        if (!$warehouse) {
            return $warehouseId;
        }

        $accountId = (int) ($warehouse->account_id ?: $accountId);

        // Already a level-3 rayon
        if ((int) $warehouse->warehouse_type_id === 3) {
            if ((int) ($warehouse->warehouse_nature_id ?? 1) === $natureId || !$warehouse->warehouse_id) {
                return (int) $warehouse->id;
            }

            $parentPartition = Warehouse::where('id', $warehouse->warehouse_id)->first();
            if (!$parentPartition) {
                return (int) $warehouse->id;
            }

            return $this->findOrCreateRayon($parentPartition, $accountId, $natureId);
        }

        // Level-2 partition -> find or create level-3 rayon of requested nature
        if ((int) $warehouse->warehouse_type_id === 2) {
            return $this->findOrCreateRayon($warehouse, $accountId, $natureId);
        }

        // Level-1 main warehouse -> find or create level-2 partition, then level-3 rayon
        $partition = Warehouse::where([
            'warehouse_id' => $warehouse->id,
            'warehouse_type_id' => 2,
        ])->first();

        if (!$partition) {
            $partition = Warehouse::create([
                'code' => DefaultCodeController::getAccountCode('Partition', $accountId),
                'title' => 'partition ' . $warehouse->title,
                'statut' => 1,
                'warehouse_type_id' => 2,
                'account_id' => $accountId,
                'warehouse_id' => $warehouse->id,
            ]);
        }

        return $this->findOrCreateRayon($partition, $accountId, $natureId);
    }

    private function findOrCreateRayon(Warehouse $parent, int $accountId, int $natureId): int
    {
        $query = Warehouse::where([
            'warehouse_id' => $parent->id,
            'warehouse_type_id' => 3,
        ]);

        if ($natureId === 1) {
            $rayon = (clone $query)
                ->orderByRaw('CASE WHEN warehouse_nature_id = 1 THEN 0 ELSE 1 END ASC')
                ->first();
        } else {
            $rayon = (clone $query)
                ->where('warehouse_nature_id', $natureId)
                ->first();
        }

        if (!$rayon) {
            $title = match ($natureId) {
                1 => 'Rayon Normale (' . $parent->title . ')',
                2 => 'Rayon Endommagé (' . $parent->title . ')',
                default => 'Rayon #' . $natureId . ' (' . $parent->title . ')',
            };

            $rayon = Warehouse::create([
                'code' => DefaultCodeController::getAccountCode('Warehouse', $accountId),
                'title' => $title,
                'statut' => 1,
                'warehouse_type_id' => 3,
                'warehouse_nature_id' => $natureId,
                'account_id' => $accountId,
                'warehouse_id' => $parent->id,
            ]);
        }

        return (int) $rayon->id;
    }

    /**
     * Race-free lock-or-create for a (warehouse_id, product_variation_attribute_id) row.
     */
    public function lockOrCreateWarehousePva(int $warehouseId, int $pvaId): WarehousePva
    {
        $now = now();
        DB::table('warehouse_pva')->insertOrIgnore([
            'warehouse_id' => $warehouseId,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 0,
            'statut' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var WarehousePva $row */
        $row = WarehousePva::where([
            'warehouse_id' => $warehouseId,
            'product_variation_attribute_id' => $pvaId,
        ])->lockForUpdate()->firstOrFail();

        return $row;
    }

    /**
     * Record a generic stock audit entry in stock_adjustments.
     */
    public function logStockAuditRow(
        int $accountId,
        int $warehouseId,
        int $pvaId,
        float $oldQty,
        float $newQty,
        string $reason,
        ?int $accountUserId,
        string $eventType,
        ?string $refType = null,
        ?int $refId = null
    ): void {
        $payload = [
            'account_id' => $accountId,
            'warehouse_id' => $warehouseId,
            'product_variation_attribute_id' => $pvaId,
            'account_user_id' => $accountUserId,
            'old_quantity' => $oldQty,
            'new_quantity' => $newQty,
            'reason' => mb_substr(trim($reason), 0, 255),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('stock_adjustments', 'event_type')) {
            $payload['event_type'] = $eventType;
            $payload['reference_type'] = $refType;
            $payload['reference_id'] = $refId;
        }

        DB::table('stock_adjustments')->insert($payload);
    }

    /**
     * Record a negative stock override audit entry in stock_adjustments.
     */
    public function logNegativeStockOverride(
        int $accountId,
        int $warehouseId,
        int $pvaId,
        float $oldQuantity,
        float $newQuantity,
        string $reason,
        ?int $accountUserId = null,
        ?string $referenceType = null,
        ?int $referenceId = null
    ): void {
        $this->logStockAuditRow(
            $accountId,
            $warehouseId,
            $pvaId,
            $oldQuantity,
            $newQuantity,
            $reason,
            $accountUserId,
            'negative_stock_override',
            $referenceType,
            $referenceId
        );
    }

    /**
     * Atomically apply a single MouvementPva line to WarehousePva with deterministic
     * row locking, StockGuard enforcement, and negative-stock override auditing.
     *
     * @param array{
     *   skip_guard?: bool,
     *   force_negative_stock?: bool,
     *   override_reason?: string|null,
     *   account_id?: int|null,
     *   account_user?: mixed,
     *   reference_type?: string|null,
     *   reference_id?: int|null,
     *   apply_from?: bool,
     *   apply_to?: bool,
     *   quantity_override?: float|int|null
     * } $options
     */
    public function mouve(MouvementPva $line, Mouvement $mouvement, array $options = []): void
    {
        DB::transaction(function () use ($line, $mouvement, $options) {
            $pvaId = (int) $line->product_variation_attribute_id;
            $qty = array_key_exists('quantity_override', $options) && $options['quantity_override'] !== null
                ? (float) $options['quantity_override']
                : (float) $line->quantity;

            if ($pvaId <= 0 || $qty == 0.0) {
                return;
            }

            $applyFrom = array_key_exists('apply_from', $options) ? (bool) $options['apply_from'] : true;
            $applyTo = array_key_exists('apply_to', $options) ? (bool) $options['apply_to'] : true;

            $fromWarehouseId = ($applyFrom && $mouvement->from_warehouse) ? (int) $mouvement->from_warehouse : null;
            $toWarehouseId = ($applyTo && $mouvement->to_warehouse) ? (int) $mouvement->to_warehouse : null;

            if (!$fromWarehouseId && !$toWarehouseId) {
                return;
            }

            $accountUser = $options['account_user'] ?? (function_exists('getAccountUser') ? getAccountUser() : null);
            $accountUserId = $accountUser?->id ?? $mouvement->account_user_id ?? $line->account_user_id;
            $accountId = isset($options['account_id']) && (int) $options['account_id'] > 0
                ? (int) $options['account_id']
                : ($accountUser?->account_id
                    ?? ($fromWarehouseId ? Warehouse::where('id', $fromWarehouseId)->value('account_id') : null)
                    ?? ($toWarehouseId ? Warehouse::where('id', $toWarehouseId)->value('account_id') : null)
                    ?? 1);

            $guardOptions = [
                'account_id' => (int) $accountId,
                'account_user' => $accountUser,
                'force_negative_stock' => !empty($options['force_negative_stock']),
                'override_reason' => $options['override_reason'] ?? null,
            ];

            $shortages = [];
            if ($fromWarehouseId && $qty > 0 && empty($options['skip_guard'])) {
                $shortages = StockGuard::checkOrFail($fromWarehouseId, [$pvaId => $qty], $guardOptions);
            }

            // Lock involved warehouses in deterministic (warehouse_id ASC, pva_id ASC) order
            $warehouseIds = array_values(array_unique(array_filter([$fromWarehouseId, $toWarehouseId])));
            sort($warehouseIds);

            $lockedRows = [];
            foreach ($warehouseIds as $wid) {
                $lockedRows[$wid] = $this->lockOrCreateWarehousePva($wid, $pvaId);
            }

            if ($fromWarehouseId) {
                $fromRow = $lockedRows[$fromWarehouseId];
                $oldFromQty = (float) $fromRow->quantity;
                $newFromQty = $oldFromQty - $qty;

                DB::table('warehouse_pva')
                    ->where('id', $fromRow->id)
                    ->decrement('quantity', $qty, ['updated_at' => now()]);

                if ($shortages !== [] && $newFromQty < 0) {
                    $this->logNegativeStockOverride(
                        (int) $accountId,
                        $fromWarehouseId,
                        $pvaId,
                        $oldFromQty,
                        $newFromQty,
                        (string) ($options['override_reason'] ?? ''),
                        $accountUserId ? (int) $accountUserId : null,
                        $options['reference_type'] ?? Mouvement::class,
                        isset($options['reference_id']) ? (int) $options['reference_id'] : (int) $mouvement->id
                    );
                }
            }

            if ($toWarehouseId) {
                $toRow = $lockedRows[$toWarehouseId];
                DB::table('warehouse_pva')
                    ->where('id', $toRow->id)
                    ->increment('quantity', $qty, ['statut' => 1, 'updated_at' => now()]);
            }
        });
    }

    /**
     * Roll back the physical stock effect of an active Mouvement in WarehousePva.
     * - If `from_warehouse` is set: adds back the deducted quantities.
     * - If `to_warehouse` is set: subtracts the added quantities.
     */
    public function rollbackMovementStock(Mouvement $mouvement, array $options = []): void
    {
        if ((int) $mouvement->statut !== 1) {
            return;
        }

        $lines = MouvementPva::where('mouvement_id', $mouvement->id)
            ->where('statut', 1)
            ->orderBy('product_variation_attribute_id', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        if ($lines->isEmpty()) {
            return;
        }

        $applyFrom = array_key_exists('apply_from', $options) ? (bool) $options['apply_from'] : true;
        $applyTo = array_key_exists('apply_to', $options) ? (bool) $options['apply_to'] : true;

        $fromWarehouseId = ($applyFrom && $mouvement->from_warehouse) ? (int) $mouvement->from_warehouse : null;
        $toWarehouseId = ($applyTo && $mouvement->to_warehouse) ? (int) $mouvement->to_warehouse : null;

        if (!$fromWarehouseId && !$toWarehouseId) {
            return;
        }

        $accountUser = $options['account_user'] ?? (function_exists('getAccountUser') ? getAccountUser() : null);
        $accountUserId = $accountUser?->id ?? $mouvement->account_user_id;
        $accountId = isset($options['account_id']) && (int) $options['account_id'] > 0
            ? (int) $options['account_id']
            : ($accountUser?->account_id
                ?? ($toWarehouseId ? Warehouse::where('id', $toWarehouseId)->value('account_id') : null)
                ?? ($fromWarehouseId ? Warehouse::where('id', $fromWarehouseId)->value('account_id') : null)
                ?? 1);

        $shortagesByPva = [];
        if (!empty($options['enforce_guard_on_reversal']) && $toWarehouseId) {
            $reversalDemands = [];
            foreach ($lines as $line) {
                $pvaId = (int) $line->product_variation_attribute_id;
                $qty = (float) $line->quantity;
                if ($pvaId > 0 && $qty > 0) {
                    $reversalDemands[$pvaId] = ($reversalDemands[$pvaId] ?? 0.0) + $qty;
                }
            }

            if ($reversalDemands !== []) {
                $shortages = StockGuard::checkOrFail($toWarehouseId, $reversalDemands, [
                    'account_id' => (int) $accountId,
                    'account_user' => $accountUser,
                    'force_negative_stock' => !empty($options['force_negative_stock']),
                    'override_reason' => $options['override_reason'] ?? null,
                ]);
                foreach ($shortages as $s) {
                    $shortagesByPva[(int) $s['pva_id']] = $s;
                }
            }
        }

        // Collect & sort unique (warehouse_id, pva_id) pairs deterministically
        $pairs = [];
        foreach ($lines as $line) {
            $pvaId = (int) $line->product_variation_attribute_id;
            $qty = (float) $line->quantity;
            if ($pvaId <= 0 || $qty == 0.0) {
                continue;
            }
            if ($fromWarehouseId) {
                $pairs["{$fromWarehouseId}:{$pvaId}"] = [$fromWarehouseId, $pvaId];
            }
            if ($toWarehouseId) {
                $pairs["{$toWarehouseId}:{$pvaId}"] = [$toWarehouseId, $pvaId];
            }
        }

        if ($pairs === []) {
            return;
        }

        usort($pairs, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $locked = [];
        foreach ($pairs as [$wid, $pid]) {
            $locked["{$wid}:{$pid}"] = $this->lockOrCreateWarehousePva($wid, $pid);
        }

        foreach ($lines as $line) {
            $pvaId = (int) $line->product_variation_attribute_id;
            $qty = (float) $line->quantity;
            if ($pvaId <= 0 || $qty == 0.0) {
                continue;
            }

            if ($fromWarehouseId) {
                $fromRow = $locked["{$fromWarehouseId}:{$pvaId}"];
                DB::table('warehouse_pva')
                    ->where('id', $fromRow->id)
                    ->increment('quantity', $qty, ['updated_at' => now()]);
            }

            if ($toWarehouseId) {
                $toRow = $locked["{$toWarehouseId}:{$pvaId}"];
                DB::table('warehouse_pva')
                    ->where('id', $toRow->id)
                    ->decrement('quantity', $qty, ['updated_at' => now()]);
            }
        }

        if ($shortagesByPva !== [] && $toWarehouseId) {
            foreach ($shortagesByPva as $pvaId => $s) {
                $newQty = (float) $s['available'] - (float) $s['requested'];
                if ($newQty < 0) {
                    $this->logNegativeStockOverride(
                        (int) $accountId,
                        $toWarehouseId,
                        (int) $pvaId,
                        (float) $s['available'],
                        $newQty,
                        (string) ($options['override_reason'] ?? ''),
                        $accountUserId ? (int) $accountUserId : null,
                        $options['reference_type'] ?? Mouvement::class,
                        isset($options['reference_id']) ? (int) $options['reference_id'] : (int) $mouvement->id
                    );
                }
            }
        }
    }

    /**
     * Reverse a movement's stock impact and delete/deactivate the movement and its lines.
     */
    public function reverseAndDeleteMovement(int|Mouvement|null $mouvement): void
    {
        if (!$mouvement) {
            return;
        }

        DB::transaction(function () use ($mouvement) {
            $mvt = $mouvement instanceof Mouvement
                ? Mouvement::where('id', $mouvement->id)->lockForUpdate()->first()
                : Mouvement::where('id', (int) $mouvement)->lockForUpdate()->first();

            if (!$mvt) {
                return;
            }

            $this->rollbackMovementStock($mvt);

            MouvementPva::where('mouvement_id', $mvt->id)->update(['statut' => 0]);
            MouvementPva::where('mouvement_id', $mvt->id)->delete();

            $mvt->update(['statut' => 0]);
            $mvt->delete();
        });
    }

    /**
     * Synchronize the Exit Movement (Bon de sortie, mouvement_type_id = 6) and WarehousePva stock
     * for a Pickup (Bon de ramassage) based on its current active orders and order lines.
     */
    public function syncPickupExitMovement(Pickup $pickup, array $options = []): ?Mouvement
    {
        return DB::transaction(function () use ($pickup, $options) {
            $pickup = Pickup::with('orders.activeOrderPvas')->find($pickup->id);
            if (!$pickup || !$pickup->warehouse_id) {
                return null;
            }

            $accountUser = $options['account_user'] ?? (function_exists('getAccountUser') ? getAccountUser() : null);
            $accountUserId = $accountUser?->id ?? $pickup->account_user_id;
            $accountId = $accountUser?->account_id ?? Warehouse::where('id', $pickup->warehouse_id)->value('account_id') ?? 1;

            $fromWarehouseId = $this->resolveOperationalWarehouseId((int) $pickup->warehouse_id, (int) $accountId);

            // Aggregate quantities per variation across all active orders of this pickup
            $aggregatedPvas = [];
            foreach ($pickup->orders as $order) {
                foreach ($order->activeOrderPvas as $orderPva) {
                    $pvaId = (int) $orderPva->product_variation_attribute_id;
                    $qty = (float) $orderPva->quantity;
                    if ($qty <= 0) {
                        continue;
                    }
                    if (!isset($aggregatedPvas[$pvaId])) {
                        $aggregatedPvas[$pvaId] = [
                            'id' => $pvaId,
                            'quantity' => 0.0,
                            'price' => (float) ($orderPva->price ?? 0),
                            'orders' => [],
                        ];
                    }
                    $aggregatedPvas[$pvaId]['quantity'] += $qty;
                    $aggregatedPvas[$pvaId]['orders'][] = $orderPva->id;
                }
            }
            ksort($aggregatedPvas);

            $existingMovement = $pickup->mouvement_id
                ? Mouvement::where('id', $pickup->mouvement_id)->lockForUpdate()->first()
                : null;

            // Step 1: Roll back any previously applied stock deduction on the existing movement
            if ($existingMovement) {
                $this->rollbackMovementStock($existingMovement);
            }

            // Step 2: If pickup now has no active order lines, deactivate its movement and return
            if (empty($aggregatedPvas)) {
                if ($existingMovement) {
                    MouvementPva::where('mouvement_id', $existingMovement->id)->delete();
                    $existingMovement->update(['statut' => 0]);
                }
                return $existingMovement;
            }

            // Step 2.5: Batched StockGuard validation BEFORE writing lines
            $demandsByPvaId = [];
            foreach ($aggregatedPvas as $pvaId => $pvaData) {
                $demandsByPvaId[(int) $pvaId] = (float) $pvaData['quantity'];
            }

            $shortages = StockGuard::checkOrFail($fromWarehouseId, $demandsByPvaId, [
                'account_id' => (int) $accountId,
                'account_user' => $accountUser,
                'force_negative_stock' => !empty($options['force_negative_stock']),
                'override_reason' => $options['override_reason'] ?? null,
            ]);

            // Step 3: Create or update the Exitslip Mouvement (mouvement_type_id = 6)
            if (!$existingMovement) {
                $existingMovement = Mouvement::create([
                    'code' => DefaultCodeController::getAccountCode('Exitslip', (int) $accountId),
                    'mouvement_type_id' => 6,
                    'from_warehouse' => $fromWarehouseId,
                    'description' => 'Bon de ramassage ' . ($pickup->code ?: ('#' . $pickup->id)),
                    'statut' => 1,
                    'account_user_id' => $accountUserId,
                ]);
                $pickup->update(['mouvement_id' => $existingMovement->id]);
            } else {
                $existingMovement->update([
                    'from_warehouse' => $fromWarehouseId,
                    'statut' => 1,
                ]);
                MouvementPva::where('mouvement_id', $existingMovement->id)->delete();
            }

            // Step 4: Create fresh MouvementPva lines and deduct stock atomically
            foreach ($aggregatedPvas as $pvaData) {
                $newSop = MouvementPva::create([
                    'product_variation_attribute_id' => $pvaData['id'],
                    'mouvement_id' => $existingMovement->id,
                    'quantity' => $pvaData['quantity'],
                    'price' => $pvaData['price'],
                    'account_user_id' => $accountUserId,
                    'statut' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->mouve($newSop, $existingMovement, array_merge($options, ['skip_guard' => true]));

                if (!empty($pvaData['orders'])) {
                    $orderPivot = [];
                    foreach ($pvaData['orders'] as $orderPvaId) {
                        $orderPivot[$orderPvaId] = [
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }
                    $newSop->orderPvas()->syncWithoutDetaching($orderPivot);
                }
            }

            // Step 5: Audit authorized negative-stock overrides that actually went negative
            if ($shortages !== []) {
                foreach ($shortages as $s) {
                    $newQty = (float) $s['available'] - (float) $s['requested'];
                    if ($newQty < 0) {
                        $this->logNegativeStockOverride(
                            (int) $accountId,
                            (int) $s['warehouse_id'],
                            (int) $s['pva_id'],
                            (float) $s['available'],
                            $newQty,
                            (string) ($options['override_reason'] ?? ''),
                            $accountUserId ? (int) $accountUserId : null,
                            Pickup::class,
                            (int) $pickup->id
                        );
                    }
                }
            }

            return $existingMovement->fresh();
        });
    }

    /**
     * Synchronize the Return Movement (Retour livreur, mouvement_type_id = 1) and WarehousePva stock
     * for a Return Shipment child based on its current returned orders.
     * Usable quantities restock into the Normal sellable rayon (natureId = 1, mouvement_id) and
     * damaged quantities route into the Quarantine/Damaged rayon (natureId = 2, damaged_mouvement_id).
     * BackInStockTriggerService fires ONLY for usable restocked quantities.
     */
    public function syncReturnShipmentMovement(Shipment $shipmentChild, int $warehouseId): ?Mouvement
    {
        return DB::transaction(function () use ($shipmentChild, $warehouseId) {
            $shipmentChild = Shipment::with('orders.activeOrderPvas')->find($shipmentChild->id);
            if (!$shipmentChild) {
                return null;
            }

            $accountUser = function_exists('getAccountUser') ? getAccountUser() : null;
            $accountUserId = $accountUser?->id ?? $shipmentChild->account_user_id;
            $accountId = $accountUser?->account_id ?? Warehouse::where('id', $warehouseId)->value('account_id') ?? 1;

            $toWarehouseId = $this->resolveOperationalWarehouseId($warehouseId, (int) $accountId, 1);

            // Split returned quantities into usable (sellable) vs damaged (quarantine) per variation
            $usablePvas = [];
            $damagedPvas = [];
            foreach ($shipmentChild->orders as $order) {
                foreach ($order->activeOrderPvas as $orderPva) {
                    $pvaId = (int) $orderPva->product_variation_attribute_id;
                    $qty = (float) $orderPva->quantity;
                    if ($qty <= 0) {
                        continue;
                    }

                    $damagedQty = min($qty, max(0.0, (float) ($orderPva->damaged_quantity ?? 0)));
                    $usableQty = max(0.0, $qty - $damagedQty);
                    $price = (float) ($orderPva->price ?? 0);

                    if ($usableQty > 0) {
                        if (!isset($usablePvas[$pvaId])) {
                            $usablePvas[$pvaId] = [
                                'id' => $pvaId,
                                'quantity' => 0.0,
                                'price' => $price,
                                'orders' => [],
                            ];
                        }
                        $usablePvas[$pvaId]['quantity'] += $usableQty;
                        $usablePvas[$pvaId]['orders'][] = $orderPva->id;
                    }

                    if ($damagedQty > 0) {
                        if (!isset($damagedPvas[$pvaId])) {
                            $damagedPvas[$pvaId] = [
                                'id' => $pvaId,
                                'quantity' => 0.0,
                                'price' => $price,
                                'orders' => [],
                            ];
                        }
                        $damagedPvas[$pvaId]['quantity'] += $damagedQty;
                        $damagedPvas[$pvaId]['orders'][] = $orderPva->id;
                    }
                }
            }

            $existingMovement = $shipmentChild->mouvement_id
                ? Mouvement::where('id', $shipmentChild->mouvement_id)->lockForUpdate()->first()
                : null;
            $existingDamagedMovement = $shipmentChild->damaged_mouvement_id
                ? Mouvement::where('id', $shipmentChild->damaged_mouvement_id)->lockForUpdate()->first()
                : null;

            // Step 1: Roll back previously added normal and damaged return stock
            if ($existingMovement) {
                $this->rollbackMovementStock($existingMovement);
            }
            if ($existingDamagedMovement) {
                $this->rollbackMovementStock($existingDamagedMovement);
            }

            $shipmentLabel = $shipmentChild->code ?: ('#' . $shipmentChild->id);

            // Step 2: Sync normal (usable) return movement
            if (empty($usablePvas)) {
                if ($existingMovement) {
                    MouvementPva::where('mouvement_id', $existingMovement->id)->delete();
                    $existingMovement->update(['statut' => 0]);
                }
            } else {
                if (!$existingMovement) {
                    $existingMovement = Mouvement::create([
                        'code' => DefaultCodeController::getAccountCode('return', (int) $accountId),
                        'mouvement_type_id' => 1,
                        'to_warehouse' => $toWarehouseId,
                        'description' => 'Bon de retour ' . $shipmentLabel,
                        'statut' => 1,
                        'account_user_id' => $accountUserId,
                    ]);
                    $shipmentChild->update(['mouvement_id' => $existingMovement->id]);
                } else {
                    $existingMovement->update([
                        'to_warehouse' => $toWarehouseId,
                        'description' => 'Bon de retour ' . $shipmentLabel,
                        'statut' => 1,
                    ]);
                    MouvementPva::where('mouvement_id', $existingMovement->id)->delete();
                }

                $this->populateReturnMovementLines($existingMovement, $usablePvas, $accountUserId);
            }

            // Step 3: Sync damaged (quarantine / rebut) return movement
            if (empty($damagedPvas)) {
                if ($existingDamagedMovement) {
                    MouvementPva::where('mouvement_id', $existingDamagedMovement->id)->delete();
                    $existingDamagedMovement->update(['statut' => 0]);
                }
            } else {
                $damagedWarehouseId = $this->resolveOperationalWarehouseId($warehouseId, (int) $accountId, 2);

                if (!$existingDamagedMovement) {
                    $existingDamagedMovement = Mouvement::create([
                        'code' => DefaultCodeController::getAccountCode('return', (int) $accountId),
                        'mouvement_type_id' => 1,
                        'to_warehouse' => $damagedWarehouseId,
                        'description' => 'Bon de retour (Rebut) ' . $shipmentLabel,
                        'statut' => 1,
                        'account_user_id' => $accountUserId,
                    ]);
                    $shipmentChild->update(['damaged_mouvement_id' => $existingDamagedMovement->id]);
                } else {
                    $existingDamagedMovement->update([
                        'to_warehouse' => $damagedWarehouseId,
                        'description' => 'Bon de retour (Rebut) ' . $shipmentLabel,
                        'statut' => 1,
                    ]);
                    MouvementPva::where('mouvement_id', $existingDamagedMovement->id)->delete();
                }

                $this->populateReturnMovementLines($existingDamagedMovement, $damagedPvas, $accountUserId);
            }

            // CRITICAL: Back-in-stock trigger fires ONLY for usable PVAs restocked into the normal rayon,
            // NEVER for damaged units routed to quarantine (natureId = 2).
            if (!empty($usablePvas)) {
                $hookAccountId = (int) $accountId;
                $hookPvaIds = array_values(array_unique(array_map('intval', array_keys($usablePvas))));
                $hookWarehouseId = (int) $toWarehouseId;
                DB::afterCommit(function () use ($hookAccountId, $hookPvaIds, $hookWarehouseId) {
                    app(BackInStockTriggerService::class)->handleStockEntered($hookAccountId, $hookPvaIds, $hookWarehouseId);
                });
            }

            return $existingMovement?->fresh() ?? $existingDamagedMovement?->fresh();
        });
    }

    private function populateReturnMovementLines(Mouvement $movement, array $aggregatedPvas, $accountUserId): void
    {
        foreach ($aggregatedPvas as $pvaData) {
            $newSop = MouvementPva::create([
                'product_variation_attribute_id' => $pvaData['id'],
                'mouvement_id' => $movement->id,
                'quantity' => $pvaData['quantity'],
                'price' => $pvaData['price'],
                'account_user_id' => $accountUserId,
                'sop_type_id' => 1,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            WarehouseController::mouve($newSop, $movement);

            if (!empty($pvaData['orders'])) {
                $orderPivot = [];
                foreach ($pvaData['orders'] as $orderPvaId) {
                    $orderPivot[$orderPvaId] = [
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                $newSop->orderPvas()->syncWithoutDetaching($orderPivot);
            }
        }
    }
}

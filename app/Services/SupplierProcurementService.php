<?php

namespace App\Services;

use App\Http\Controllers\DefaultCodeController;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderPva;
use App\Models\SupplierOrderReceiptAllocation;
use App\Models\SupplierPva;
use App\Models\SupplierPvaPriceHistory;
use App\Models\SupplierReceipt;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Support\StockGuard;
use Illuminate\Support\Facades\DB;

class SupplierProcurementService
{
    /**
     * Resolve the target operational rayon (warehouse_type_id = 3) for a given warehouse,
     * auto-provisioning the partition/rayon if needed so SupplierReceipts, Pickups, and Returns
     * always hit the exact same WarehousePva record.
     */
    public function resolveTargetStockWarehouseId(int $warehouseId, int $accountId, int $natureId = 1): int
    {
        return app(StockMovementService::class)->resolveOperationalWarehouseId($warehouseId, $accountId, $natureId);
    }

    /**
     * Synchronize physical stock (WarehousePva + Mouvement type 5) for a SupplierReceipt.
     * - If receipt is Draft (statut == 0): rolls back any previously applied movements (sellable & quarantine) and deactivates them.
     * - If receipt is Validated (statut >= 1): rolls back previous lines (if any) and applies usable units to nature=1 and damaged units to nature=2.
     */
    public function syncStockForReceipt(SupplierReceipt $supplierReceipt, ?int $accountId = null, ?int $accountUserId = null, array $options = []): array
    {
        $accountUser = $options['account_user'] ?? (function_exists('getAccountUser') ? getAccountUser() : null);
        $accountId = $accountId ?? ($accountUser?->account_id ?? $supplierReceipt->supplier?->account_id ?? 1);
        $accountUserId = $accountUserId ?? ($accountUser?->id ?? $supplierReceipt->account_user_id);

        $movementService = app(StockMovementService::class);
        $targetWarehouseId = $this->resolveTargetStockWarehouseId((int) $supplierReceipt->warehouse_id, (int) $accountId, 1);
        $quarantineWarehouseId = $this->resolveTargetStockWarehouseId((int) $supplierReceipt->warehouse_id, (int) $accountId, 2);

        // 1. Roll back existing active movements (sellable + quarantine) from WarehousePva deterministically
        $existingMovementIds = array_values(array_unique(array_filter([
            $supplierReceipt->mouvement_id ? (int) $supplierReceipt->mouvement_id : null,
            $supplierReceipt->damaged_mouvement_id ? (int) $supplierReceipt->damaged_mouvement_id : null,
        ])));
        sort($existingMovementIds);

        if ($existingMovementIds !== []) {
            $existingMovements = Mouvement::whereIn('id', $existingMovementIds)
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            $activeMovements = $existingMovements->filter(
                fn (Mouvement $m) => $m->to_warehouse && (int) $m->statut === 1
            );

            if ($activeMovements->isNotEmpty()) {
                $demandsByWarehouse = [];
                $activeMovementIds = $activeMovements->pluck('id')->all();
                $warehouseByMovementId = $activeMovements->pluck('to_warehouse', 'id')->map(fn ($wid) => (int) $wid)->all();

                $prevLines = MouvementPva::whereIn('mouvement_id', $activeMovementIds)
                    ->orderBy('mouvement_id', 'asc')
                    ->orderBy('product_variation_attribute_id', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                foreach ($prevLines as $prevLine) {
                    $wid = $warehouseByMovementId[(int) $prevLine->mouvement_id] ?? 0;
                    $pid = (int) $prevLine->product_variation_attribute_id;
                    $qty = (float) $prevLine->quantity;
                    if ($wid > 0 && $pid > 0 && $qty > 0) {
                        $demandsByWarehouse[$wid][$pid] = ($demandsByWarehouse[$wid][$pid] ?? 0.0) + $qty;
                    }
                }

                // Deterministic (warehouse_id ASC, pva_id ASC) order
                ksort($demandsByWarehouse);
                foreach ($demandsByWarehouse as &$demands) {
                    ksort($demands);
                }
                unset($demands);

                // Validate StockGuard per warehouse (NEVER swallow InsufficientStockException)
                $allShortages = [];
                foreach ($demandsByWarehouse as $wid => $demands) {
                    $whShortages = StockGuard::checkOrFail((int) $wid, $demands, [
                        'account_id' => (int) $accountId,
                        'account_user' => $accountUser,
                        'force_negative_stock' => !empty($options['force_negative_stock']),
                        'override_reason' => $options['override_reason'] ?? null,
                    ]);
                    foreach ($whShortages as $s) {
                        $allShortages[] = $s;
                    }
                }

                // Lock all affected WarehousePva rows in (warehouse_id ASC, pva_id ASC) order
                $lockedPrev = [];
                foreach ($demandsByWarehouse as $wid => $demands) {
                    foreach (array_keys($demands) as $pid) {
                        $lockedPrev[$wid][$pid] = $movementService->lockOrCreateWarehousePva((int) $wid, (int) $pid);
                    }
                }

                // Decrement stock
                foreach ($demandsByWarehouse as $wid => $demands) {
                    foreach ($demands as $pid => $qty) {
                        DB::table('warehouse_pva')
                            ->where('id', $lockedPrev[$wid][$pid]->id)
                            ->decrement('quantity', $qty, ['updated_at' => now()]);
                    }
                }

                // Log authorized negative stock overrides
                if ($allShortages !== []) {
                    foreach ($allShortages as $s) {
                        $newQty = (float) $s['available'] - (float) $s['requested'];
                        if ($newQty < 0) {
                            $movementService->logNegativeStockOverride(
                                (int) $accountId,
                                (int) $s['warehouse_id'],
                                (int) $s['pva_id'],
                                (float) $s['available'],
                                $newQty,
                                (string) ($options['override_reason'] ?? ''),
                                $accountUserId ? (int) $accountUserId : null,
                                SupplierReceipt::class,
                                (int) $supplierReceipt->id
                            );
                        }
                    }
                }
            }
        }

        // 2. If receipt is Draft (statut == 0), deactivate both movements and stop
        if ((int) $supplierReceipt->statut === SupplierReceipt::STATUS_DRAFT) {
            if ($existingMovementIds !== []) {
                Mouvement::whereIn('id', $existingMovementIds)->update(['statut' => 0]);
                MouvementPva::whereIn('mouvement_id', $existingMovementIds)->delete();
            }
            NavBadgeService::forget($accountId, 'low_stock_alerts');
            return [];
        }

        // 3. Receipt is Validated: fetch its receipt lines (deterministic order)
        $receiptLines = SupplierOrderPva::where('supplier_receipt_id', $supplierReceipt->id)
            ->whereNull('supplier_order_id')
            ->orderBy('product_variation_attribute_id', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $usableLines = [];
        $damagedLines = [];
        $usablePvaIds = [];

        foreach ($receiptLines as $line) {
            $pvaId = (int) $line->product_variation_attribute_id;
            if ($pvaId <= 0) {
                continue;
            }
            $usableQty = max(0.0, (float) $line->quantity);
            $damagedQty = max(0.0, (float) ($line->damaged_quantity ?? 0));
            $price = (float) $line->price;

            if ($usableQty > 0) {
                $usableLines[] = ['pva_id' => $pvaId, 'quantity' => $usableQty, 'price' => $price];
                $usablePvaIds[] = $pvaId;
            }
            if ($damagedQty > 0) {
                $damagedLines[] = ['pva_id' => $pvaId, 'quantity' => $damagedQty, 'price' => $price];
            }
        }

        $usablePvaIds = array_values(array_unique($usablePvaIds));
        sort($usablePvaIds);

        // Activate any draft products ONLY for PVAs with usableQty > 0
        $activatedDraftProducts = [];
        if ($usablePvaIds !== []) {
            $productIds = ProductVariationAttribute::whereIn('id', $usablePvaIds)->pluck('product_id')->unique()->all();
            if (!empty($productIds)) {
                $draftProducts = Product::whereIn('id', $productIds)
                    ->where('statut', Product::STATUS_DRAFT)
                    ->get(['id', 'title', 'reference'])
                    ->unique('id')
                    ->values();

                if ($draftProducts->isNotEmpty()) {
                    Product::whereIn('id', $draftProducts->pluck('id')->all())
                        ->where('statut', Product::STATUS_DRAFT)
                        ->update(['statut' => Product::STATUS_ACTIVE, 'updated_at' => now()]);

                    $activatedDraftProducts = $draftProducts
                        ->map(fn ($p) => [
                            'id' => (int) $p->id,
                            'title' => $p->title,
                            'reference' => $p->reference,
                        ])
                        ->all();
                }
            }
        }

        // 4. Prepare/deactivate usable movement (mouvement_id -> nature 1) and quarantine movement (damaged_mouvement_id -> nature 2)
        $receiptUpdates = [];
        $usableMovement = null;
        if ($usableLines !== []) {
            if ($supplierReceipt->mouvement_id) {
                $usableMovement = Mouvement::where('id', $supplierReceipt->mouvement_id)->lockForUpdate()->first();
                if ($usableMovement) {
                    $usableMovement->update([
                        'to_warehouse' => $targetWarehouseId,
                        'statut' => 1,
                    ]);
                    MouvementPva::where('mouvement_id', $usableMovement->id)->delete();
                }
            }
            if (!$usableMovement) {
                $usableMovement = Mouvement::create([
                    'code' => DefaultCodeController::getAccountCode('Receipt', $accountId),
                    'mouvement_type_id' => 5,
                    'to_warehouse' => $targetWarehouseId,
                    'statut' => 1,
                    'account_user_id' => $accountUserId,
                ]);
                $receiptUpdates['mouvement_id'] = $usableMovement->id;
            }
        } elseif ($supplierReceipt->mouvement_id) {
            Mouvement::where('id', $supplierReceipt->mouvement_id)->update(['statut' => 0]);
            MouvementPva::where('mouvement_id', $supplierReceipt->mouvement_id)->delete();
        }

        $damagedMovement = null;
        if ($damagedLines !== []) {
            $damagedDescription = 'Réception fournisseur (Quarantaine) ' . $supplierReceipt->code;
            if ($supplierReceipt->damaged_mouvement_id) {
                $damagedMovement = Mouvement::where('id', $supplierReceipt->damaged_mouvement_id)->lockForUpdate()->first();
                if ($damagedMovement) {
                    $damagedMovement->update([
                        'to_warehouse' => $quarantineWarehouseId,
                        'description' => $damagedDescription,
                        'statut' => 1,
                    ]);
                    MouvementPva::where('mouvement_id', $damagedMovement->id)->delete();
                }
            }
            if (!$damagedMovement) {
                $damagedMovement = Mouvement::create([
                    'code' => DefaultCodeController::getAccountCode('Receipt', $accountId),
                    'description' => $damagedDescription,
                    'mouvement_type_id' => 5,
                    'to_warehouse' => $quarantineWarehouseId,
                    'statut' => 1,
                    'account_user_id' => $accountUserId,
                ]);
                $receiptUpdates['damaged_mouvement_id'] = $damagedMovement->id;
            }
        } elseif ($supplierReceipt->damaged_mouvement_id) {
            Mouvement::where('id', $supplierReceipt->damaged_mouvement_id)->update(['statut' => 0]);
            MouvementPva::where('mouvement_id', $supplierReceipt->damaged_mouvement_id)->delete();
        }

        if ($receiptUpdates !== []) {
            $supplierReceipt->update($receiptUpdates);
        }

        // 5. Lock all target WarehousePva rows in deterministic (warehouse_id ASC, pva_id ASC) order
        $targetPairs = [];
        foreach ($usableLines as $ul) {
            $targetPairs[$targetWarehouseId][$ul['pva_id']] = true;
        }
        foreach ($damagedLines as $dl) {
            $targetPairs[$quarantineWarehouseId][$dl['pva_id']] = true;
        }
        ksort($targetPairs);

        $lockedTarget = [];
        foreach ($targetPairs as $wid => $pvaMap) {
            $pvaKeys = array_keys($pvaMap);
            sort($pvaKeys);
            foreach ($pvaKeys as $pid) {
                $lockedTarget[$wid][$pid] = $movementService->lockOrCreateWarehousePva((int) $wid, (int) $pid);
            }
        }

        // 6. Insert MouvementPva lines & increment stock atomically
        $enteredUsablePvaIds = [];
        if ($usableMovement) {
            foreach ($usableLines as $ul) {
                $pvaId = $ul['pva_id'];
                $qty = $ul['quantity'];
                $price = $ul['price'];

                MouvementPva::create([
                    'product_variation_attribute_id' => $pvaId,
                    'mouvement_id' => $usableMovement->id,
                    'quantity' => $qty,
                    'price' => $price,
                    'account_user_id' => $accountUserId,
                    'created_at' => now(),
                    'updated_at' => now(),
                    'sop_type_id' => 1,
                    'statut' => 1,
                ]);

                DB::table('warehouse_pva')
                    ->where('id', $lockedTarget[$targetWarehouseId][$pvaId]->id)
                    ->increment('quantity', $qty, ['statut' => 1, 'updated_at' => now()]);

                $enteredUsablePvaIds[] = $pvaId;
            }
        }

        if ($damagedMovement) {
            foreach ($damagedLines as $dl) {
                $pvaId = $dl['pva_id'];
                $qty = $dl['quantity'];
                $price = $dl['price'];

                MouvementPva::create([
                    'product_variation_attribute_id' => $pvaId,
                    'mouvement_id' => $damagedMovement->id,
                    'quantity' => $qty,
                    'price' => $price,
                    'account_user_id' => $accountUserId,
                    'created_at' => now(),
                    'updated_at' => now(),
                    'sop_type_id' => 1,
                    'statut' => 1,
                ]);

                DB::table('warehouse_pva')
                    ->where('id', $lockedTarget[$quarantineWarehouseId][$pvaId]->id)
                    ->increment('quantity', $qty, ['statut' => 1, 'updated_at' => now()]);
            }
        }

        // Fire back-in-stock hook ONLY for usable stock entering sellable rayon
        if ($enteredUsablePvaIds !== []) {
            $hookAccountId = (int) $accountId;
            $hookPvaIds = array_values(array_unique($enteredUsablePvaIds));
            $hookWarehouseId = (int) $targetWarehouseId;
            DB::afterCommit(function () use ($hookAccountId, $hookPvaIds, $hookWarehouseId) {
                app(BackInStockTriggerService::class)->handleStockEntered($hookAccountId, $hookPvaIds, $hookWarehouseId);
            });
        }

        NavBadgeService::forget($accountId, 'low_stock_alerts');
        return $activatedDraftProducts;
    }

    /**
     * Allocate a validated receipt's lines against open SupplierOrders of the same supplier using FIFO.
     * Priority:
     *  1. Target SupplierOrder (`supplier_receipts.target_supplier_order_id`) if set and open
     *  2. Open orders (`statut IN (1, 2)`) for the same supplier and same warehouse (`created_at ASC, id ASC`)
     *  3. Open orders (`statut IN (1, 2)`) for the same supplier in any other warehouse (`created_at ASC, id ASC`)
     * Any remaining usable quantity not covered by open orders is recorded as `hors_commande_quantity`.
     * Damaged units are NOT allocated against POs and remain open until replaced or manually closed.
     *
     * @return array<int, array<string, mixed>> Price drift warnings (> 5% variance vs PO or catalog price)
     */
    public function allocateReceiptFifo(SupplierReceipt $supplierReceipt, bool $updateSupplierPrices = true): array
    {
        // First clear any previous allocations & price history for this receipt so it's idempotent
        $this->deallocateReceiptFifo($supplierReceipt);

        if ((int) $supplierReceipt->statut === SupplierReceipt::STATUS_DRAFT) {
            return [];
        }

        // SAFEGUARD 2: Ensure idempotent price history even if called standalone
        SupplierPvaPriceHistory::where('source_type', 'receipt_validation')
            ->where('source_id', $supplierReceipt->id)
            ->delete();

        $accountUser = function_exists('getAccountUser') ? getAccountUser() : null;
        $accountId = (int) ($accountUser?->account_id
            ?? $supplierReceipt->supplier?->account_id
            ?? Warehouse::where('id', $supplierReceipt->warehouse_id)->value('account_id')
            ?? 1);
        $accountUserId = $accountUser?->id ?? $supplierReceipt->account_user_id;
        $targetOrderId = (int) ($supplierReceipt->target_supplier_order_id ?? 0);

        $receiptLines = SupplierOrderPva::where('supplier_receipt_id', $supplierReceipt->id)
            ->whereNull('supplier_order_id')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        $affectedOrderIds = [];
        $priceDriftWarnings = [];

        foreach ($receiptLines as $receiptLine) {
            $pvaId = (int) $receiptLine->product_variation_attribute_id;
            $remainingToAllocate = max(0, (int) $receiptLine->quantity);
            $price = (float) $receiptLine->price;

            $existingSupPva = $supplierReceipt->supplier_id
                ? SupplierPva::where('supplier_id', $supplierReceipt->supplier_id)
                    ->where('product_variation_attribute_id', $pvaId)
                    ->first()
                : null;
            $previousCatalogPrice = $existingSupPva ? (float) $existingSupPva->price : null;
            $isNewSupPva = !$existingSupPva;

            // Update or create default SupplierPva price if requested & record price history
            if ($updateSupplierPrices && $supplierReceipt->supplier_id) {
                if ($isNewSupPva) {
                    $supPva = SupplierPva::create([
                        'supplier_id' => $supplierReceipt->supplier_id,
                        'product_variation_attribute_id' => $pvaId,
                        'price' => $price,
                        'statut' => 1,
                        'account_id' => $accountId,
                    ]);
                    if ($price > 0) {
                        SupplierPvaPriceHistory::create([
                            'account_id' => $accountId,
                            'supplier_id' => (int) $supplierReceipt->supplier_id,
                            'product_variation_attribute_id' => $pvaId,
                            'previous_price' => null,
                            'new_price' => round($price, 4),
                            'change_pct' => null,
                            'source_type' => 'receipt_validation',
                            'source_id' => (int) $supplierReceipt->id,
                            'account_user_id' => $accountUserId ? (int) $accountUserId : null,
                            'notes' => 'Réception ' . $supplierReceipt->code,
                        ]);
                    }
                } elseif ($price > 0 && (float) $existingSupPva->price !== $price) {
                    $prev = (float) $existingSupPva->price;
                    $changePct = $prev > 0 ? round((($price - $prev) / $prev) * 100, 2) : null;
                    $existingSupPva->update(['price' => $price]);

                    SupplierPvaPriceHistory::create([
                        'account_id' => $accountId,
                        'supplier_id' => (int) $supplierReceipt->supplier_id,
                        'product_variation_attribute_id' => $pvaId,
                        'previous_price' => $prev > 0 ? round($prev, 4) : null,
                        'new_price' => round($price, 4),
                        'change_pct' => $changePct,
                        'source_type' => 'receipt_validation',
                        'source_id' => (int) $supplierReceipt->id,
                        'account_user_id' => $accountUserId ? (int) $accountUserId : null,
                        'notes' => 'Réception ' . $supplierReceipt->code,
                    ]);
                }
            }

            // Compute price drift warning (> 5% vs po_unit_price or prior supplier_pva.price)
            $poUnitPrice = $receiptLine->po_unit_price !== null ? (float) $receiptLine->po_unit_price : null;
            $referencePrice = null;
            $referenceSource = null;
            if ($poUnitPrice !== null && $poUnitPrice > 0) {
                $referencePrice = $poUnitPrice;
                $referenceSource = 'po';
            } elseif ($previousCatalogPrice !== null && $previousCatalogPrice > 0) {
                $referencePrice = $previousCatalogPrice;
                $referenceSource = 'catalog';
            }

            if ($price > 0 && $referencePrice !== null && $referencePrice > 0) {
                $driftPct = round((($price - $referencePrice) / $referencePrice) * 100, 2);
                if (abs($driftPct) > 5.0) {
                    $priceDriftWarnings[] = [
                        'pva_id' => $pvaId,
                        'receipt_price' => round($price, 4),
                        'reference_price' => round($referencePrice, 4),
                        'reference_source' => $referenceSource,
                        'drift_pct' => $driftPct,
                    ];
                }
            }

            // SAFEGUARD 1: Cleanly skip lines where usable quantity <= 0 (e.g. 100% damaged)
            if ($remainingToAllocate <= 0) {
                $receiptLine->update([
                    'hors_commande_quantity' => 0,
                    'statut' => 2,
                ]);
                continue;
            }

            // Find open SupplierOrder lines for this supplier & variation
            // Target PO prioritized first, then same warehouse, then oldest order first
            $openOrderLines = SupplierOrderPva::query()
                ->select('supplier_order_pva.*')
                ->join('supplier_orders as so', 'so.id', '=', 'supplier_order_pva.supplier_order_id')
                ->whereNull('so.deleted_at')
                ->whereNull('supplier_order_pva.deleted_at')
                ->whereNull('supplier_order_pva.supplier_receipt_id')
                ->where('so.supplier_id', $supplierReceipt->supplier_id)
                ->whereIn('so.statut', [SupplierOrder::STATUS_PENDING, SupplierOrder::STATUS_PARTIAL])
                ->where('supplier_order_pva.product_variation_attribute_id', $pvaId)
                ->whereRaw('(supplier_order_pva.quantity - supplier_order_pva.received_quantity - supplier_order_pva.cancelled_quantity) > 0')
                ->orderByRaw('CASE WHEN ? > 0 AND so.id = ? THEN 0 ELSE 1 END ASC', [$targetOrderId, $targetOrderId])
                ->orderByRaw('CASE WHEN so.warehouse_id = ? THEN 0 ELSE 1 END ASC', [(int) $supplierReceipt->warehouse_id])
                ->orderBy('so.created_at', 'asc')
                ->orderBy('so.id', 'asc')
                ->orderBy('supplier_order_pva.id', 'asc')
                ->lockForUpdate()
                ->get();

            foreach ($openOrderLines as $orderLine) {
                if ($remainingToAllocate <= 0) {
                    break;
                }

                $orderLineRemaining = max(
                    0,
                    (int) $orderLine->quantity - (int) $orderLine->received_quantity - (int) $orderLine->cancelled_quantity
                );

                if ($orderLineRemaining <= 0) {
                    continue;
                }

                $allocQty = min($remainingToAllocate, $orderLineRemaining);

                SupplierOrderReceiptAllocation::create([
                    'supplier_order_id' => $orderLine->supplier_order_id,
                    'supplier_order_pva_id' => $orderLine->id,
                    'supplier_receipt_id' => $supplierReceipt->id,
                    'supplier_receipt_pva_id' => $receiptLine->id,
                    'product_variation_attribute_id' => $pvaId,
                    'allocated_quantity' => $allocQty,
                ]);

                $newReceived = (int) $orderLine->received_quantity + $allocQty;
                $isLineDone = ($newReceived + (int) $orderLine->cancelled_quantity) >= (int) $orderLine->quantity;

                $orderLine->update([
                    'received_quantity' => $newReceived,
                    'statut' => $isLineDone ? 2 : 1,
                ]);

                $remainingToAllocate -= $allocQty;
                $affectedOrderIds[$orderLine->supplier_order_id] = true;
            }

            // Record any leftover usable quantity as Hors Commande on the receipt line
            $receiptLine->update([
                'hors_commande_quantity' => $remainingToAllocate,
                'statut' => 2,
            ]);
        }

        // Recalculate status for all affected SupplierOrders
        foreach (array_keys($affectedOrderIds) as $orderId) {
            $order = SupplierOrder::find($orderId);
            if ($order) {
                $this->recalculateOrderStatus($order);
            }
        }

        return $priceDriftWarnings;
    }

    /**
     * Reverse FIFO allocations of a SupplierReceipt, remove receipt-scoped price history,
     * and recalculate affected SupplierOrders.
     */
    public function deallocateReceiptFifo(SupplierReceipt $supplierReceipt): void
    {
        $allocations = SupplierOrderReceiptAllocation::where('supplier_receipt_id', $supplierReceipt->id)
            ->lockForUpdate()
            ->get();

        $affectedOrderIds = [];

        foreach ($allocations as $alloc) {
            $orderLine = SupplierOrderPva::where('id', $alloc->supplier_order_pva_id)->lockForUpdate()->first();
            if ($orderLine) {
                $newReceived = max(0, (int) $orderLine->received_quantity - (int) $alloc->allocated_quantity);
                $isLineDone = ($newReceived + (int) $orderLine->cancelled_quantity) >= (int) $orderLine->quantity;
                $orderLine->update([
                    'received_quantity' => $newReceived,
                    'statut' => $isLineDone ? 2 : 1,
                ]);
                $affectedOrderIds[$orderLine->supplier_order_id] = true;
            }
            $alloc->delete();
        }

        // Remove price history entries generated by this receipt validation (idempotent)
        SupplierPvaPriceHistory::where('source_type', 'receipt_validation')
            ->where('source_id', $supplierReceipt->id)
            ->delete();

        // Reset hors_commande_quantity on receipt lines
        SupplierOrderPva::where('supplier_receipt_id', $supplierReceipt->id)
            ->whereNull('supplier_order_id')
            ->update([
                'hors_commande_quantity' => 0,
                'statut' => 1,
            ]);

        foreach (array_keys($affectedOrderIds) as $orderId) {
            $order = SupplierOrder::find($orderId);
            if ($order) {
                $this->recalculateOrderStatus($order);
            }
        }
    }

    /**
     * Validate a SupplierReceipt:
     * - Captures locked pre-receipt sellable on_hand BEFORE stock increment (WAC)
     * - Sets statut = 1 (Validated)
     * - Syncs stock (WarehousePva + Mouvement for sellable nature=1 and quarantine nature=2)
     * - Allocates FIFO against open SupplierOrders (prioritizing target_supplier_order_id)
     * - Applies moving WAC to variations and receipt lines (strictly on usable quantity)
     */
    public function validateReceipt(SupplierReceipt $supplierReceipt): SupplierReceipt
    {
        return DB::transaction(function () use ($supplierReceipt) {
            $accountUser = function_exists('getAccountUser') ? getAccountUser() : null;
            $accountId = (int) ($accountUser?->account_id
                ?? $supplierReceipt->supplier?->account_id
                ?? Warehouse::where('id', $supplierReceipt->warehouse_id)->value('account_id')
                ?? 1);

            $pvaIds = SupplierOrderPva::where('supplier_receipt_id', $supplierReceipt->id)
                ->whereNull('supplier_order_id')
                ->whereNull('deleted_at')
                ->pluck('product_variation_attribute_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            $costService = app(InventoryCostService::class);
            // SAFEGUARD 2: Capture locked pre-receipt sellable on-hand strictly BEFORE stock increment
            $priorOnHand = $costService->capturePriorSellableOnHand($accountId, $pvaIds);

            $supplierReceipt->update(['statut' => SupplierReceipt::STATUS_VALIDATED]);
            $activated = $this->syncStockForReceipt($supplierReceipt, $accountId);
            $priceDriftWarnings = $this->allocateReceiptFifo($supplierReceipt, true);
            $costService->applyReceiptWac($supplierReceipt, $priorOnHand);

            $fresh = $supplierReceipt->fresh();
            $fresh->setAttribute('activated_draft_products', $activated);
            $fresh->setAttribute('price_drift_warnings', $priceDriftWarnings);
            return $fresh;
        });
    }

    /**
     * Unvalidate (Dévalider) a SupplierReceipt back to Draft (statut = 0):
     * - Reverses FIFO allocations on SupplierOrders and updates their statuses
     * - Removes price history entries created by this receipt validation
     * - Reverses stock movements (sellable & quarantine) with StockGuard & override support
     * - Recalculates moving WAC chronologically for affected variations
     */
    public function unvalidateReceipt(SupplierReceipt $supplierReceipt, array $options = []): SupplierReceipt
    {
        return DB::transaction(function () use ($supplierReceipt, $options) {
            $pvaIds = SupplierOrderPva::where('supplier_receipt_id', $supplierReceipt->id)
                ->whereNull('supplier_order_id')
                ->pluck('product_variation_attribute_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            $movementIds = array_values(array_unique(array_filter([
                $supplierReceipt->mouvement_id ? (int) $supplierReceipt->mouvement_id : null,
                $supplierReceipt->damaged_mouvement_id ? (int) $supplierReceipt->damaged_mouvement_id : null,
            ])));

            if ($movementIds !== []) {
                $mvtPvaIds = MouvementPva::whereIn('mouvement_id', $movementIds)
                    ->pluck('product_variation_attribute_id')
                    ->map(fn ($id) => (int) $id)
                    ->filter(fn (int $id) => $id > 0)
                    ->all();
                $pvaIds = array_values(array_unique(array_merge($pvaIds, $mvtPvaIds)));
            }
            sort($pvaIds);

            // SAFEGUARD: Check & reverse stock FIRST so a StockGuard failure never touches PO allocations or price history
            $supplierReceipt->update(['statut' => SupplierReceipt::STATUS_DRAFT]);
            $this->syncStockForReceipt($supplierReceipt, null, null, $options);
            $this->deallocateReceiptFifo($supplierReceipt);

            $costService = app(InventoryCostService::class);
            foreach ($pvaIds as $pvaId) {
                $costService->recalculatePvaWac($pvaId);
            }

            return $supplierReceipt->fresh();
        });
    }

    /**
     * Fetch supplier price intelligence and history for a list of variations.
     *
     * @param array<int> $pvaIds
     * @return array<int, array<string, mixed>>
     */
    public function getSupplierPriceHistory(int $accountId, int $supplierId, array $pvaIds, ?int $targetOrderId = null): array
    {
        $pvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds), fn (int $id) => $id > 0)));
        if ($supplierId <= 0 || $pvaIds === []) {
            return [];
        }

        // Verify supplier belongs to account
        $supplierOwned = DB::table('suppliers')
            ->where('id', $supplierId)
            ->where('account_id', $accountId)
            ->whereNull('deleted_at')
            ->exists();
        if (!$supplierOwned) {
            return [];
        }

        // 1. Current catalog prices from supplier_pva
        $catalogPrices = DB::table('supplier_pva as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('sp.supplier_id', $supplierId)
            ->where('s.account_id', $accountId)
            ->whereIn('sp.product_variation_attribute_id', $pvaIds)
            ->pluck('sp.price', 'sp.product_variation_attribute_id');

        // 2. Latest validated receipt line per PVA for this supplier
        $latestReceiptsRows = DB::table('supplier_order_pva as sop')
            ->join('supplier_receipts as sr', 'sr.id', '=', 'sop.supplier_receipt_id')
            ->join('account_user as au', 'au.id', '=', 'sr.account_user_id')
            ->where('au.account_id', $accountId)
            ->where('sr.supplier_id', $supplierId)
            ->where('sr.statut', '>=', SupplierReceipt::STATUS_VALIDATED)
            ->whereNull('sr.deleted_at')
            ->whereNull('sop.deleted_at')
            ->whereNull('sop.supplier_order_id')
            ->whereIn('sop.product_variation_attribute_id', $pvaIds)
            ->where('sop.price', '>', 0)
            ->where('sop.quantity', '>', 0)
            ->orderByDesc('sr.created_at')
            ->orderByDesc('sr.id')
            ->orderByDesc('sop.id')
            ->select(
                'sop.product_variation_attribute_id as pva_id',
                'sop.price',
                'sr.created_at',
                'sr.code'
            )
            ->get();

        $lastReceiptByPva = [];
        foreach ($latestReceiptsRows as $row) {
            $pid = (int) $row->pva_id;
            if (!isset($lastReceiptByPva[$pid])) {
                $lastReceiptByPva[$pid] = $row;
            }
        }

        // 3. Target PO unit price if provided
        $poPriceByPva = [];
        $poCode = null;
        if ($targetOrderId !== null && $targetOrderId > 0) {
            $order = SupplierOrder::where('id', $targetOrderId)
                ->where('supplier_id', $supplierId)
                ->whereHas('accountUser', fn ($q) => $q->where('account_id', $accountId))
                ->first();
            if ($order) {
                $poCode = $order->code;
                $poPriceByPva = DB::table('supplier_order_pva')
                    ->where('supplier_order_id', $order->id)
                    ->whereNull('supplier_receipt_id')
                    ->whereNull('deleted_at')
                    ->whereIn('product_variation_attribute_id', $pvaIds)
                    ->pluck('price', 'product_variation_attribute_id')
                    ->all();
            }
        }

        // 4. Price history records
        $historyRows = SupplierPvaPriceHistory::where('account_id', $accountId)
            ->where('supplier_id', $supplierId)
            ->whereIn('product_variation_attribute_id', $pvaIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('product_variation_attribute_id');

        $result = [];
        foreach ($pvaIds as $pvaId) {
            $catalogPrice = isset($catalogPrices[$pvaId]) ? round((float) $catalogPrices[$pvaId], 4) : null;
            $lastRcpt = $lastReceiptByPva[$pvaId] ?? null;
            $lastReceiptPrice = $lastRcpt ? round((float) $lastRcpt->price, 4) : null;
            $poUnitPrice = isset($poPriceByPva[$pvaId]) ? round((float) $poPriceByPva[$pvaId], 4) : null;

            $refPrice = ($poUnitPrice !== null && $poUnitPrice > 0) ? $poUnitPrice : $lastReceiptPrice;
            $driftVsCatalog = ($refPrice !== null && $refPrice > 0 && $catalogPrice !== null && $catalogPrice > 0)
                ? round((($refPrice - $catalogPrice) / $catalogPrice) * 100, 2)
                : null;
            $driftVsLastReceipt = ($poUnitPrice !== null && $poUnitPrice > 0 && $lastReceiptPrice !== null && $lastReceiptPrice > 0)
                ? round((($poUnitPrice - $lastReceiptPrice) / $lastReceiptPrice) * 100, 2)
                : null;

            $history = ($historyRows->get($pvaId) ?? collect())
                ->take(20)
                ->map(fn (SupplierPvaPriceHistory $h) => [
                    'id' => (int) $h->id,
                    'previous_price' => $h->previous_price !== null ? (float) $h->previous_price : null,
                    'new_price' => (float) $h->new_price,
                    'change_pct' => $h->change_pct !== null ? (float) $h->change_pct : null,
                    'source_type' => $h->source_type,
                    'source_id' => $h->source_id !== null ? (int) $h->source_id : null,
                    'notes' => $h->notes,
                    'created_at' => $h->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();

            $result[$pvaId] = [
                'pva_id' => $pvaId,
                'catalog_price' => $catalogPrice,
                'last_receipt_price' => $lastReceiptPrice,
                'last_receipt_date' => $lastRcpt?->created_at ? (string) $lastRcpt->created_at : null,
                'last_receipt_code' => $lastRcpt?->code ?? null,
                'po_unit_price' => $poUnitPrice,
                'po_code' => $poCode,
                'drift_vs_catalog_pct' => $driftVsCatalog,
                'drift_vs_last_receipt_pct' => $driftVsLastReceipt,
                'history' => $history,
            ];
        }

        return $result;
    }

    /**
     * Recalculate a SupplierOrder's status based on its lines:
     * - Draft (0) and Cancelled (4) stay untouched unless forced.
     * - If total received == 0 and total cancelled == 0 -> STATUS_PENDING (1)
     * - If total remaining == 0 (all received or closed) -> STATUS_COMPLETED (3)
     * - If total received > 0 and total remaining > 0 -> STATUS_PARTIAL (2)
     */
    public function recalculateOrderStatus(SupplierOrder $supplierOrder, bool $forceFromClosed = true): SupplierOrder
    {
        if (in_array((int) $supplierOrder->statut, [SupplierOrder::STATUS_DRAFT, SupplierOrder::STATUS_CANCELLED], true)) {
            return $supplierOrder;
        }

        $lines = SupplierOrderPva::where('supplier_order_id', $supplierOrder->id)
            ->whereNull('supplier_receipt_id')
            ->get();

        if ($lines->isEmpty()) {
            return $supplierOrder;
        }

        $totalOrdered = 0;
        $totalReceived = 0;
        $totalCancelled = 0;

        foreach ($lines as $line) {
            $qty = max(0, (int) $line->quantity);
            $rec = min($qty, max(0, (int) $line->received_quantity));
            $canc = min(max(0, $qty - $rec), max(0, (int) $line->cancelled_quantity));

            $totalOrdered += $qty;
            $totalReceived += $rec;
            $totalCancelled += $canc;
        }

        $totalRemaining = max(0, $totalOrdered - $totalReceived - $totalCancelled);

        if ($totalOrdered > 0 && $totalRemaining === 0) {
            $newStatus = SupplierOrder::STATUS_COMPLETED;
        } elseif ($totalReceived > 0) {
            $newStatus = SupplierOrder::STATUS_PARTIAL;
        } else {
            $newStatus = SupplierOrder::STATUS_PENDING;
        }

        if ((int) $supplierOrder->statut !== $newStatus) {
            $supplierOrder->update(['statut' => $newStatus]);
        }

        return $supplierOrder;
    }

    /**
     * Force-close remaining quantities on a SupplierOrder (or a specific variation line within it)
     * when the supplier will never deliver the rest ("Clôturer le reste").
     */
    public function closeOrderRemaining(SupplierOrder $supplierOrder, ?int $pvaId = null): SupplierOrder
    {
        return DB::transaction(function () use ($supplierOrder, $pvaId) {
            if ((int) $supplierOrder->statut === SupplierOrder::STATUS_DRAFT) {
                $supplierOrder->update(['statut' => SupplierOrder::STATUS_CANCELLED]);
                return $supplierOrder->fresh();
            }

            $query = SupplierOrderPva::where('supplier_order_id', $supplierOrder->id)
                ->whereNull('supplier_receipt_id')
                ->lockForUpdate();

            if ($pvaId !== null) {
                $query->where('product_variation_attribute_id', $pvaId);
            }

            $lines = $query->get();

            foreach ($lines as $line) {
                $remaining = max(0, (int) $line->quantity - (int) $line->received_quantity - (int) $line->cancelled_quantity);
                if ($remaining > 0) {
                    $line->update([
                        'cancelled_quantity' => (int) $line->cancelled_quantity + $remaining,
                        'statut' => 2,
                    ]);
                }
            }

            return $this->recalculateOrderStatus($supplierOrder->fresh());
        });
    }

    /**
     * Reconcile historical SupplierOrders and SupplierReceipts in the database:
     * 1. Splits legacy 2024 shared rows (where both supplier_order_id and supplier_receipt_id are set on the same row)
     *    into clean separate order lines + receipt lines + allocation records.
     * 2. Normalizes legacy statuses and fixes 2026 orders created with accidental draft status.
     * 3. Runs FIFO allocation for unallocated validated receipts (without duplicating stock movements).
     */
    public function reconcileHistoricalData(): array
    {
        return DB::transaction(function () {
            $splitCount = 0;
            $reconciledReceipts = 0;

            // 1. Split legacy rows that have BOTH supplier_order_id and supplier_receipt_id
            $sharedRows = SupplierOrderPva::whereNotNull('supplier_order_id')
                ->whereNotNull('supplier_receipt_id')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            $legacyOrderIds = [];

            foreach ($sharedRows as $shared) {
                $orderId = (int) $shared->supplier_order_id;
                $receiptId = (int) $shared->supplier_receipt_id;
                $qty = max(0, (int) $shared->quantity);

                // Create dedicated receipt line
                $receiptLine = SupplierOrderPva::create([
                    'supplier_order_id' => null,
                    'supplier_receipt_id' => $receiptId,
                    'product_variation_attribute_id' => $shared->product_variation_attribute_id,
                    'quantity' => $qty,
                    'received_quantity' => 0,
                    'cancelled_quantity' => 0,
                    'hors_commande_quantity' => 0,
                    'price' => $shared->price,
                    'account_user_id' => $shared->account_user_id,
                    'sop_type_id' => 1,
                    'statut' => 2,
                    'created_at' => $shared->created_at,
                    'updated_at' => $shared->updated_at,
                ]);

                // Convert existing shared row into a pure order line
                $shared->update([
                    'supplier_receipt_id' => null,
                    'received_quantity' => $qty,
                    'cancelled_quantity' => 0,
                    'hors_commande_quantity' => 0,
                    'statut' => 2,
                ]);

                // Create allocation link
                SupplierOrderReceiptAllocation::create([
                    'supplier_order_id' => $orderId,
                    'supplier_order_pva_id' => $shared->id,
                    'supplier_receipt_id' => $receiptId,
                    'supplier_receipt_pva_id' => $receiptLine->id,
                    'product_variation_attribute_id' => $shared->product_variation_attribute_id,
                    'allocated_quantity' => $qty,
                ]);

                $legacyOrderIds[$orderId] = true;
                $splitCount++;
            }

            // Recalculate status for those split legacy orders (they will become STATUS_COMPLETED = 3)
            foreach (array_keys($legacyOrderIds) as $orderId) {
                $order = SupplierOrder::find($orderId);
                if ($order) {
                    if ((int) $order->statut === 0) {
                        $order->update(['statut' => SupplierOrder::STATUS_PENDING]);
                    }
                    $this->recalculateOrderStatus($order);
                }
            }

            // 2. Fix 2026 orders (id >= 145) that were saved with statut = 0 due to form default switch
            SupplierOrder::where('id', '>=', 145)
                ->where('statut', 0)
                ->update(['statut' => SupplierOrder::STATUS_PENDING]);

            // Normalize SupplierReceipt statuses (1, 2, 3 -> 1 Validated)
            SupplierReceipt::whereIn('statut', [2, 3])
                ->update(['statut' => SupplierReceipt::STATUS_VALIDATED]);

            // 3. Run FIFO allocation on validated receipts that don't have allocations yet (e.g. 2026 receipts)
            $allocatedReceiptIds = SupplierOrderReceiptAllocation::distinct()->pluck('supplier_receipt_id')->toArray();

            $unallocatedReceipts = SupplierReceipt::where('statut', SupplierReceipt::STATUS_VALIDATED)
                ->whereNotIn('id', $allocatedReceiptIds)
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            foreach ($unallocatedReceipts as $receipt) {
                $this->allocateReceiptFifo($receipt, false);
                $reconciledReceipts++;
            }

            // 4. Recalculate status on all non-draft, non-cancelled orders
            $allOrders = SupplierOrder::whereNotIn('statut', [SupplierOrder::STATUS_DRAFT, SupplierOrder::STATUS_CANCELLED])->get();
            foreach ($allOrders as $order) {
                $this->recalculateOrderStatus($order);
            }

            return [
                'split_legacy_lines' => $splitCount,
                'reconciled_receipts' => $reconciledReceipts,
                'order_status_summary' => SupplierOrder::selectRaw('statut, count(*) as total')->groupBy('statut')->pluck('total', 'statut')->toArray(),
            ];
        });
    }
}


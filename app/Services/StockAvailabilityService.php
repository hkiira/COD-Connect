<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Computes account-scoped On Hand (sellable), Reserved, Incoming, and ATP
 * availability per product variation, normalized consistently to root warehouses
 * (warehouse_type_id = 1) while excluding quarantine rayons (warehouse_nature_id = 2).
 */
class StockAvailabilityService
{
    /**
     * @param array<int> $pvaIds
     * @return array<int, array{
     *   on_hand: float,
     *   reserved: float,
     *   incoming: float,
     *   atp: float,
     *   warehouses: array<int, array{
     *     warehouse_id: int,
     *     warehouse_title: string,
     *     on_hand: float,
     *     reserved: float,
     *     incoming: float,
     *     atp: float
     *   }>
     * }>
     */
    public function forPvas(array $pvaIds, int $accountId, ?int $warehouseId = null): array
    {
        $pvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds), fn (int $id) => $id > 0)));
        if ($pvaIds === []) {
            return [];
        }

        // 1. Build root-warehouse hierarchy map for the account
        $allWarehouses = DB::table('warehouses')
            ->where('account_id', $accountId)
            ->whereNull('deleted_at')
            ->get(['id', 'title', 'warehouse_id', 'warehouse_type_id', 'warehouse_nature_id'])
            ->keyBy('id');

        $rootMap = [];       // any warehouse_id => root warehouse_id (type 1)
        $rootTitles = [];    // root warehouse_id => title
        $quarantineIds = []; // warehouse_nature_id = 2

        foreach ($allWarehouses as $w) {
            $wid = (int) $w->id;
            if ((int) ($w->warehouse_nature_id ?? 1) === 2) {
                $quarantineIds[$wid] = true;
            }
            if ((int) $w->warehouse_type_id === 1) {
                $rootTitles[$wid] = (string) $w->title;
            }
        }

        $resolveRoot = function (int $wid) use ($allWarehouses): ?int {
            $visited = [];
            $cur = $wid;
            while (isset($allWarehouses[$cur]) && !isset($visited[$cur])) {
                $visited[$cur] = true;
                $node = $allWarehouses[$cur];
                if ((int) $node->warehouse_type_id === 1) {
                    return (int) $node->id;
                }
                if ($node->warehouse_id === null) {
                    return (int) $node->id;
                }
                $cur = (int) $node->warehouse_id;
            }

            return null;
        };

        foreach ($allWarehouses as $w) {
            $wid = (int) $w->id;
            $rootId = $resolveRoot($wid);
            if ($rootId !== null) {
                $rootMap[$wid] = $rootId;
                if (!isset($rootTitles[$rootId]) && isset($allWarehouses[$rootId])) {
                    $rootTitles[$rootId] = (string) $allWarehouses[$rootId]->title;
                }
            }
        }

        $targetRootId = null;
        if ($warehouseId !== null && $warehouseId > 0) {
            $targetRootId = $rootMap[$warehouseId] ?? $warehouseId;
        }

        // 2. Initialize buckets
        $perPva = [];
        foreach ($pvaIds as $pid) {
            $perPva[$pid] = [
                'on_hand_total' => 0.0,
                'reserved_total' => 0.0,
                'incoming_total' => 0.0,
                'by_root' => [],
            ];
        }

        $ensureRootBucket = function (int $pvaId, int $rootId) use (&$perPva, $rootTitles): void {
            if (!isset($perPva[$pvaId]['by_root'][$rootId])) {
                $perPva[$pvaId]['by_root'][$rootId] = [
                    'warehouse_id' => $rootId,
                    'warehouse_title' => $rootTitles[$rootId] ?? ('Warehouse #' . $rootId),
                    'on_hand' => 0.0,
                    'reserved' => 0.0,
                    'incoming' => 0.0,
                ];
            }
        };

        // 3. On Hand (sellable active warehouses, excluding quarantine nature 2)
        $onHandRows = DB::table('warehouse_pva as wp')
            ->join('warehouses as w', 'w.id', '=', 'wp.warehouse_id')
            ->whereIn('wp.product_variation_attribute_id', $pvaIds)
            ->where('w.account_id', $accountId)
            ->whereNull('w.deleted_at')
            ->where('wp.statut', 1)
            ->whereRaw('COALESCE(w.warehouse_nature_id, 1) != 2')
            ->groupBy('wp.product_variation_attribute_id', 'wp.warehouse_id')
            ->selectRaw('wp.product_variation_attribute_id as pva_id, wp.warehouse_id, COALESCE(SUM(wp.quantity), 0) as qty')
            ->get();

        foreach ($onHandRows as $row) {
            $pvaId = (int) $row->pva_id;
            $whId = (int) $row->warehouse_id;
            if (isset($quarantineIds[$whId])) {
                continue;
            }
            $rootId = $rootMap[$whId] ?? $whId;
            $qty = (float) $row->qty;

            $ensureRootBucket($pvaId, $rootId);
            $perPva[$pvaId]['by_root'][$rootId]['on_hand'] += $qty;
            $perPva[$pvaId]['on_hand_total'] += $qty;
        }

        // 4. Reserved (unpicked sale orders in status 4/5, excluding cancelled/out-of-stock lines 2/3/8)
        $reservedRows = DB::table('order_pva as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->whereIn('op.product_variation_attribute_id', $pvaIds)
            ->where('o.account_id', $accountId)
            ->whereNull('o.deleted_at')
            ->whereNull('op.deleted_at')
            ->whereRaw("COALESCE(o.type, 'sale') != 'return'")
            ->whereNull('o.pickup_id')
            ->whereNull('o.shipment_id')
            ->whereIn('o.order_status_id', [4, 5])
            ->where(function ($q) {
                $q->whereNull('op.order_status_id')
                    ->orWhereNotIn('op.order_status_id', [2, 3, 8]);
            })
            ->groupBy('op.product_variation_attribute_id', 'o.warehouse_id')
            ->selectRaw('op.product_variation_attribute_id as pva_id, o.warehouse_id, COALESCE(SUM(op.quantity), 0) as qty')
            ->get();

        foreach ($reservedRows as $row) {
            $pvaId = (int) $row->pva_id;
            $qty = (float) $row->qty;
            $perPva[$pvaId]['reserved_total'] += $qty;

            if ($row->warehouse_id !== null && (int) $row->warehouse_id > 0) {
                $rootId = $rootMap[(int) $row->warehouse_id] ?? (int) $row->warehouse_id;
                $ensureRootBucket($pvaId, $rootId);
                $perPva[$pvaId]['by_root'][$rootId]['reserved'] += $qty;
            }
        }

        // 5. Incoming (open supplier order lines remaining to receive)
        $incomingRows = DB::table('supplier_order_pva as sop')
            ->join('supplier_orders as so', 'so.id', '=', 'sop.supplier_order_id')
            ->join('suppliers as s', 's.id', '=', 'so.supplier_id')
            ->whereIn('sop.product_variation_attribute_id', $pvaIds)
            ->whereNull('sop.supplier_receipt_id')
            ->whereNull('sop.deleted_at')
            ->whereNull('so.deleted_at')
            ->where('s.account_id', $accountId)
            ->whereIn('so.statut', [1, 2])
            ->groupBy('sop.product_variation_attribute_id', 'so.warehouse_id')
            ->selectRaw('sop.product_variation_attribute_id as pva_id, so.warehouse_id, COALESCE(SUM(GREATEST(0, sop.quantity - COALESCE(sop.received_quantity, 0) - COALESCE(sop.cancelled_quantity, 0))), 0) as qty')
            ->get();

        foreach ($incomingRows as $row) {
            $pvaId = (int) $row->pva_id;
            $qty = (float) $row->qty;
            $perPva[$pvaId]['incoming_total'] += $qty;

            if ($row->warehouse_id !== null && (int) $row->warehouse_id > 0) {
                $rootId = $rootMap[(int) $row->warehouse_id] ?? (int) $row->warehouse_id;
                $ensureRootBucket($pvaId, $rootId);
                $perPva[$pvaId]['by_root'][$rootId]['incoming'] += $qty;
            }
        }

        // 5b. Incoming (in-transit warehouse transfers to destination root warehouse)
        if (
            Schema::hasColumn('mouvements', 'transfer_status')
            && Schema::hasColumn('mouvements', 'account_id')
            && Schema::hasColumn('mouvements', 'source_stock_applied')
            && Schema::hasColumn('mouvements', 'destination_stock_applied')
        ) {
            $transferIncomingRows = DB::table('mouvement_pva as mp')
                ->join('mouvements as m', 'm.id', '=', 'mp.mouvement_id')
                ->whereIn('mp.product_variation_attribute_id', $pvaIds)
                ->where('m.account_id', $accountId)
                ->whereNull('m.deleted_at')
                ->whereNull('mp.deleted_at')
                ->whereIn('m.mouvement_type_id', [1, 4])
                ->where('m.transfer_status', 'in_transit')
                ->where('m.source_stock_applied', 1)
                ->where('m.destination_stock_applied', 0)
                ->where('mp.statut', 1)
                ->whereNotNull('m.to_warehouse')
                ->groupBy('mp.product_variation_attribute_id', 'm.to_warehouse')
                ->selectRaw('mp.product_variation_attribute_id as pva_id, m.to_warehouse, COALESCE(SUM(mp.quantity), 0) as qty')
                ->get();

            foreach ($transferIncomingRows as $row) {
                $pvaId = (int) $row->pva_id;
                $qty = (float) $row->qty;
                if ($qty <= 0) {
                    continue;
                }
                $perPva[$pvaId]['incoming_total'] += $qty;

                $rootId = $rootMap[(int) $row->to_warehouse] ?? (int) $row->to_warehouse;
                $ensureRootBucket($pvaId, $rootId);
                $perPva[$pvaId]['by_root'][$rootId]['incoming'] += $qty;
            }
        }

        // 6. Shape output
        $result = [];
        foreach ($pvaIds as $pvaId) {
            $bucket = $perPva[$pvaId];
            $warehouses = [];
            ksort($bucket['by_root']);
            foreach ($bucket['by_root'] as $rootData) {
                $whOnHand = (float) $rootData['on_hand'];
                $whReserved = (float) $rootData['reserved'];
                $whIncoming = (float) $rootData['incoming'];
                $warehouses[] = [
                    'warehouse_id' => (int) $rootData['warehouse_id'],
                    'warehouse_title' => (string) $rootData['warehouse_title'],
                    'on_hand' => $whOnHand,
                    'reserved' => $whReserved,
                    'incoming' => $whIncoming,
                    'atp' => $whOnHand - $whReserved,
                ];
            }

            if ($targetRootId !== null) {
                $rootEntry = $bucket['by_root'][$targetRootId] ?? null;
                $onHand = (float) ($rootEntry['on_hand'] ?? 0.0);
                $reserved = (float) ($rootEntry['reserved'] ?? 0.0);
                $incoming = (float) ($rootEntry['incoming'] ?? 0.0);
            } else {
                $onHand = (float) $bucket['on_hand_total'];
                $reserved = (float) $bucket['reserved_total'];
                $incoming = (float) $bucket['incoming_total'];
            }

            $result[$pvaId] = [
                'on_hand' => $onHand,
                'reserved' => $reserved,
                'incoming' => $incoming,
                'atp' => $onHand - $reserved,
                'warehouses' => $warehouses,
            ];
        }

        return $result;
    }
}

<?php

namespace App\Services;

use App\Models\ProductVariationAttribute;
use App\Models\SupplierReceipt;
use Illuminate\Support\Facades\DB;

/**
 * Moving Weighted Average Cost (WAC) engine and shared unit-cost SQL helper.
 */
class InventoryCostService
{
    /**
     * Lock and capture current sellable on-hand stock per PVA across the account's
     * non-quarantine warehouses strictly BEFORE receipt stock increment runs.
     *
     * @param array<int> $pvaIds
     * @return array<int, float>
     */
    public function capturePriorSellableOnHand(int $accountId, array $pvaIds): array
    {
        $pvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds), fn (int $id) => $id > 0)));
        if ($pvaIds === []) {
            return [];
        }
        sort($pvaIds);

        $rows = DB::table('warehouse_pva as wp')
            ->join('warehouses as w', 'w.id', '=', 'wp.warehouse_id')
            ->whereIn('wp.product_variation_attribute_id', $pvaIds)
            ->where('w.account_id', $accountId)
            ->whereNull('w.deleted_at')
            ->whereRaw('COALESCE(w.warehouse_nature_id, 1) != 2')
            ->orderBy('wp.warehouse_id', 'asc')
            ->orderBy('wp.product_variation_attribute_id', 'asc')
            ->select('wp.id', 'wp.product_variation_attribute_id', 'wp.quantity')
            ->lockForUpdate()
            ->get();

        $totals = [];
        foreach ($pvaIds as $pvaId) {
            $totals[$pvaId] = 0.0;
        }
        foreach ($rows as $row) {
            $pid = (int) $row->product_variation_attribute_id;
            $totals[$pid] = ($totals[$pid] ?? 0.0) + (float) $row->quantity;
        }

        return $totals;
    }

    /**
     * Apply moving WAC from a validated SupplierReceipt using the locked pre-receipt
     * sellable on-hand balances captured before stock increment.
     *
     * @param array<int, float> $priorOnHandByPva
     */
    public function applyReceiptWac(SupplierReceipt $receipt, array $priorOnHandByPva): void
    {
        $lines = DB::table('supplier_order_pva')
            ->where('supplier_receipt_id', $receipt->id)
            ->whereNull('supplier_order_id')
            ->whereNull('deleted_at')
            ->orderBy('product_variation_attribute_id', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        if ($lines->isEmpty()) {
            return;
        }

        $pvaIds = $lines->pluck('product_variation_attribute_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $pvas = ProductVariationAttribute::whereIn('id', $pvaIds)
            ->with('product:id,cost_price')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($lines as $line) {
            $pvaId = (int) $line->product_variation_attribute_id;
            $qty = (float) $line->quantity;
            $price = (float) $line->price;

            if ($qty <= 0 || $price <= 0) {
                continue;
            }

            /** @var ProductVariationAttribute|null $pva */
            $pva = $pvas->get($pvaId);
            if (!$pva) {
                continue;
            }

            $priorQty = max(0.0, (float) ($priorOnHandByPva[$pvaId] ?? 0.0));
            $priorWac = (float) ($pva->wac_cost ?? 0) > 0
                ? (float) $pva->wac_cost
                : (float) ($pva->product?->cost_price ?? 0);

            if ($priorQty > 0 && $priorWac > 0) {
                $newWac = (($priorQty * $priorWac) + ($qty * $price)) / ($priorQty + $qty);
            } else {
                $newWac = $price;
            }

            $roundedWac = round($newWac, 4);
            $roundedPrice = round($price, 4);
            $roundedPriorWac = $priorWac > 0 ? round($priorWac, 4) : null;

            $pva->wac_cost = $roundedWac;
            $pva->last_receipt_cost = $roundedPrice;
            $pva->save();

            DB::table('supplier_order_pva')
                ->where('id', $line->id)
                ->update([
                    'wac_before' => $roundedPriorWac,
                    'wac_after' => $roundedWac,
                    'stock_before_wac' => round($priorQty, 2),
                ]);

            $priorOnHandByPva[$pvaId] = $priorQty + $qty;
        }
    }

    /**
     * Recompute a PVA's moving WAC chronologically from all remaining validated receipt lines.
     * Clears WAC audit columns on non-validated receipt lines for that PVA.
     */
    public function recalculatePvaWac(int $pvaId): void
    {
        if ($pvaId <= 0) {
            return;
        }

        $pva = ProductVariationAttribute::where('id', $pvaId)->lockForUpdate()->first();
        if (!$pva) {
            return;
        }

        // Clear WAC metadata on non-validated (draft/deleted) receipt lines for this PVA
        $nonValidatedIds = DB::table('supplier_order_pva as sop')
            ->leftJoin('supplier_receipts as sr', 'sr.id', '=', 'sop.supplier_receipt_id')
            ->where('sop.product_variation_attribute_id', $pvaId)
            ->whereNotNull('sop.supplier_receipt_id')
            ->whereNull('sop.supplier_order_id')
            ->where(function ($q) {
                $q->whereNull('sr.id')
                    ->orWhereNotNull('sr.deleted_at')
                    ->orWhere('sr.statut', '<', SupplierReceipt::STATUS_VALIDATED)
                    ->orWhereNotNull('sop.deleted_at');
            })
            ->pluck('sop.id')
            ->all();

        if ($nonValidatedIds !== []) {
            DB::table('supplier_order_pva')
                ->whereIn('id', $nonValidatedIds)
                ->update([
                    'wac_before' => null,
                    'wac_after' => null,
                    'stock_before_wac' => null,
                ]);
        }

        // Replay all remaining validated receipt lines chronologically
        $lines = DB::table('supplier_order_pva as sop')
            ->join('supplier_receipts as sr', 'sr.id', '=', 'sop.supplier_receipt_id')
            ->where('sop.product_variation_attribute_id', $pvaId)
            ->whereNull('sop.supplier_order_id')
            ->whereNull('sop.deleted_at')
            ->whereNull('sr.deleted_at')
            ->where('sr.statut', '>=', SupplierReceipt::STATUS_VALIDATED)
            ->where('sop.price', '>', 0)
            ->where('sop.quantity', '>', 0)
            ->orderBy('sr.created_at', 'asc')
            ->orderBy('sr.id', 'asc')
            ->orderBy('sop.id', 'asc')
            ->select('sop.id', 'sop.quantity', 'sop.price')
            ->lockForUpdate()
            ->get();

        if ($lines->isEmpty()) {
            $pva->update([
                'wac_cost' => null,
                'last_receipt_cost' => null,
            ]);

            return;
        }

        $cumQty = 0.0;
        $cumWac = 0.0;
        $lastPrice = 0.0;

        foreach ($lines as $line) {
            $qty = (float) $line->quantity;
            $price = (float) $line->price;
            $wacBefore = $cumWac > 0 ? round($cumWac, 4) : null;

            if ($cumQty > 0 && $cumWac > 0) {
                $newWac = (($cumQty * $cumWac) + ($qty * $price)) / ($cumQty + $qty);
            } else {
                $newWac = $price;
            }

            $roundedWac = round($newWac, 4);
            DB::table('supplier_order_pva')
                ->where('id', $line->id)
                ->update([
                    'wac_before' => $wacBefore,
                    'wac_after' => $roundedWac,
                    'stock_before_wac' => round($cumQty, 2),
                ]);

            $cumQty += $qty;
            $cumWac = $newWac;
            $lastPrice = $price;
        }

        $pva->update([
            'wac_cost' => round($cumWac, 4),
            'last_receipt_cost' => round($lastPrice, 4),
        ]);
    }

    /**
     * Tenant-scoped SQL expression resolving effective unit cost for a variation:
     * WAC -> product.cost_price -> AVG(supplier_pva.price) for account.
     */
    public static function unitCostSql(int $accountId, string $pvaAlias = 'pva', string $productAlias = 'p'): string
    {
        $acctId = (int) $accountId;

        return "COALESCE(NULLIF({$pvaAlias}.wac_cost, 0), NULLIF({$productAlias}.cost_price, 0), (SELECT AVG(sp.price) FROM supplier_pva sp JOIN suppliers s ON s.id = sp.supplier_id WHERE sp.product_variation_attribute_id = {$pvaAlias}.id AND s.account_id = {$acctId} AND s.deleted_at IS NULL AND sp.statut = 1 AND sp.price > 0))";
    }
}

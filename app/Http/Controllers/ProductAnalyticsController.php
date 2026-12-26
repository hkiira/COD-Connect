<?php

namespace App\Http\Controllers;

use App\Models\MouvementType;
use App\Models\Pickup;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\Shipment;
use App\Models\SupplierReceipt;
use App\Support\DeliveryMetrics;
use App\Support\ProductOwnership;
use App\Support\DateRangeNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductAnalyticsController extends Controller
{
    private const VARIATION_LABEL_SQL = "(SELECT GROUP_CONCAT(CONCAT(ta.title, ': ', a.title) ORDER BY ta.title SEPARATOR ' · ')
        FROM variation_attributes va
        JOIN attributes a ON a.id = va.attribute_id
        JOIN type_attributes ta ON ta.id = a.types_attribute_id
        WHERE va.variation_attribute_id = pva.variation_attribute_id)";

    private function accountId(): int
    {
        return (int) getAccountUser()->account_id;
    }

    /**
     * Get unified stock movement history for a specific product and all its variations.
     */
    public function movements(Request $request, $id): JsonResponse
    {
        if (! ProductOwnership::owns($id)) {
            return response()->json(['statut' => 0, 'message' => 'Produit non trouvé pour ce compte'], 404);
        }

        $accountId = $this->accountId();
        $label = self::VARIATION_LABEL_SQL;

        $pvaQuery = ProductVariationAttribute::where('product_id', $id)->whereNull('deleted_at');
        if ($request->filled('pva_id')) {
            $pvaQuery->where('id', (int) $request->input('pva_id'));
        }
        $pvaIds = $pvaQuery->pluck('id')->toArray();

        if (empty($pvaIds)) {
            return response()->json([
                'statut' => 1,
                'data' => [
                    'summary' => ['total_in' => 0, 'total_out' => 0, 'total_transferred' => 0, 'net_quantity' => 0, 'total_records' => 0],
                    'items' => [],
                ],
            ]);
        }

        // 1. Fetch Movements from mouvement_pva (only active applied movements with statut = 1)
        $mvtQuery = DB::table('mouvement_pva as mp')
            ->join('mouvements as m', 'm.id', '=', 'mp.mouvement_id')
            ->join('product_variation_attribute as pva', 'pva.id', '=', 'mp.product_variation_attribute_id')
            ->leftJoin('mouvement_types as mt', 'mt.id', '=', 'm.mouvement_type_id')
            ->leftJoin('warehouses as fw', 'fw.id', '=', 'm.from_warehouse')
            ->leftJoin('warehouses as tw', 'tw.id', '=', 'm.to_warehouse')
            ->leftJoin('account_user as au', 'au.id', '=', 'mp.account_user_id')
            ->leftJoin('users as u', 'u.id', '=', 'au.user_id')
            ->whereIn('mp.product_variation_attribute_id', $pvaIds)
            ->where('m.statut', 1)
            ->where('mp.statut', 1)
            ->where(function ($q) {
                $q->whereNull('m.mouvement_type_id')
                    ->orWhere('m.mouvement_type_id', '!=', MouvementType::ADJUSTMENT);
            })
            ->when(Schema::hasColumn('mouvements', 'transfer_status'), function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNull('m.transfer_status')
                        ->orWhere('m.transfer_status', 'received');
                });
            })
            ->whereNull('mp.deleted_at')
            ->whereNull('m.deleted_at');

        [$dateFrom, $dateTo] = DateRangeNormalizer::normalize(
            $request->input('date_from'),
            $request->input('date_to'),
            'date_from',
            'date_to',
        );
        if ($dateFrom) {
            $mvtQuery->where('m.created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $mvtQuery->where('m.created_at', '<=', $dateTo);
        }
        if ($request->filled('warehouse_id')) {
            $whId = (int) $request->input('warehouse_id');
            $mvtQuery->where(function ($q) use ($whId) {
                $q->where('m.from_warehouse', $whId)->orWhere('m.to_warehouse', $whId);
            });
        }

        $rawMouvements = $mvtQuery->selectRaw("
            mp.id as mp_id,
            m.id as mouvement_id,
            m.code as mouvement_code,
            m.created_at,
            mt.id as type_id,
            mt.title as type_title,
            m.from_warehouse as from_warehouse_id,
            fw.title as from_warehouse_title,
            m.to_warehouse as to_warehouse_id,
            tw.title as to_warehouse_title,
            pva.id as pva_id,
            pva.code as pva_code,
            $label as variation,
            mp.quantity,
            u.name as user_name
        ")
            ->orderByDesc('m.created_at')
            ->limit(500)
            ->get();

        $movementIds = $rawMouvements->pluck('mouvement_id')->unique()->filter()->values()->toArray();

        // Documents linking
        $pickups = !empty($movementIds)
            ? Pickup::with('carrier:id,title')->whereIn('mouvement_id', $movementIds)->get()->keyBy('mouvement_id')
            : collect();

        $receipts = !empty($movementIds)
            ? SupplierReceipt::with([
                'supplier:id,title',
                'supplierOrderPvas.orderAllocations.orderLine.supplierOrder:id,code',
            ])->whereIn('mouvement_id', $movementIds)->get()->keyBy('mouvement_id')
            : collect();

        $shipments = !empty($movementIds)
            ? Shipment::with('carrier:id,title')->whereIn('mouvement_id', $movementIds)->get()->keyBy('mouvement_id')
            : collect();

        $mouvementItems = $rawMouvements->map(function ($row) use ($pickups, $receipts, $shipments) {
            $pickup = $pickups->get($row->mouvement_id);
            $receipt = $receipts->get($row->mouvement_id);
            $shipment = $shipments->get($row->mouvement_id);

            $type = 'mouvement';
            $typeLabel = $row->type_title ?: 'Mouvement de stock';
            $direction = 'neutral';
            $refCode = $row->mouvement_code;
            $entityName = null;
            $notes = null;
            $qty = (float) $row->quantity;

            if ($receipt) {
                $type = 'receipt';
                $typeLabel = 'Réception Fournisseur';
                $direction = 'in';
                $refCode = $receipt->code ?: $row->mouvement_code;
                $entityName = $receipt->supplier?->title;

                $pvaLine = $receipt->supplierOrderPvas->firstWhere('product_variation_attribute_id', $row->pva_id);
                if ($pvaLine) {
                    $orderCodes = $pvaLine->orderAllocations
                        ->map(fn ($a) => $a->orderLine?->supplierOrder?->code)
                        ->filter()
                        ->unique()
                        ->values()
                        ->toArray();
                    $horsCmd = (float) ($pvaLine->hors_commande_quantity ?? 0);
                    $parts = [];
                    if (!empty($orderCodes)) {
                        $parts[] = 'Cmd: ' . implode(', ', $orderCodes);
                    }
                    if ($horsCmd > 0) {
                        $parts[] = "+{$horsCmd} Hors cmd";
                    }
                    if (!empty($parts)) {
                        $notes = implode(' · ', $parts);
                    }
                }
            } elseif ($pickup) {
                $type = 'pickup';
                $typeLabel = 'Bon de Ramassage';
                $direction = 'out';
                $refCode = $pickup->code ?: $row->mouvement_code;
                $entityName = $pickup->carrier?->title;
                $qty = -abs($qty);
            } elseif ($shipment) {
                $isReturn = str_contains(strtolower($shipment->code ?? ''), 'ret') || $row->to_warehouse_id !== null;
                $type = $isReturn ? 'return' : 'shipment';
                $typeLabel = $isReturn ? 'Retour Transporteur' : 'Expédition Colis';
                $direction = $isReturn ? 'in' : 'out';
                $refCode = $shipment->code ?: $row->mouvement_code;
                $entityName = $shipment->carrier?->title;
                if (! $isReturn) {
                    $qty = -abs($qty);
                }
            } else {
                if ($row->to_warehouse_id && ! $row->from_warehouse_id) {
                    $direction = 'in';
                    $typeLabel = 'Entrée de stock';
                } elseif ($row->from_warehouse_id && ! $row->to_warehouse_id) {
                    $direction = 'out';
                    $typeLabel = 'Sortie de stock';
                    $qty = -abs($qty);
                } elseif ($row->from_warehouse_id && $row->to_warehouse_id) {
                    $type = 'transfer';
                    $typeLabel = 'Transfert Inter-entrepôts';
                    $direction = 'transfer';
                }
            }

            return [
                'id' => "mvt-{$row->mp_id}",
                'date' => $row->created_at,
                'type' => $type,
                'type_label' => $typeLabel,
                'direction' => $direction,
                'quantity' => $qty,
                'variation' => $row->variation ?: ($row->pva_code ?: 'Standard'),
                'pva_id' => $row->pva_id,
                'from_warehouse' => $row->from_warehouse_title ?: '—',
                'to_warehouse' => $row->to_warehouse_title ?: '—',
                'reference' => $refCode,
                'entity' => $entityName ?: '—',
                'user' => $row->user_name ?: 'Système',
                'notes' => $notes,
            ];
        });

        // 2. Fetch Adjustments from stock_adjustments
        $adjQuery = DB::table('stock_adjustments as sa')
            ->join('product_variation_attribute as pva', 'pva.id', '=', 'sa.product_variation_attribute_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'sa.warehouse_id')
            ->leftJoin('account_user as au', 'au.id', '=', 'sa.account_user_id')
            ->leftJoin('users as u', 'u.id', '=', 'au.user_id')
            ->whereIn('sa.product_variation_attribute_id', $pvaIds)
            ->where('sa.account_id', $accountId);

        [$dateFrom, $dateTo] = DateRangeNormalizer::normalize(
            $request->input('date_from'),
            $request->input('date_to'),
            'date_from',
            'date_to',
        );
        if ($dateFrom) {
            $adjQuery->where('sa.created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $adjQuery->where('sa.created_at', '<=', $dateTo);
        }
        if ($request->filled('warehouse_id')) {
            $adjQuery->where('sa.warehouse_id', (int) $request->input('warehouse_id'));
        }

        $hasEventType = Schema::hasColumn('stock_adjustments', 'event_type');
        $eventTypeSelect = $hasEventType ? 'sa.event_type,' : "'adjustment' as event_type,";

        $rawAdjustments = $adjQuery->selectRaw("
            sa.id,
            sa.created_at,
            sa.warehouse_id,
            w.title as warehouse_title,
            sa.product_variation_attribute_id as pva_id,
            pva.code as pva_code,
            $label as variation,
            sa.old_quantity,
            sa.new_quantity,
            (sa.new_quantity - sa.old_quantity) as quantity_diff,
            sa.reason,
            $eventTypeSelect
            u.name as user_name
        ")
            ->orderByDesc('sa.created_at')
            ->limit(200)
            ->get();

        $adjustmentItems = $rawAdjustments->map(function ($row) {
            $diff = (float) $row->quantity_diff;
            $eventType = (string) ($row->event_type ?? 'adjustment');
            $typeLabel = match ($eventType) {
                'negative_stock_override' => 'Forçage stock négatif',
                'cycle_count' => 'Inventaire tournant',
                'transfer_shortage' => 'Écart de transfert',
                default => "Ajustement d'inventaire",
            };

            return [
                'id' => "adj-{$row->id}",
                'date' => $row->created_at,
                'type' => 'adjustment',
                'event_type' => $eventType,
                'type_label' => $typeLabel,
                'direction' => $diff >= 0 ? 'in' : 'out',
                'quantity' => $diff,
                'variation' => $row->variation ?: ($row->pva_code ?: 'Standard'),
                'pva_id' => $row->pva_id,
                'from_warehouse' => $diff < 0 ? ($row->warehouse_title ?: 'Entrepôt') : '—',
                'to_warehouse' => $diff >= 0 ? ($row->warehouse_title ?: 'Entrepôt') : '—',
                'reference' => "AJUST-{$row->id}",
                'entity' => "Régul : {$row->old_quantity} ➔ {$row->new_quantity}",
                'user' => $row->user_name ?: 'Système',
                'notes' => $row->reason,
            ];
        });

        // Merge & Sort Chronologically DESC
        $all = $mouvementItems->concat($adjustmentItems)->sortByDesc('date')->values();

        // Optional type filter
        if ($request->filled('type') && $request->input('type') !== 'all') {
            $filterType = $request->input('type');
            $all = $all->filter(fn ($item) => $item['type'] === $filterType)->values();
        }

        $totalIn = $all->where('direction', 'in')->sum('quantity');
        $totalOut = abs($all->where('direction', 'out')->sum('quantity'));
        $totalTransferred = $all->where('direction', 'transfer')->sum(fn ($item) => abs((float) $item['quantity']));

        return response()->json([
            'statut' => 1,
            'data' => [
                'summary' => [
                    'total_in' => round($totalIn, 2),
                    'total_out' => round($totalOut, 2),
                    'total_transferred' => round($totalTransferred, 2),
                    'net_quantity' => round($totalIn - $totalOut, 2),
                    'total_records' => $all->count(),
                ],
                'items' => $all->take(250)->all(),
            ],
        ]);
    }

    /**
     * Get sales & operational performance metrics for a specific product.
     */
    public function performance(Request $request, $id): JsonResponse
    {
        if (! ProductOwnership::owns($id)) {
            return response()->json(['statut' => 0, 'message' => 'Produit non trouvé pour ce compte'], 404);
        }

        $accountId = $this->accountId();
        $label = self::VARIATION_LABEL_SQL;

        $product = Product::find($id);
        $pvaIds = ProductVariationAttribute::where('product_id', $id)->whereNull('deleted_at')->pluck('id')->toArray();

        if (empty($pvaIds)) {
            return response()->json([
                'statut' => 1,
                'data' => [
                    'kpis' => [
                        'total_orders' => 0,
                        'total_units_sold' => 0,
                        'delivered_orders' => 0,
                        'delivered_units' => 0,
                        'returned_orders' => 0,
                        'returned_units' => 0,
                        'cancelled_orders' => 0,
                        'out_of_stock_orders' => 0,
                        'in_transit_orders' => 0,
                        'in_trouble_orders' => 0,
                        'total_revenue' => 0,
                        'avg_unit_cost' => null,
                        'total_cogs' => 0,
                        'cost_coverage_pct' => null,
                        'uncosted_revenue' => 0,
                        'gross_margin' => null,
                        'gross_margin_pct' => null,
                        'delivery_fees' => 0,
                        'return_fees' => 0,
                        'cod_fee_drag' => 0,
                        'cod_net_margin' => null,
                        'cod_net_margin_pct' => null,
                        'delivery_rate' => null,
                        'return_rate' => null,
                        'current_real_stock' => 0,
                        'daily_velocity' => 0,
                        'days_of_cover' => null,
                    ],
                    'timeline' => [],
                    'variations' => [],
                ],
            ]);
        }

        [$dateFrom, $dateTo] = DateRangeNormalizer::normalize(
            $request->input('date_from'),
            $request->input('date_to'),
            'date_from',
            'date_to',
        );
        $isCustomRange = $dateFrom || $dateTo;

        // Period filter (default 30 days if not custom range)
        $period = $request->input('period', '30');
        $days = is_numeric($period) && (int) $period > 0 ? (int) $period : 30;
        $startDate = $period === 'all' ? null : DateRangeNormalizer::today()->subDays($days - 1)->utc();

        // 1. Base Orders Query
        $ordersQuery = DB::table('order_pva as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->whereIn('op.product_variation_attribute_id', $pvaIds)
            ->where('o.account_id', $accountId)
            ->whereNull('op.deleted_at')
            ->whereNull('o.deleted_at');

        if ($dateFrom) {
            $ordersQuery->where('o.created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $ordersQuery->where('o.created_at', '<=', $dateTo);
        }
        if (!$isCustomRange && $startDate) {
            $ordersQuery->where('o.created_at', '>=', $startDate);
        }

        $kpisRaw = (clone $ordersQuery)->selectRaw("
            COUNT(DISTINCT o.id) as total_orders,
            COALESCE(SUM(CASE WHEN o.type = 'sale' AND o.order_status_id IN (4, 5, 6, 7, 9, 10) AND op.order_status_id NOT IN (2, 3) THEN op.quantity ELSE 0 END), 0) as total_units_sold,
            COUNT(DISTINCT CASE WHEN o.order_status_id IN (7, 10) THEN o.id END) as delivered_orders,
            COALESCE(SUM(CASE WHEN o.order_status_id IN (7, 10) THEN op.quantity ELSE 0 END), 0) as delivered_units,
            COUNT(DISTINCT CASE WHEN o.order_status_id = 11 THEN o.id END) as returned_orders,
            COALESCE(SUM(CASE WHEN o.order_status_id = 11 THEN op.quantity ELSE 0 END), 0) as returned_units,
            COUNT(DISTINCT CASE WHEN o.order_status_id IN (2, 8) THEN o.id END) as cancelled_orders,
            COUNT(DISTINCT CASE WHEN o.order_status_id = 3 THEN o.id END) as out_of_stock_orders,
            COUNT(DISTINCT CASE WHEN o.order_status_id IN (4, 5, 6) THEN o.id END) as in_transit_orders,
            COUNT(DISTINCT CASE WHEN o.order_status_id = 9 THEN o.id END) as in_trouble_orders,
            COALESCE(SUM(CASE WHEN o.order_status_id IN (7, 10) THEN op.price * op.quantity ELSE 0 END), 0) as total_revenue
        ")->first();

        // Current real stock across all warehouses for this product
        $currentRealStock = (float) DB::table('warehouse_pva')
            ->whereIn('product_variation_attribute_id', $pvaIds)
            ->sum('quantity');

        $totalOrders = (int) ($kpisRaw->total_orders ?? 0);
        $deliveredOrders = (int) ($kpisRaw->delivered_orders ?? 0);
        $returnedOrders = (int) ($kpisRaw->returned_orders ?? 0);
        $cancelledOrders = (int) ($kpisRaw->cancelled_orders ?? 0);
        $deliveredUnits = (float) ($kpisRaw->delivered_units ?? 0);
        $totalUnitsSold = (float) ($kpisRaw->total_units_sold ?? 0);

        // Delivery and return rates strictly use resolved outcomes (delivered + returned)
        $deliveryRate = DeliveryMetrics::deliveryRate($deliveredOrders, $returnedOrders);
        $returnRate = DeliveryMetrics::returnRate($deliveredOrders, $returnedOrders);

        if ($isCustomRange) {
            $calcDays = max(1, $dateFrom && $dateTo ? DateRangeNormalizer::days($dateFrom, $dateTo) : 1);
        } else {
            $calcDays = $startDate ? $days : max(1, ($product->created_at ?: now())->diffInDays(now()));
        }
        $dailyVelocity = round($totalUnitsSold / max(1, $calcDays), 2);
        $daysOfCover = $dailyVelocity > 0 && $currentRealStock > 0 ? round($currentRealStock / $dailyVelocity, 1) : null;

        // 2. Timeline for Chart (grouped by date)
        $localTime = DateRangeNormalizer::localSql('o.created_at', $isCustomRange ? $dateFrom : $startDate, $dateTo);
        $timelineRaw = (clone $ordersQuery)->selectRaw("
            DATE($localTime) as date,
            COUNT(DISTINCT o.id) as orders,
            COUNT(DISTINCT CASE WHEN o.order_status_id IN (7, 10) THEN o.id END) as delivered,
            COUNT(DISTINCT CASE WHEN o.order_status_id = 11 THEN o.id END) as returned,
            COALESCE(SUM(CASE WHEN o.order_status_id IN (7, 10) THEN op.price * op.quantity ELSE 0 END), 0) as revenue
        ")
            ->groupBy('date')
            ->orderBy('date', 'ASC')
            ->get();

        $timeline = $timelineRaw->map(fn ($r) => [
            'date' => $r->date,
            'orders' => (int) $r->orders,
            'delivered' => (int) $r->delivered,
            'returned' => (int) $r->returned,
            'revenue' => round((float) $r->revenue, 2),
        ])->all();

        // 3. Breakdown by Variation (including moving WAC & tenant-scoped supplier cost fallback)
        $hasWacCol = Schema::hasColumn('product_variation_attribute', 'wac_cost');
        $hasLastReceiptCol = Schema::hasColumn('product_variation_attribute', 'last_receipt_cost');
        $wacSelect = $hasWacCol ? 'pva.wac_cost,' : 'NULL as wac_cost,';
        $lastReceiptSelect = $hasLastReceiptCol ? 'pva.last_receipt_cost,' : 'NULL as last_receipt_cost,';

        $variationStatsRaw = DB::table('product_variation_attribute as pva')
            ->where('pva.product_id', $id)
            ->whereNull('pva.deleted_at')
            ->leftJoin('warehouse_pva as wp', 'wp.product_variation_attribute_id', '=', 'pva.id')
            ->groupBy('pva.id', 'pva.code', 'pva.variation_attribute_id')
            ->when($hasWacCol, fn ($q) => $q->groupBy('pva.wac_cost'))
            ->when($hasLastReceiptCol, fn ($q) => $q->groupBy('pva.last_receipt_cost'))
            ->selectRaw("
                pva.id as pva_id,
                pva.code as pva_code,
                $wacSelect
                $lastReceiptSelect
                $label as variation,
                COALESCE(SUM(wp.quantity), 0) as real_stock
            ")
            ->get();

        $supplierAvgByPva = DB::table('supplier_pva as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->whereIn('sp.product_variation_attribute_id', $pvaIds)
            ->where('s.account_id', $accountId)
            ->where('sp.price', '>', 0)
            ->groupBy('sp.product_variation_attribute_id')
            ->selectRaw('sp.product_variation_attribute_id as pva_id, AVG(sp.price) as avg_price')
            ->pluck('avg_price', 'pva_id');

        $productCostPrice = (float) ($product->cost_price ?? 0);

        $pvaSalesQuery = (clone $ordersQuery)->selectRaw("
            op.product_variation_attribute_id as pva_id,
            COUNT(DISTINCT o.id) as orders_count,
            COALESCE(SUM(op.quantity), 0) as units_ordered,
            COALESCE(SUM(CASE WHEN o.order_status_id IN (7, 10) THEN op.quantity ELSE 0 END), 0) as units_delivered,
            COALESCE(SUM(CASE WHEN o.order_status_id = 11 THEN op.quantity ELSE 0 END), 0) as units_returned,
            COALESCE(SUM(CASE WHEN o.order_status_id IN (7, 10) THEN op.price * op.quantity ELSE 0 END), 0) as revenue
        ")->groupBy('op.product_variation_attribute_id')->get()->keyBy('pva_id');

        // SAFEGUARD 2: Prorate order carrier fees across lines by revenue share (fallback to quantity share when order total rev <= 0)
        $feeLinesQuery = DB::table('order_pva as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->whereIn('op.product_variation_attribute_id', $pvaIds)
            ->where('o.account_id', $accountId)
            ->whereIn('o.order_status_id', [7, 10, 11])
            ->whereNull('op.deleted_at')
            ->whereNull('o.deleted_at')
            ->whereRaw('COALESCE(op.order_status_id, 0) NOT IN (2, 3)');

        if ($dateFrom) {
            $feeLinesQuery->where('o.created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $feeLinesQuery->where('o.created_at', '<=', $dateTo);
        }
        if (!$isCustomRange && $startDate) {
            $feeLinesQuery->where('o.created_at', '>=', $startDate);
        }

        $feeLines = $feeLinesQuery->selectRaw('
            o.id as order_id,
            o.order_status_id,
            COALESCE(NULLIF(o.real_carrier_price, 0), NULLIF(o.carrier_price, 0), 0) as carrier_fee,
            op.product_variation_attribute_id as pva_id,
            op.price,
            op.quantity
        ')->get();

        $deliveryFeesByPva = [];
        $returnFeesByPva = [];

        if ($feeLines->isNotEmpty()) {
            $feeOrderIds = $feeLines->pluck('order_id')->unique()->values()->all();
            $orderTotals = DB::table('order_pva as op_all')
                ->whereIn('op_all.order_id', $feeOrderIds)
                ->whereNull('op_all.deleted_at')
                ->whereRaw('COALESCE(op_all.order_status_id, 0) NOT IN (2, 3)')
                ->groupBy('op_all.order_id')
                ->selectRaw('
                    op_all.order_id,
                    COALESCE(SUM(op_all.price * op_all.quantity), 0) as total_rev,
                    COALESCE(SUM(op_all.quantity), 0) as total_qty
                ')
                ->get()
                ->keyBy('order_id');

            foreach ($feeLines as $fl) {
                $carrierFee = (float) $fl->carrier_fee;
                if ($carrierFee <= 0) {
                    continue;
                }
                $totals = $orderTotals->get($fl->order_id);
                $orderTotalRev = (float) ($totals->total_rev ?? 0);
                $orderTotalQty = (float) ($totals->total_qty ?? 0);
                $lineQty = (float) $fl->quantity;
                $lineRev = (float) $fl->price * $lineQty;

                if ($orderTotalRev > 0) {
                    $share = $lineRev / $orderTotalRev;
                } elseif ($orderTotalQty > 0) {
                    $share = $lineQty / $orderTotalQty;
                } else {
                    $share = 0.0;
                }

                $prorated = $carrierFee * $share;
                $pvaId = (int) $fl->pva_id;

                if (in_array((int) $fl->order_status_id, [7, 10], true)) {
                    $deliveryFeesByPva[$pvaId] = ($deliveryFeesByPva[$pvaId] ?? 0.0) + $prorated;
                } elseif ((int) $fl->order_status_id === 11) {
                    $returnFeesByPva[$pvaId] = ($returnFeesByPva[$pvaId] ?? 0.0) + $prorated;
                }
            }
        }

        $totalDeliveredRevenue = (float) ($kpisRaw->total_revenue ?? 0);
        $costedRevenue = 0.0;
        $uncostedRevenue = 0.0;
        $totalCogs = 0.0;
        $costedUnits = 0.0;
        $unitCostSamples = [];
        $totalDeliveryFees = 0.0;
        $totalReturnFees = 0.0;

        $variations = $variationStatsRaw->map(function ($row) use (
            $pvaSalesQuery,
            $supplierAvgByPva,
            $productCostPrice,
            $deliveryFeesByPva,
            $returnFeesByPva,
            &$costedRevenue,
            &$uncostedRevenue,
            &$totalCogs,
            &$costedUnits,
            &$unitCostSamples,
            &$totalDeliveryFees,
            &$totalReturnFees
        ) {
            $pvaId = (int) $row->pva_id;
            $sales = $pvaSalesQuery->get($pvaId);
            $uOrdered = (float) ($sales->units_ordered ?? 0);
            $uDelivered = (float) ($sales->units_delivered ?? 0);
            $uReturned = (float) ($sales->units_returned ?? 0);
            $revenue = (float) ($sales->revenue ?? 0);

            $wacCost = $row->wac_cost !== null && (float) $row->wac_cost > 0 ? round((float) $row->wac_cost, 4) : null;
            $lastReceiptCost = $row->last_receipt_cost !== null && (float) $row->last_receipt_cost > 0 ? round((float) $row->last_receipt_cost, 4) : null;
            $supplierCost = isset($supplierAvgByPva[$pvaId]) && (float) $supplierAvgByPva[$pvaId] > 0 ? round((float) $supplierAvgByPva[$pvaId], 4) : null;

            if ($wacCost !== null) {
                $unitCost = $wacCost;
                $costSource = 'wac';
            } elseif ($productCostPrice > 0) {
                $unitCost = round($productCostPrice, 4);
                $costSource = 'product';
            } elseif ($supplierCost !== null) {
                $unitCost = $supplierCost;
                $costSource = 'supplier';
            } else {
                $unitCost = null;
                $costSource = 'none';
            }

            $deliveryFees = (float) ($deliveryFeesByPva[$pvaId] ?? 0.0);
            $returnFees = (float) ($returnFeesByPva[$pvaId] ?? 0.0);
            $codFeeDrag = $deliveryFees + $returnFees;

            $totalDeliveryFees += $deliveryFees;
            $totalReturnFees += $returnFees;

            $cogs = null;
            $grossMargin = null;
            $grossMarginPct = null;
            $codNetMargin = null;
            $codNetMarginPct = null;

            if ($unitCost !== null) {
                $unitCostSamples[] = $unitCost;
                $lineCogs = $uDelivered * $unitCost;
                $cogs = round($lineCogs, 2);
                $grossMargin = round($revenue - $lineCogs, 2);
                $grossMarginPct = $revenue > 0 ? round((($revenue - $lineCogs) / $revenue) * 100, 2) : null;
                $codNetMargin = round($revenue - $lineCogs - $codFeeDrag, 2);
                $codNetMarginPct = $revenue > 0 ? round((($revenue - $lineCogs - $codFeeDrag) / $revenue) * 100, 2) : null;

                $costedRevenue += $revenue;
                $totalCogs += $lineCogs;
                $costedUnits += $uDelivered;
            } else {
                $uncostedRevenue += $revenue;
            }

            return [
                'pva_id' => $pvaId,
                'pva_code' => $row->pva_code,
                'variation' => $row->variation ?: ($row->pva_code ?: 'Standard'),
                'real_stock' => (float) $row->real_stock,
                'orders_count' => (int) ($sales->orders_count ?? 0),
                'units_ordered' => $uOrdered,
                'units_delivered' => $uDelivered,
                'units_returned' => $uReturned,
                'revenue' => round($revenue, 2),
                'delivery_rate' => DeliveryMetrics::deliveryRate($uDelivered, $uReturned),
                'return_rate' => DeliveryMetrics::returnRate($uDelivered, $uReturned),
                'unit_cost' => $unitCost,
                'wac_cost' => $wacCost,
                'last_receipt_cost' => $lastReceiptCost,
                'cost_source' => $costSource,
                'cogs' => $cogs,
                'gross_margin' => $grossMargin,
                'gross_margin_pct' => $grossMarginPct,
                'delivery_fees' => round($deliveryFees, 2),
                'return_fees' => round($returnFees, 2),
                'cod_fee_drag' => round($codFeeDrag, 2),
                'cod_net_margin' => $codNetMargin,
                'cod_net_margin_pct' => $codNetMarginPct,
            ];
        })->all();

        $totalCodFeeDrag = $totalDeliveryFees + $totalReturnFees;
        $avgUnitCost = $costedUnits > 0
            ? round($totalCogs / $costedUnits, 2)
            : (count($unitCostSamples) > 0 ? round(array_sum($unitCostSamples) / count($unitCostSamples), 2) : null);
        $costCoveragePct = $totalDeliveredRevenue > 0
            ? round(($costedRevenue / $totalDeliveredRevenue) * 100, 2)
            : null;
        $overallGrossMargin = $costedRevenue > 0 ? round($costedRevenue - $totalCogs, 2) : null;
        $overallGrossMarginPct = $costedRevenue > 0 ? round((($costedRevenue - $totalCogs) / $costedRevenue) * 100, 2) : null;
        $overallCodNetMargin = $costedRevenue > 0 ? round(($costedRevenue - $totalCogs) - $totalCodFeeDrag, 2) : null;
        $overallCodNetMarginPct = $costedRevenue > 0 ? round(((($costedRevenue - $totalCogs) - $totalCodFeeDrag) / $costedRevenue) * 100, 2) : null;

        $statusDistribution = [
            'delivered'    => $deliveredOrders,
            'in_transit'   => (int) ($kpisRaw->in_transit_orders ?? 0),
            'in_trouble'   => (int) ($kpisRaw->in_trouble_orders ?? 0),
            'returned'     => $returnedOrders,
            'out_of_stock' => (int) ($kpisRaw->out_of_stock_orders ?? 0),
            'cancelled'    => $cancelledOrders,
        ];

        return response()->json([
            'statut' => 1,
            'data' => [
                'period' => $period,
                'date_from' => $dateFrom?->toISOString(),
                'date_to' => $dateTo?->toISOString(),
                'kpis' => [
                    'total_orders' => $totalOrders,
                    'total_units_sold' => (int) $totalUnitsSold,
                    'delivered_orders' => $deliveredOrders,
                    'delivered_units' => (int) $deliveredUnits,
                    'returned_orders' => $returnedOrders,
                    'returned_units' => (int) ($kpisRaw->returned_units ?? 0),
                    'cancelled_orders' => $cancelledOrders,
                    'out_of_stock_orders' => (int) ($kpisRaw->out_of_stock_orders ?? 0),
                    'in_transit_orders' => (int) ($kpisRaw->in_transit_orders ?? 0),
                    'in_trouble_orders' => (int) ($kpisRaw->in_trouble_orders ?? 0),
                    'total_revenue' => round($totalDeliveredRevenue, 2),
                    'avg_order_value' => $deliveredOrders > 0 ? round($totalDeliveredRevenue / $deliveredOrders, 2) : 0,
                    'avg_unit_cost' => $avgUnitCost,
                    'total_cogs' => round($totalCogs, 2),
                    'cost_coverage_pct' => $costCoveragePct,
                    'uncosted_revenue' => round($uncostedRevenue, 2),
                    'gross_margin' => $overallGrossMargin,
                    'gross_margin_pct' => $overallGrossMarginPct,
                    'delivery_fees' => round($totalDeliveryFees, 2),
                    'return_fees' => round($totalReturnFees, 2),
                    'cod_fee_drag' => round($totalCodFeeDrag, 2),
                    'cod_net_margin' => $overallCodNetMargin,
                    'cod_net_margin_pct' => $overallCodNetMarginPct,
                    'delivery_rate' => $deliveryRate,
                    'return_rate' => $returnRate,
                    'current_real_stock' => $currentRealStock,
                    'daily_velocity' => $dailyVelocity,
                    'days_of_cover' => $daysOfCover,
                ],
                'status_distribution' => $statusDistribution,
                'timeline' => $timeline,
                'variations' => $variations,
            ],
        ]);
    }
}

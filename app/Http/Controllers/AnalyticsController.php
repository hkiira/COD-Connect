<?php

namespace App\Http\Controllers;

use App\Models\AccountUserOrderStatus;
use App\Models\Order;
use App\Models\OrderComment;
use App\Services\InventoryCostService;
use App\Services\OperationsOverviewService;
use App\Services\PaymentLedgerService;
use App\Support\DateRangeNormalizer;
use App\Support\DeliveryMetrics;
use App\Support\Orders\OrderStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    private function accountId(): int
    {
        return (int) getAccountUser()->account_id;
    }

    private function dateRange(Request $request): array
    {
        return DateRangeNormalizer::normalize(
            $request->input('start_date') ?: DateRangeNormalizer::today()->subDays(30)->toDateString(),
            $request->input('end_date') ?: DateRangeNormalizer::today()->toDateString(),
            'start_date',
            'end_date',
        );
    }

    private function getDateFilters(Request $request): array
    {
        [$start, $end] = $this->dateRange($request);
        [$previousStart, $previousEnd] = DateRangeNormalizer::previous($start, $end);

        return [
            'current_start' => $start,
            'current_end' => $end,
            'previous_start' => $previousStart,
            'previous_end' => $previousEnd,
        ];
    }

    private function carrierFeeSql(string $orderAlias = 'orders'): string
    {
        return "COALESCE(NULLIF({$orderAlias}.real_carrier_price, 0), NULLIF({$orderAlias}.carrier_price, 0), 0)";
    }

    private function baseOrdersQuery($startDate, $endDate, mixed $cityId = null): Builder
    {
        return DB::table('orders')
            ->where('orders.account_id', $this->accountId())
            ->whereNull('orders.deleted_at')
            ->where(fn ($q) => $q->whereNull('orders.type')->orWhere('orders.type', 'sale'))
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->when($cityId !== null && $cityId !== '', fn ($q) => $q->where('orders.city_id', (int) $cityId));
    }

    /**
     * Subquery returning net booked commission per order_id across non-cancelled root payments
     * owned by the current account.
     */
    private function bookedCommissionsSubquery(int $accountId, $startDate, $endDate, mixed $cityId = null): Builder
    {
        $periodOrderIds = $this->baseOrdersQuery($startDate, $endDate, $cityId)->select('orders.id');

        return DB::table('paymentables as line')
            ->join('payments as p', 'p.id', '=', 'line.payment_id')
            ->join('account_user as owner', 'owner.id', '=', 'p.account_user_id')
            ->leftJoin('account_user_order_status as s', fn (JoinClause $join) => $join
                ->on('s.id', '=', 'line.paymentable_id')
                ->where('line.paymentable_type', AccountUserOrderStatus::class))
            ->leftJoin('order_comment as c', fn (JoinClause $join) => $join
                ->on('c.id', '=', 'line.paymentable_id')
                ->where('line.paymentable_type', OrderComment::class))
            ->where('owner.account_id', $accountId)
            ->whereNull('p.payment_id')
            ->whereNull('p.deleted_at')
            ->whereNull('line.deleted_at')
            ->where(fn ($q) => $q->whereNull('p.statut')->orWhere('p.statut', '!=', PaymentLedgerService::STATUS_CANCELLED))
            ->where(fn ($q) => $q->whereIn('line.line_type', ['commission', 'deduction'])->orWhereNull('line.line_type'))
            ->whereIn('line.paymentable_type', [Order::class, OrderComment::class, AccountUserOrderStatus::class])
            ->whereIn(DB::raw('COALESCE(s.order_id, c.order_id, line.paymentable_id)'), $periodOrderIds)
            ->groupByRaw('COALESCE(s.order_id, c.order_id, line.paymentable_id)')
            ->selectRaw('COALESCE(s.order_id, c.order_id, line.paymentable_id) as order_id, COALESCE(SUM(line.commission), 0) as booked_commission');
    }

    public function kpi(Request $request)
    {
        $filters = $this->getDateFilters($request);
        $cityId = $request->input('city_id');

        $currentData = $this->getKpiData($filters['current_start'], $filters['current_end'], $cityId);
        $previousData = $this->getKpiData($filters['previous_start'], $filters['previous_end'], $cityId);

        $trend = static function (float $current, float $previous): float {
            if ($previous == 0.0) {
                return $current > 0.0 ? 100.0 : ($current < 0.0 ? -100.0 : 0.0);
            }

            return round((($current - $previous) / abs($previous)) * 100, 2);
        };

        return response()->json([
            'statut' => 1,
            'data' => [
                'total_sales' => [
                    'value' => $currentData['total_sales'],
                    'trend' => $trend($currentData['total_sales'], $previousData['total_sales']),
                ],
                'net_profit' => [
                    'value' => $currentData['net_profit'],
                    'trend' => $trend($currentData['net_profit'], $previousData['net_profit']),
                ],
                'delivery_success_rate' => [
                    'value' => $currentData['delivery_success_rate'],
                    'trend' => round($currentData['delivery_success_rate'] - $previousData['delivery_success_rate'], 1),
                ],
                'total_refused_value' => [
                    'value' => $currentData['total_refused_value'],
                    'trend' => $trend($currentData['total_refused_value'], $previousData['total_refused_value']),
                ],
            ],
        ]);
    }

    private function getKpiData($startDate, $endDate, mixed $cityId = null): array
    {
        $accountId = $this->accountId();
        $deliveredList = OrderStatus::DELIVERED . ',' . OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;
        $feeSql = $this->carrierFeeSql('orders');
        $unitCostSql = InventoryCostService::unitCostSql($accountId, 'pva', 'p');

        // 1. Order-level aggregate (strictly 1 row per order; zero join multiplication)
        $orderAgg = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN 1 ELSE 0 END), 0) as delivered_count,
                COALESCE(SUM(CASE WHEN orders.order_status_id = {$returned} THEN 1 ELSE 0 END), 0) as returned_count,
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN COALESCE(orders.discount, 0) ELSE 0 END), 0) as delivered_discount,
                COALESCE(SUM(CASE WHEN orders.order_status_id = {$returned} THEN COALESCE(orders.discount, 0) ELSE 0 END), 0) as returned_discount,
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}, {$returned}) THEN {$feeSql} ELSE 0 END), 0) as carrier_fees
            ")
            ->first();

        // 2. Line-level aggregate for active order lines only
        $lineAgg = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->join('order_pva as op', function (JoinClause $join) {
                $join->on('op.order_id', '=', 'orders.id')
                    ->whereNull('op.deleted_at')
                    ->whereRaw('COALESCE(op.order_status_id, 0) NOT IN (2, 3)');
            })
            ->leftJoin('product_variation_attribute as pva', 'pva.id', '=', 'op.product_variation_attribute_id')
            ->leftJoin('products as p', 'p.id', '=', 'pva.product_id')
            ->selectRaw("
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN op.price * op.quantity ELSE 0 END), 0) as delivered_revenue,
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN COALESCE(({$unitCostSql}), 0) * op.quantity ELSE 0 END), 0) as delivered_cogs,
                COALESCE(SUM(CASE WHEN orders.order_status_id = {$returned} THEN op.price * op.quantity ELSE 0 END), 0) as returned_revenue
            ")
            ->first();

        // 3. Booked commissions aggregate across non-cancelled root payments
        $bookedCommissions = (float) DB::query()
            ->fromSub($this->bookedCommissionsSubquery($accountId, $startDate, $endDate, $cityId), 'bc')
            ->sum('booked_commission');

        $deliveredCount = (int) ($orderAgg->delivered_count ?? 0);
        $returnedCount = (int) ($orderAgg->returned_count ?? 0);
        $deliveredDiscount = (float) ($orderAgg->delivered_discount ?? 0);
        $returnedDiscount = (float) ($orderAgg->returned_discount ?? 0);
        $carrierFees = (float) ($orderAgg->carrier_fees ?? 0);

        $deliveredRevenue = (float) ($lineAgg->delivered_revenue ?? 0);
        $deliveredCogs = (float) ($lineAgg->delivered_cogs ?? 0);
        $returnedRevenue = (float) ($lineAgg->returned_revenue ?? 0);

        $totalSales = round($deliveredRevenue - $deliveredDiscount, 2);
        $netProfit = round($totalSales - $deliveredCogs - $carrierFees - $bookedCommissions, 2);
        $deliverySuccessRate = DeliveryMetrics::deliveryRate($deliveredCount, $returnedCount) ?? 0.0;
        $totalRefusedValue = round($returnedRevenue - $returnedDiscount, 2);

        return [
            'total_sales' => $totalSales,
            'net_profit' => $netProfit,
            'delivery_success_rate' => $deliverySuccessRate,
            'total_refused_value' => $totalRefusedValue,
        ];
    }

    public function salesVsRefusals(Request $request)
    {
        [$startDate, $endDate] = $this->dateRange($request);
        $cityId = $request->input('city_id');
        $deliveredList = OrderStatus::DELIVERED . ',' . OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;
        $localDateSql = 'DATE(' . DateRangeNormalizer::localSql('orders.created_at', $startDate, $endDate) . ')';

        $rows = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->selectRaw("
                {$localDateSql} as date,
                SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN 1 ELSE 0 END) as successful,
                SUM(CASE WHEN orders.order_status_id = {$returned} THEN 1 ELSE 0 END) as refused
            ")
            ->groupByRaw($localDateSql)
            ->orderByRaw("{$localDateSql} asc")
            ->get()
            ->map(fn ($row) => [
                'date' => $row->date,
                'successful' => (int) $row->successful,
                'refused' => (int) $row->refused,
            ])
            ->values();

        return response()->json([
            'statut' => 1,
            'data' => $rows,
        ]);
    }

    public function sizeMatrix(Request $request)
    {
        [$startDate, $endDate] = $this->dateRange($request);
        $cityId = $request->input('city_id');
        $deliveredList = OrderStatus::DELIVERED . ',' . OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;

        $rows = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->join('order_pva as op', function (JoinClause $join) {
                $join->on('op.order_id', '=', 'orders.id')
                    ->whereNull('op.deleted_at')
                    ->whereRaw('COALESCE(op.order_status_id, 0) NOT IN (2, 3)');
            })
            ->join('product_variation_attribute as pva', 'pva.id', '=', 'op.product_variation_attribute_id')
            ->join('variation_attributes as va', 'va.id', '=', 'pva.variation_attribute_id')
            ->leftJoin('variation_attributes as child_va', function (JoinClause $join) {
                $join->on('child_va.variation_attribute_id', '=', 'va.id')
                    ->whereNull('child_va.deleted_at');
            })
            ->join('attributes as attr', function (JoinClause $join) {
                $join->on('attr.id', '=', DB::raw('COALESCE(child_va.attribute_id, va.attribute_id)'));
            })
            ->join('type_attributes as ta', 'ta.id', '=', 'attr.types_attribute_id')
            ->whereRaw("LOWER(TRIM(ta.title)) IN ('size', 'sizes', 'taille', 'tailles', 'pointure', 'pointures')")
            ->selectRaw("
                attr.title as size,
                SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN op.quantity ELSE 0 END) as sales,
                SUM(CASE WHEN orders.order_status_id = {$returned} THEN op.quantity ELSE 0 END) as refusals
            ")
            ->groupBy('attr.title')
            ->orderBy('attr.title')
            ->get()
            ->map(fn ($row) => [
                'size' => $row->size,
                'sales' => (int) $row->sales,
                'refusals' => (int) $row->refusals,
            ])
            ->values();

        return response()->json([
            'statut' => 1,
            'data' => $rows,
        ]);
    }

    public function geographic(Request $request)
    {
        [$startDate, $endDate] = $this->dateRange($request);
        $cityId = $request->input('city_id');
        $deliveredList = OrderStatus::DELIVERED . ',' . OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;

        $rows = $this->getGeographicRows($startDate, $endDate, $cityId, 50);

        return response()->json([
            'statut' => 1,
            'data' => $rows,
        ]);
    }

    private function getGeographicRows($startDate, $endDate, mixed $cityId = null, int $limit = 50): array
    {
        $deliveredList = OrderStatus::DELIVERED . ',' . OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;

        return $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->join('cities', 'cities.id', '=', 'orders.city_id')
            ->selectRaw("
                cities.title as city,
                COUNT(orders.id) as total_orders,
                SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN 1 ELSE 0 END) as delivered_count,
                SUM(CASE WHEN orders.order_status_id = {$returned} THEN 1 ELSE 0 END) as returned_count
            ")
            ->groupBy('cities.id', 'cities.title')
            ->orderByDesc('total_orders')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'city' => $row->city,
                'total_orders' => (int) $row->total_orders,
                'success_rate' => DeliveryMetrics::deliveryRate((int) $row->delivered_count, (int) $row->returned_count) ?? 0.0,
            ])
            ->values()
            ->all();
    }

    public function refusalReasons(Request $request)
    {
        [$startDate, $endDate] = $this->dateRange($request);
        $cityId = $request->input('city_id');
        $returned = OrderStatus::RETURNED;

        $reasons = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->where('orders.order_status_id', $returned)
            ->join('order_comment as oc', function (JoinClause $join) use ($returned) {
                $join->on('oc.order_id', '=', 'orders.id')
                    ->where('oc.order_status_id', $returned)
                    ->whereNull('oc.deleted_at');
            })
            ->leftJoin('comments', 'comments.id', '=', 'oc.comment_id')
            ->selectRaw("COALESCE(NULLIF(TRIM(comments.title), ''), NULLIF(TRIM(oc.title), ''), 'Unspecified') as reason, COUNT(*) as count")
            ->groupByRaw("COALESCE(NULLIF(TRIM(comments.title), ''), NULLIF(TRIM(oc.title), ''), 'Unspecified')")
            ->orderByDesc('count')
            ->get();

        $totalRefusals = (int) $reasons->sum('count');

        $data = $reasons->map(fn ($row) => [
            'reason' => $row->reason,
            'count' => (int) $row->count,
            'percentage' => $totalRefusals > 0 ? round(((int) $row->count / $totalRefusals) * 100, 1) : 0.0,
        ])->values();

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function acquisitionSources(Request $request)
    {
        [$startDate, $endDate] = $this->dateRange($request);
        $cityId = $request->input('city_id');
        $accountId = $this->accountId();
        $deliveredList = OrderStatus::DELIVERED . ',' . OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;
        $feeSql = $this->carrierFeeSql('orders');
        $unitCostSql = InventoryCostService::unitCostSql($accountId, 'pva', 'p');

        // 1:1 per order subquery so order-level discount/fees/counts are never multiplied
        $orderLinesSub = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->join('order_pva as op', function (JoinClause $join) {
                $join->on('op.order_id', '=', 'orders.id')
                    ->whereNull('op.deleted_at')
                    ->whereRaw('COALESCE(op.order_status_id, 0) NOT IN (2, 3)');
            })
            ->leftJoin('product_variation_attribute as pva', 'pva.id', '=', 'op.product_variation_attribute_id')
            ->leftJoin('products as p', 'p.id', '=', 'pva.product_id')
            ->groupBy('op.order_id')
            ->selectRaw("
                op.order_id,
                COALESCE(SUM(op.price * op.quantity), 0) as line_revenue,
                COALESCE(SUM(COALESCE(({$unitCostSql}), 0) * op.quantity), 0) as line_cogs
            ");

        $rows = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->join('brand_source as bs', 'bs.id', '=', 'orders.brand_source_id')
            ->join('sources', 'sources.id', '=', 'bs.source_id')
            ->leftJoinSub($orderLinesSub, 'ol', 'ol.order_id', '=', 'orders.id')
            ->groupBy('sources.id', 'sources.title')
            ->selectRaw("
                sources.title as source,
                COUNT(orders.id) as orders,
                SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN 1 ELSE 0 END) as delivered_count,
                SUM(CASE WHEN orders.order_status_id = {$returned} THEN 1 ELSE 0 END) as returned_count,
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN COALESCE(ol.line_revenue, 0) - COALESCE(orders.discount, 0) ELSE 0 END), 0) as delivered_rev,
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN COALESCE(ol.line_cogs, 0) ELSE 0 END), 0) as delivered_cogs,
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}, {$returned}) THEN {$feeSql} ELSE 0 END), 0) as fees
            ")
            ->orderByDesc('orders')
            ->get()
            ->map(function ($row) {
                $deliveredRev = (float) $row->delivered_rev;
                $deliveredCogs = (float) $row->delivered_cogs;
                $fees = (float) $row->fees;
                $totalCost = $deliveredCogs + $fees;
                $roi = $totalCost > 0.0 ? round(($deliveredRev - $totalCost) / $totalCost, 2) : 0.0;

                return [
                    'source' => $row->source,
                    'roi' => $roi,
                    'refusal_rate' => DeliveryMetrics::returnRate((int) $row->delivered_count, (int) $row->returned_count) ?? 0.0,
                    'orders' => (int) $row->orders,
                ];
            })
            ->values();

        return response()->json([
            'statut' => 1,
            'data' => $rows,
        ]);
    }

    public function productPerformance(Request $request)
    {
        [$startDate, $endDate] = $this->dateRange($request);
        $cityId = $request->input('city_id');
        $perPage = min(100, max(1, (int) $request->input('limit', $request->input('per_page', 10))));
        $page = max(1, (int) $request->input('page', 1));

        $paginator = $this->buildProductPerformanceQuery($startDate, $endDate, $cityId)
            ->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(fn ($row) => $this->formatProductPerformanceRow($row))->values();

        return response()->json([
            'statut' => 1,
            'data' => [
                'data' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                    'per_page' => $paginator->perPage(),
                ],
            ],
        ]);
    }

    private function buildProductPerformanceQuery($startDate, $endDate, mixed $cityId = null): Builder
    {
        $accountId = $this->accountId();
        $deliveredList = OrderStatus::DELIVERED . ',' . OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;
        $feeSql = $this->carrierFeeSql('orders');
        $unitCostSql = InventoryCostService::unitCostSql($accountId, 'pva', 'p');

        // 1:1 per order active line totals for proration denominator
        $orderTotalsSub = $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->join('order_pva as op_t', function (JoinClause $join) {
                $join->on('op_t.order_id', '=', 'orders.id')
                    ->whereNull('op_t.deleted_at')
                    ->whereRaw('COALESCE(op_t.order_status_id, 0) NOT IN (2, 3)');
            })
            ->groupBy('op_t.order_id')
            ->selectRaw('op_t.order_id, COALESCE(SUM(op_t.price * op_t.quantity), 0) as order_gross, COALESCE(SUM(op_t.quantity), 0) as order_qty');

        // 1:1 per order booked commissions
        $orderCommissionsSub = $this->bookedCommissionsSubquery($accountId, $startDate, $endDate, $cityId);

        // Revenue-share proration with quantity-share fallback when order gross revenue is 0
        $shareExpr = 'CASE
            WHEN COALESCE(ot.order_gross, 0) > 0 THEN (op.price * op.quantity) / ot.order_gross
            WHEN COALESCE(ot.order_qty, 0) > 0 THEN op.quantity / ot.order_qty
            ELSE 0
        END';

        return $this->baseOrdersQuery($startDate, $endDate, $cityId)
            ->join('order_pva as op', function (JoinClause $join) {
                $join->on('op.order_id', '=', 'orders.id')
                    ->whereNull('op.deleted_at')
                    ->whereRaw('COALESCE(op.order_status_id, 0) NOT IN (2, 3)');
            })
            ->join('product_variation_attribute as pva', 'pva.id', '=', 'op.product_variation_attribute_id')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->leftJoinSub($orderTotalsSub, 'ot', 'ot.order_id', '=', 'orders.id')
            ->leftJoinSub($orderCommissionsSub, 'oc', 'oc.order_id', '=', 'orders.id')
            ->groupBy('p.id', 'p.title', 'p.reference')
            ->selectRaw("
                p.title as product_name,
                p.reference as sku,
                COALESCE(SUM(CASE WHEN orders.order_status_id IN ({$deliveredList}) THEN op.quantity ELSE 0 END), 0) as total_sold,
                COALESCE(SUM(CASE WHEN orders.order_status_id = {$returned} THEN op.quantity ELSE 0 END), 0) as total_refused,
                COALESCE(SUM(
                    (CASE WHEN orders.order_status_id IN ({$deliveredList})
                        THEN (op.price * op.quantity) - (COALESCE(({$unitCostSql}), 0) * op.quantity) - (({$shareExpr}) * COALESCE(orders.discount, 0))
                        ELSE 0
                    END)
                    - (CASE WHEN orders.order_status_id IN ({$deliveredList}, {$returned})
                        THEN ({$shareExpr}) * {$feeSql}
                        ELSE 0
                    END)
                    - (({$shareExpr}) * COALESCE(oc.booked_commission, 0))
                ), 0) as net_profit_total
            ")
            ->orderByDesc('total_sold')
            ->orderBy('p.id');
    }

    private function formatProductPerformanceRow(object $row): array
    {
        $totalSold = (int) $row->total_sold;
        $totalRefused = (int) $row->total_refused;
        $netProfitTotal = (float) $row->net_profit_total;

        $stockVelocity = match (true) {
            $totalSold > 100 => 'Fast',
            $totalSold > 50 => 'Normal',
            default => 'Slow',
        };

        return [
            'product_name' => $row->product_name,
            'sku' => $row->sku,
            'total_sold' => $totalSold,
            'total_refused' => $totalRefused,
            'net_profit_per_item' => $totalSold > 0 ? round($netProfitTotal / $totalSold, 2) : 0.0,
            'stock_velocity' => $stockVelocity,
        ];
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->getDateFilters($request);
        $cityId = $request->input('city_id');
        $filename = 'analytics-report-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($filters, $cityId) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            $current = $this->getKpiData($filters['current_start'], $filters['current_end'], $cityId);
            $previous = $this->getKpiData($filters['previous_start'], $filters['previous_end'], $cityId);
            $trend = static function (float $curr, float $prev): float {
                if ($prev == 0.0) {
                    return $curr > 0.0 ? 100.0 : ($curr < 0.0 ? -100.0 : 0.0);
                }

                return round((($curr - $prev) / abs($prev)) * 100, 2);
            };

            // Section 1: KPI Summary
            fputcsv($out, ['KPI Summary']);
            fputcsv($out, ['Metric', 'Value', 'Trend']);
            fputcsv($out, [
                OperationsOverviewService::csvCell('Total Sales'),
                OperationsOverviewService::csvCell(number_format($current['total_sales'], 2, '.', '')),
                OperationsOverviewService::csvCell(number_format($trend($current['total_sales'], $previous['total_sales']), 2, '.', '')),
            ]);
            fputcsv($out, [
                OperationsOverviewService::csvCell('Net Profit'),
                OperationsOverviewService::csvCell(number_format($current['net_profit'], 2, '.', '')),
                OperationsOverviewService::csvCell(number_format($trend($current['net_profit'], $previous['net_profit']), 2, '.', '')),
            ]);
            fputcsv($out, [
                OperationsOverviewService::csvCell('Delivery Success Rate (%)'),
                OperationsOverviewService::csvCell(number_format($current['delivery_success_rate'], 1, '.', '')),
                OperationsOverviewService::csvCell(number_format(round($current['delivery_success_rate'] - $previous['delivery_success_rate'], 1), 1, '.', '')),
            ]);
            fputcsv($out, [
                OperationsOverviewService::csvCell('Total Refused Value'),
                OperationsOverviewService::csvCell(number_format($current['total_refused_value'], 2, '.', '')),
                OperationsOverviewService::csvCell(number_format($trend($current['total_refused_value'], $previous['total_refused_value']), 2, '.', '')),
            ]);

            fputcsv($out, []);

            // Section 2: Top Cities
            fputcsv($out, ['Top Cities']);
            fputcsv($out, ['City', 'Total Orders', 'Success Rate (%)']);
            foreach ($this->getGeographicRows($filters['current_start'], $filters['current_end'], $cityId, 50) as $city) {
                fputcsv($out, [
                    OperationsOverviewService::csvCell($city['city']),
                    OperationsOverviewService::csvCell($city['total_orders']),
                    OperationsOverviewService::csvCell(number_format($city['success_rate'], 1, '.', '')),
                ]);
            }

            fputcsv($out, []);

            // Section 3: Product Performance
            fputcsv($out, ['Product Performance']);
            fputcsv($out, ['Product Name', 'SKU', 'Total Sold', 'Total Refused', 'Net Profit Per Item', 'Stock Velocity']);
            $products = $this->buildProductPerformanceQuery($filters['current_start'], $filters['current_end'], $cityId)->get();
            foreach ($products as $row) {
                $item = $this->formatProductPerformanceRow($row);
                fputcsv($out, [
                    OperationsOverviewService::csvCell($item['product_name']),
                    OperationsOverviewService::csvCell($item['sku']),
                    OperationsOverviewService::csvCell($item['total_sold']),
                    OperationsOverviewService::csvCell($item['total_refused']),
                    OperationsOverviewService::csvCell(number_format($item['net_profit_per_item'], 2, '.', '')),
                    OperationsOverviewService::csvCell($item['stock_velocity']),
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}

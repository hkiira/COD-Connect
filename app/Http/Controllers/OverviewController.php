<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Models\Order;
use App\Services\CatalogOverviewService;
use App\Services\OperationsOverviewService;
use App\Support\OverviewLabels;
use App\Support\DateRangeNormalizer;
use App\Support\Orders\OrderStatus;

class OverviewController extends Controller
{
    private const CACHE_TTL = 300; // 5 minutes

    public function __construct(private readonly OperationsOverviewService $operations)
    {
    }

    //endregion

    //region API Methods
    public function navBadges(\App\Services\NavBadgeService $badges)
    {
        return response()->json(['status' => 'success', 'data' => (object) $badges->counts(getAccountUser())]);
    }

    public function sales(Request $request)
    {
        return $this->buildResponse($request, 'sales', function ($dates, $accountId) {
            return [
                'summary'              => $this->getSalesSummary($dates, $accountId),
                'orders_by_status'     => $this->getOrdersByStatus($dates, $accountId),
                'revenue_by_day'       => $this->getRevenueByDay($dates, $accountId),
                'top_selling_products' => $this->getTopSellingProducts($dates, $accountId),
                'recent_orders'        => $this->getRecentOrders($dates, $accountId),
                'orders_by_brand'      => $this->getOrdersByBrand($dates, $accountId),
                'orders_by_source'     => $this->getOrdersBySource($dates, $accountId),
            ];
        });
    }

    public function logistics(Request $request)
    {
        $filters = OperationsOverviewService::logisticsFilters($request->query());

        return $this->buildResponse($request, 'logistics', fn ($dates, $accountId) => $this->operations->logistics($dates, (int) $accountId, $filters), $filters);
    }

    public function logisticsExceptions(Request $request)
    {
        $accountId = (int) getAccountUser()->account_id;
        $filters = OperationsOverviewService::logisticsFilters($request->query());
        $stuckDays = (int) $request->query('stuck_days', OperationsOverviewService::DEFAULT_STUCK_DAYS);
        $options = [
            'tab'      => (string) $request->query('tab', 'stuck'),
            'search'   => (string) $request->query('search', ''),
            'sort_by'  => (string) $request->query('sort_by', 'days'),
            'sort_dir' => (string) $request->query('sort_dir', 'desc'),
            'page'     => (int) $request->query('page', 1),
            'per_page' => (int) $request->query('per_page', 25),
        ];

        return response()->json([
            'status' => 'success',
            'data'   => $this->operations->logisticsExceptions($accountId, $filters, $stuckDays, $options),
        ]);
    }

    public function logisticsExceptionsExport(Request $request): StreamedResponse
    {
        $accountId = (int) getAccountUser()->account_id;
        $filters = OperationsOverviewService::logisticsFilters($request->query());
        $stuckDays = (int) $request->query('stuck_days', OperationsOverviewService::DEFAULT_STUCK_DAYS);
        $tab = in_array($request->query('tab', 'stuck'), ['stuck', 'receivables', 'returns'], true)
            ? (string) $request->query('tab', 'stuck')
            : 'stuck';
        $isInquiry = $request->query('format') === 'inquiry';

        $rawIds = $request->query('order_ids');
        $orderIds = [];
        if (is_array($rawIds)) {
            $orderIds = array_values(array_filter(array_map('intval', $rawIds)));
        } elseif (is_string($rawIds) && trim($rawIds) !== '') {
            $orderIds = array_values(array_filter(array_map('intval', explode(',', $rawIds))));
        }

        $options = [
            'search'    => (string) $request->query('search', ''),
            'sort_by'   => (string) $request->query('sort_by', 'days'),
            'sort_dir'  => (string) $request->query('sort_dir', 'desc'),
            'order_ids' => $orderIds,
        ];

        $query = $this->operations->buildExceptionsTabQuery($accountId, $filters, $stuckDays, $tab, $options, $isInquiry);
        $filename = "logistics-exceptions-{$tab}-" . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query, $isInquiry) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");

            $headers = [
                'Order Code', 'Tracking Code', 'Status', 'Customer', 'City',
                'Carrier', 'Pickup Code', 'Amount', 'Fee', 'Days', 'Order Date',
            ];
            if ($isInquiry) {
                $headers[] = 'Phone';
                $headers[] = 'Address';
            }
            fputcsv($handle, $headers);

            $query->chunk(500, function ($rows) use ($handle, $isInquiry) {
                foreach ($rows as $r) {
                    $line = [
                        OperationsOverviewService::csvCell($r->code),
                        OperationsOverviewService::csvCell($r->shipping_code),
                        OperationsOverviewService::csvCell(OverviewLabels::orderStatus((int) $r->order_status_id)),
                        OperationsOverviewService::csvCell($r->customer),
                        OperationsOverviewService::csvCell($r->city),
                        OperationsOverviewService::csvCell($r->carrier),
                        OperationsOverviewService::csvCell($r->pickup_code),
                        OperationsOverviewService::csvCell(round((float) $r->amount, 2)),
                        OperationsOverviewService::csvCell(round((float) $r->fee, 2)),
                        OperationsOverviewService::csvCell((int) $r->days),
                        OperationsOverviewService::csvCell(Carbon::parse($r->created_at)->toDateString()),
                    ];
                    if ($isInquiry) {
                        $line[] = OperationsOverviewService::csvCell($r->customer_phone ?? '');
                        $line[] = OperationsOverviewService::csvCell($r->customer_address ?? '');
                    }
                    fputcsv($handle, $line);
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function logisticsCities(Request $request)
    {
        $filters = OperationsOverviewService::logisticsFilters($request->query());

        return $this->buildResponse($request, 'logistics_cities', fn ($dates, $accountId) => $this->operations->logisticsCities($dates['current'], (int) $accountId, $filters), $filters);
    }

    public function logisticsBilling(Request $request)
    {
        $filters = OperationsOverviewService::logisticsFilters($request->query());

        return $this->buildResponse($request, 'logistics_billing', fn ($dates, $accountId) => $this->operations->logisticsBilling($dates['current'], (int) $accountId, $filters), $filters);
    }

    public function logisticsBillingOrders(Request $request)
    {
        $dates = $this->getDateRanges($request);
        $accountId = (int) getAccountUser()->account_id;
        $filters = OperationsOverviewService::logisticsFilters($request->query());
        $options = $request->only(['carrier_id', 'city_id', 'kind', 'status', 'tariff', 'billed', 'page', 'per_page']);

        return response()->json([
            'status' => 'success',
            'data'   => $this->operations->logisticsBillingOrders($dates['current'], $accountId, $filters, $options),
        ]);
    }

    public function logisticsBillingDisputeExport(Request $request): StreamedResponse
    {
        $dates = $this->getDateRanges($request);
        $accountId = (int) getAccountUser()->account_id;
        $filters = OperationsOverviewService::logisticsFilters($request->query());
        $options = $request->only(['carrier_id', 'city_id', 'kind', 'status', 'tariff', 'billed']);
        $options['disputes_only'] = empty($options['status']);

        $query = $this->operations->buildBillingOrdersQuery($dates['current'], $accountId, $filters, $options);
        $filename = 'logistics-billing-disputes-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'Order Code', 'Tracking Code', 'Carrier', 'City', 'Kind', 'Status',
                'Pickup Code', 'Order Date', 'Agreed Tariff', 'Billed Fee', 'Variance',
            ]);

            $query->chunk(500, function ($rows) use ($handle) {
                foreach ($rows as $r) {
                    fputcsv($handle, [
                        OperationsOverviewService::csvCell($r->code),
                        OperationsOverviewService::csvCell($r->shipping_code),
                        OperationsOverviewService::csvCell($r->carrier),
                        OperationsOverviewService::csvCell($r->city),
                        OperationsOverviewService::csvCell($r->kind),
                        OperationsOverviewService::csvCell($r->billing_status),
                        OperationsOverviewService::csvCell($r->pickup_code),
                        OperationsOverviewService::csvCell(Carbon::parse($r->created_at)->toDateString()),
                        OperationsOverviewService::csvCell($r->tariff === null ? '' : round((float) $r->tariff, 2)),
                        OperationsOverviewService::csvCell(round((float) $r->billed, 2)),
                        OperationsOverviewService::csvCell($r->difference === null ? '' : round((float) $r->difference, 2)),
                    ]);
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function procurement(Request $request)
    {
        return $this->buildResponse($request, 'procurement', fn ($dates, $accountId) => $this->operations->procurement($dates, (int) $accountId));
    }

    public function catalog(Request $request)
    {
        return $this->buildResponse($request, 'catalog_v2', function ($dates, $accountId) {
            return $this->getCatalogData($dates, $accountId);
        });
    }

    public function catalogQuality(Request $request)
    {
        $accountId = (int) getAccountUser()->account_id;

        return response()->json([
            'status' => 'success',
            'data'   => app(CatalogOverviewService::class)->qualityIssues($accountId),
        ]);
    }

    public function finance(Request $request)
    {
        return $this->buildResponse($request, 'finance', fn ($dates, $accountId) => $this->operations->finance($dates, (int) $accountId));
    }

    public function administration(Request $request)
    {
        return $this->buildResponse($request, 'administration', fn ($dates, $accountId) => $this->operations->administration($dates, (int) $accountId));
    }

    //endregion

    //region Data Fetching (Sales)
    private function getSalesSummary($dates, $accountId)
    {
        $currentMetrics = $this->getRevenueMetrics($dates['current'], (int) $accountId);
        $prevMetrics = $this->getRevenueMetrics($dates['previous'], (int) $accountId);

        $currentRevenue = $currentMetrics['revenue'];
        $prevRevenue = $prevMetrics['revenue'];
        $currentEligibleOrders = $currentMetrics['eligible_orders'];
        $prevEligibleOrders = $prevMetrics['eligible_orders'];

        $currentOrders = Order::where('account_id', $accountId)->whereBetween('created_at', $dates['current'])->count();
        $prevOrders = Order::where('account_id', $accountId)->whereBetween('created_at', $dates['previous'])->count();
        
        $currentAvgOrderValue = $currentEligibleOrders > 0 ? $currentRevenue / $currentEligibleOrders : 0;
        $prevAvgOrderValue = $prevEligibleOrders > 0 ? $prevRevenue / $prevEligibleOrders : 0;
        
        $currentOffers = DB::table('offers')->where('account_id', $accountId)->whereBetween('created_at', $dates['current'])->whereNull('deleted_at')->count();
        $prevOffers = DB::table('offers')->where('account_id', $accountId)->whereBetween('created_at', $dates['previous'])->whereNull('deleted_at')->count();

        $currConvStats = $this->getConversionStats($dates['current'], (int) $accountId);
        $prevConvStats = $this->getConversionStats($dates['previous'], (int) $accountId);
        $currConv = $currConvStats['conversion_rate'];
        $prevConv = $prevConvStats['conversion_rate'];
        $currDeliveryRate = $currConvStats['delivery_rate'];
        $currConfirmed = $currConvStats['confirmed_count'];
        $currDecided = $currConvStats['decided_count'];

        return [
            'total_revenue'          => $this->formatMetric($currentRevenue, $prevRevenue, true),
            'total_orders'           => $this->formatMetric($currentOrders, $prevOrders),
            'avg_order_value'        => $this->formatMetric($currentAvgOrderValue, $prevAvgOrderValue, true),
            'total_offers'           => $this->formatMetric($currentOffers, $prevOffers),
            'conversion_rate'        => [
                'value'           => round($currConv, 1),
                'trend'           => round($currConv - $prevConv, 1),
                'delivery_rate'   => round($currDeliveryRate, 1),
                'confirmed_count' => $currConfirmed,
                'decided_count'   => $currDecided,
            ],
            'customer_satisfaction'  => $this->getCustomerSatisfaction($dates, $accountId),
            'reviewed_shipped_ratio' => $this->getReviewedShippedRatio($dates, $accountId),
        ];
    }

    private function getConversionStats(array $dates, int $accountId): array
    {
        $row = DB::table('orders')
            ->where('account_id', $accountId)
            ->where('type', 'sale')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', $dates)
            ->selectRaw('
                SUM(CASE WHEN order_status_id IN (?, ?, ?, ?, ?, ?, ?) THEN 1 ELSE 0 END) as confirmed_count,
                SUM(CASE WHEN order_status_id IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN 1 ELSE 0 END) as decided_count,
                SUM(CASE WHEN order_status_id IN (?, ?) THEN 1 ELSE 0 END) as delivered_count,
                SUM(CASE WHEN order_status_id = ? THEN 1 ELSE 0 END) as returned_count
            ', [
                OrderStatus::CONFIRMED,
                OrderStatus::IN_PREPARATION,
                OrderStatus::IN_DELIVERY,
                OrderStatus::DELIVERED,
                OrderStatus::IN_TROUBLE,
                OrderStatus::PAID,
                OrderStatus::RETURNED,
                OrderStatus::ABANDONED,
                OrderStatus::OUT_OF_STOCK,
                OrderStatus::CONFIRMED,
                OrderStatus::IN_PREPARATION,
                OrderStatus::IN_DELIVERY,
                OrderStatus::DELIVERED,
                OrderStatus::CANCELLED,
                OrderStatus::IN_TROUBLE,
                OrderStatus::PAID,
                OrderStatus::RETURNED,
                OrderStatus::DELIVERED,
                OrderStatus::PAID,
                OrderStatus::RETURNED,
            ])
            ->first();

        $confirmed = (int) ($row->confirmed_count ?? 0);
        $decided = (int) ($row->decided_count ?? 0);
        $delivered = (int) ($row->delivered_count ?? 0);
        $returned = (int) ($row->returned_count ?? 0);

        $conv = $decided > 0 ? ($confirmed / $decided) * 100 : 0.0;
        $deliveryRate = ($delivered + $returned) > 0 ? ($delivered / ($delivered + $returned)) * 100 : 0.0;

        return [
            'confirmed_count' => $confirmed,
            'decided_count'   => $decided,
            'conversion_rate' => $conv,
            'delivery_rate'   => $deliveryRate,
        ];
    }

    private function getReviewedShippedRatio($dates, $accountId)
    {
        $shippedStatuses = [OrderStatus::DELIVERED, OrderStatus::PAID];

        $currentShippedCount = Order::where('account_id', $accountId)
            ->where('type', 'sale')
            ->whereIn('order_status_id', $shippedStatuses)
            ->whereBetween('created_at', $dates['current'])
            ->count();

        $currentReviewedCount = Order::where('account_id', $accountId)
            ->where('type', 'sale')
            ->whereIn('order_status_id', $shippedStatuses)
            ->whereBetween('created_at', $dates['current'])
            ->whereHas('review')
            ->count();

        $currentRatio = $currentShippedCount > 0 ? ($currentReviewedCount / $currentShippedCount) * 100 : 0;

        $prevShippedCount = Order::where('account_id', $accountId)
            ->where('type', 'sale')
            ->whereIn('order_status_id', $shippedStatuses)
            ->whereBetween('created_at', $dates['previous'])
            ->count();

        $prevReviewedCount = Order::where('account_id', $accountId)
            ->where('type', 'sale')
            ->whereIn('order_status_id', $shippedStatuses)
            ->whereBetween('created_at', $dates['previous'])
            ->whereHas('review')
            ->count();

        $prevRatio = $prevShippedCount > 0 ? ($prevReviewedCount / $prevShippedCount) * 100 : 0;

        return [
            'value' => round($currentRatio, 2),
            'trend' => $this->calculateTrend($currentRatio, $prevRatio),
        ];
    }
    
    private function getRevenueQuery($dates, $accountId)
    {
        return DB::table('order_pva')
            ->join('orders', 'order_pva.order_id', '=', 'orders.id')
            ->where('orders.account_id', $accountId)
            ->where('orders.type', 'sale')
            ->whereBetween('orders.created_at', $dates)
            ->whereNull('orders.deleted_at')
            ->whereNull('order_pva.deleted_at')
            ->whereNotIn('order_pva.order_status_id', [OrderStatus::ABANDONED, OrderStatus::OUT_OF_STOCK])
            // abandoned, out of stock, cancelled and returned orders are not revenue
            ->whereNotIn('orders.order_status_id', [
                OrderStatus::ABANDONED,
                OrderStatus::OUT_OF_STOCK,
                OrderStatus::CANCELLED,
                OrderStatus::RETURNED,
            ]);
    }

    private function getRevenueMetrics(array $dates, int $accountId): array
    {
        $perOrderSub = $this->getRevenueQuery($dates, $accountId)
            ->selectRaw('orders.id, GREATEST(0, SUM(order_pva.price * order_pva.quantity) - COALESCE(orders.discount, 0)) as order_revenue')
            ->groupBy('orders.id', 'orders.discount');

        $row = DB::query()
            ->fromSub($perOrderSub, 'order_totals')
            ->selectRaw('COALESCE(SUM(order_revenue), 0) as revenue, COUNT(*) as eligible_orders')
            ->first();

        return [
            'revenue'         => (float) ($row->revenue ?? 0),
            'eligible_orders' => (int) ($row->eligible_orders ?? 0),
        ];
    }
    
    private function getOrdersByStatus($dates, $accountId)
    {
        return DB::table('orders')
            ->join('order_statuses', 'orders.order_status_id', '=', 'order_statuses.id')
            ->where('orders.account_id', $accountId)
            ->whereBetween('orders.created_at', $dates['current'])
            ->whereNull('orders.deleted_at')
            ->select('order_statuses.id', 'order_statuses.title', DB::raw('count(*) as count'))
            ->groupBy('order_statuses.id', 'order_statuses.title')
            ->get()
            ->map(fn ($row) => (object) [
                'status_id' => (int) $row->id,
                'status'    => OverviewLabels::orderStatus($row->id, $row->title),
                'count'     => $row->count,
            ]);
    }
    
    private function getRevenueByDay($dates, $accountId)
    {
        return $this->getRevenueQuery($dates['current'], $accountId)
            ->select(
                DB::raw('DATE('.DateRangeNormalizer::localSql('orders.created_at', ...$dates['current']).') as date'),
                DB::raw('SUM(order_pva.price * order_pva.quantity) as revenue'),
                DB::raw('COUNT(DISTINCT orders.id) as orders_count')
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get();
    }
    
    private function getTopSellingProducts($dates, $accountId)
    {
        return $this->getRevenueQuery($dates['current'], $accountId)
            ->join('product_variation_attribute', 'order_pva.product_variation_attribute_id', '=', 'product_variation_attribute.id')
            ->join('products', 'product_variation_attribute.product_id', '=', 'products.id')
            ->select(
                'products.id',
                'products.title as name',
                DB::raw('SUM(order_pva.quantity) as quantity_sold'),
                DB::raw('SUM(order_pva.price * order_pva.quantity) as revenue')
            )
            ->groupBy('products.id', 'products.title')
            ->orderByDesc('quantity_sold')
            ->limit(5)
            ->get();
    }
    
    private function getRecentOrders($dates, $accountId)
    {
        return Order::with(['customer', 'orderStatus'])
            ->where('account_id', $accountId)
            ->whereBetween('created_at', $dates['current'])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn($order) => [
                'id'         => $order->id,
                'code'       => $order->code,
                'customer'   => $order->customer?->name ?? 'N/A',
                'amount'     => $order->calculateActivePvasTotalValue(),
                'status_id'  => (int) $order->order_status_id,
                'status'     => OverviewLabels::orderStatus($order->order_status_id, $order->orderStatus?->title) ?? 'N/A',
                'created_at' => $order->created_at->toDateString(),
            ]);
    }

    private function getOrdersByBrand($dates, $accountId)
    {
        return DB::table('orders')
            ->join('brand_source', 'orders.brand_source_id', '=', 'brand_source.id')
            ->join('brands', 'brand_source.brand_id', '=', 'brands.id')
            ->where('orders.account_id', $accountId)
            ->whereBetween('orders.created_at', $dates['current'])
            ->whereNull('orders.deleted_at')
            ->select('brands.title as brand', DB::raw('count(*) as count'))
            ->groupBy('brands.id', 'brands.title')
            ->get();
    }

    private function getOrdersBySource($dates, $accountId)
    {
        return DB::table('orders')
            ->join('brand_source', 'orders.brand_source_id', '=', 'brand_source.id')
            ->join('sources', 'brand_source.source_id', '=', 'sources.id')
            ->where('orders.account_id', $accountId)
            ->whereBetween('orders.created_at', $dates['current'])
            ->whereNull('orders.deleted_at')
            ->select('sources.title as source', DB::raw('count(*) as count'))
            ->groupBy('sources.id', 'sources.title')
            ->get();
    }

    //endregion

    //region Data Fetching (Catalog)
    private function getCatalogData($dates, $accountId): array
    {
        return app(CatalogOverviewService::class)->build($dates, (int) $accountId);
    }

    //endregion

    //region Data Fetching (Reviews)
    private function getCustomerSatisfaction($dates, $accountId)
    {
        $currentAvg = DB::table('review_answers')
            ->join('reviews', 'review_answers.review_id', '=', 'reviews.id')
            ->join('orders', 'reviews.order_id', '=', 'orders.id')
            ->join('review_questions', 'review_answers.review_question_id', '=', 'review_questions.id')
            ->where('orders.account_id', $accountId)
            ->where('review_questions.type', 'stars')
            ->whereBetween('orders.created_at', $dates['current'])
            ->avg('review_answers.answer_value');

        $previousAvg = DB::table('review_answers')
            ->join('reviews', 'review_answers.review_id', '=', 'reviews.id')
            ->join('orders', 'reviews.order_id', '=', 'orders.id')
            ->join('review_questions', 'review_answers.review_question_id', '=', 'review_questions.id')
            ->where('orders.account_id', $accountId)
            ->where('review_questions.type', 'stars')
            ->whereBetween('orders.created_at', $dates['previous'])
            ->avg('review_answers.answer_value');

        return $this->formatMetric($currentAvg, $previousAvg);
    }

    //endregion

    //region Helpers
    private function buildResponse(Request $request, $cacheKey, callable $dataCallback, array $filters = [])
    {
        $dates = $this->getDateRanges($request);
        $accountId = getAccountUser()->account_id;
        $filterKey = $filters ? '_' . md5(json_encode($filters)) : '';
        $verKey = str_starts_with((string) $cacheKey, 'logistics')
            ? '_v' . Cache::get("overview_logistics_ver_{$accountId}", 1)
            : '';

        $fullCacheKey = "overview_v6_{$cacheKey}_{$accountId}{$verKey}_{$dates['current'][0]->toIso8601String()}_{$dates['current'][1]->toIso8601String()}{$filterKey}";

        $data = Cache::remember($fullCacheKey, self::CACHE_TTL, fn() => $dataCallback($dates, $accountId));

        return response()->json([
            'status' => 'success',
            'data'   => $data,
        ]);
    }
    
    private function getDateRanges(Request $request): array
    {
        [$startDate, $endDate] = DateRangeNormalizer::normalize(
            $request->query('start_date') ?: DateRangeNormalizer::today()->subDays(29)->toDateString(),
            $request->query('end_date') ?: DateRangeNormalizer::today()->toDateString(),
            'start_date',
            'end_date',
        );

        [$prevStartDate, $prevEndDate] = DateRangeNormalizer::previous($startDate, $endDate);

        return [
            'current'  => [$startDate, $endDate],
            'previous' => [$prevStartDate, $prevEndDate],
        ];
    }

    private function calculateTrend($current, $previous): float
    {
        if ($previous == 0) {
            return $current > 0 ? 100.0 : 0.0;
        }
        return round((($current - $previous) / $previous) * 100, 2);
    }
    
    private function formatMetric($current, $previous, $isCurrency = false): array
    {
        return [
            'value' => $isCurrency ? round($current, 2) : $current,
            'trend' => $this->calculateTrend($current, $previous),
        ];
    }
    //endregion
}

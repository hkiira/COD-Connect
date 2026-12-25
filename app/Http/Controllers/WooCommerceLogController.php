<?php

namespace App\Http\Controllers;

use App\Jobs\RetryWooCommerceLogsJob;
use App\Models\WooCommerce\OrderLink;
use App\Models\WooCommerce\SyncLog;
use App\Services\WooCommerce\OrderService;
use App\Services\WooCommerce\StatusPusher;
use App\Services\WooCommerce\WooCommerceException;
use App\Support\WooCommerce\StoreResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The WooCommerce activity log of a store, and "Retry" for the failed lines. */
class WooCommerceLogController extends Controller
{
    public function index(Request $request, $id): JsonResponse
    {
        $request->validate([
            'direction' => 'nullable|in:import,push,mapping',
            'status' => 'nullable|in:success,failed,skipped',
            'wc_id' => 'nullable|integer',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);
        $store = StoreResolver::resolve($id);

        $page = SyncLog::where('store_id', $store->id)
            ->when($request->query('direction'), fn ($q, $direction) => $q->where('direction', $direction))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('wc_id'), fn ($q, $wcId) => $q->where('wc_id', (int) $wcId))
            ->when($request->query('date_from'), fn ($q, $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($request->query('date_to'), fn ($q, $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->orderByDesc('id')
            ->paginate((int) $request->query('per_page', 25), ['*'], 'page', (int) $request->query('page', 1));

        return response()->json([
            'statut' => 1,
            'data' => $page->items(),
            'meta' => ['count' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()],
        ]);
    }

    /** Queues a background retry for all failed import/push logs matching the filters. */
    public function retryFailed(Request $request, $id): JsonResponse
    {
        $request->validate([
            'direction' => 'nullable|in:import,push',
            'wc_id' => 'nullable|integer',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
        ]);

        $store = StoreResolver::resolve($id);
        $filters = array_filter([
            'direction' => $request->input('direction'),
            'wc_id' => $request->input('wc_id'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
        ], fn ($v) => $v !== null && $v !== '');

        $count = SyncLog::where('store_id', $store->id)
            ->where('status', 'failed')
            ->whereNotNull('wc_id')
            ->whereIn('direction', ['import', 'push'])
            ->when($filters['direction'] ?? null, fn ($q, $direction) => $q->where('direction', $direction))
            ->when($filters['wc_id'] ?? null, fn ($q, $wcId) => $q->where('wc_id', (int) $wcId))
            ->when($filters['date_from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['date_to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->count();

        RetryWooCommerceLogsJob::dispatch(
            storeId: (int) $store->id,
            filters: $filters,
            actorAccountUserId: getAccountUser()?->id ? (int) getAccountUser()->id : null,
        );

        return response()->json([
            'statut' => 1,
            'message' => "Retry queued for {$count} failed log(s).",
            'queued_count' => $count,
        ], 202);
    }

    /** Repeats a failed import or push. A success makes the line stop being offered for retry. */
    public function retry(StatusPusher $pusher, $id, $logId): JsonResponse
    {
        $store = StoreResolver::resolve($id);
        $log = SyncLog::where('store_id', $store->id)->findOrFail($logId);

        if ($log->status !== 'failed' || ! $log->wc_id || ! in_array($log->direction, ['push', 'import'], true)) {
            return response()->json(['statut' => 0, 'message' => 'Only a failed import or push can be retried.'], 422);
        }

        try {
            if ($log->direction === 'push') {
                $link = OrderLink::where('store_id', $store->id)->where('wc_order_id', $log->wc_id)->first();
                if (! $link) {
                    return response()->json(['statut' => 0, 'message' => 'This WooCommerce order has not been imported.'], 404);
                }
                $result = $pusher->push($link);
            } else {
                $result = (new OrderService($store))->import([['wc_order_id' => $log->wc_id]])[0];
                if (! $result['success'] && ! ($result['skipped'] ?? false)) {
                    return response()->json(['statut' => 0, 'message' => $result['message']], 422);
                }
            }
        } catch (WooCommerceException $e) {
            return response()->json(['statut' => 0, 'message' => $e->getMessage()], 502);
        }

        // the retry left its own line in the log; the failed one is closed so it is not offered again
        $log->update(['status' => 'skipped', 'message' => $log->message . ' (retried)']);

        return response()->json(['statut' => 1, 'message' => $result['message']]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Jobs\BatchImportWooCommerceOrdersJob;
use App\Models\CityAlias;
use App\Models\ProductVariationAttribute;
use App\Models\WooCommerce\OrderLink;
use App\Models\WooCommerce\OrderQuarantine;
use App\Models\WooCommerce\Store;
use App\Models\WooCommerce\SyncLog;
use App\Models\WooCommerce\VariationLink;
use App\Services\CityAliasResolver;
use App\Services\WooCommerce\OrderService;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceException;
use App\Support\Orders\OrderOwnership;
use App\Support\WooCommerce\StoreResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * WooCommerce orders: list, details and import.
 *
 * Two sets of routes reach it. `wc/stores/{id}/orders...` names the store. The older `wc-orders...` routes (still
 * used by screens that predate multi-store) take an optional `store_id` and otherwise use the account's first
 * active store. The work itself is in App\Services\WooCommerce\OrderService.
 */
class WooCommerceOrderController extends Controller
{
    // ---- store-scoped routes ------------------------------------------------

    public function listForStore(Request $request, $id): JsonResponse
    {
        $request->validate([
            'status' => 'nullable|string|max:40',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:100',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'match_filter' => 'nullable|in:all,ready,unmatched,needs_city_mapping',
        ]);

        $store = StoreResolver::resolve($id);
        $status = (string) $request->query('status', ($store->import_statuses[0] ?? 'processing'));
        $perPage = (int) $request->query('per_page', 10);
        $page = (int) $request->query('page', 1);

        try {
            $result = (new OrderService($store))->list(
                $status,
                $perPage,
                $page,
                $request->query('search'),
                $request->query('date_from'),
                $request->query('date_to'),
                $request->query('match_filter'),
            );
        } catch (WooCommerceException $e) {
            return $this->failed($e, 'Failed to fetch orders from WooCommerce.');
        }

        return response()->json([
            'statut' => 1,
            'data' => $result['data'],
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'status' => $status,
                'count' => $result['total'],
                'total_pages' => $result['total_pages'] ?? 1,
                'counts' => $result['counts'] ?? [],
            ],
        ]);
    }

    public function showForStore($id, $wcOrderId): JsonResponse
    {
        $store = StoreResolver::resolve($id);

        try {
            return response()->json(['statut' => 1, 'data' => (new OrderService($store))->show((int) $wcOrderId)]);
        } catch (WooCommerceException $e) {
            return response()->json(['statut' => 0, 'message' => 'Order not found.'], 404);
        }
    }

    public function importForStore(Request $request, $id): JsonResponse
    {
        $request->validate([
            'orders' => 'required|array|min:1|max:100',
            'orders.*.wc_order_id' => 'required|integer|min:1',
            'orders.*.warehouse_id' => 'nullable|integer',
            'orders.*.brand_source_id' => 'nullable|integer',
            'orders.*.payment_type_id' => 'nullable|integer',
            'orders.*.payment_method_id' => 'nullable|integer',
            'orders.*.city_id' => 'nullable|integer',
            'orders.*.force_import' => 'sometimes|boolean',
            'wc_update_status' => 'nullable|string|max:40',
        ]);

        return $this->runImport(StoreResolver::resolve($id), $request);
    }

    public function importBatchForStore(Request $request, $id): JsonResponse
    {
        $request->validate([
            'orders' => 'required|array|min:1|max:500',
            'orders.*.wc_order_id' => 'required|integer|min:1',
            'orders.*.warehouse_id' => 'nullable|integer',
            'orders.*.brand_source_id' => 'nullable|integer',
            'orders.*.payment_type_id' => 'nullable|integer',
            'orders.*.payment_method_id' => 'nullable|integer',
            'orders.*.city_id' => 'nullable|integer',
            'orders.*.force_import' => 'sometimes|boolean',
            'wc_update_status' => 'nullable|string|max:40',
        ]);

        $store = StoreResolver::resolve($id);
        $orders = $request->input('orders');

        BatchImportWooCommerceOrdersJob::dispatch(
            storeId: (int) $store->id,
            orders: $orders,
            wcUpdateStatus: $request->input('wc_update_status'),
            actorAccountUserId: getAccountUser()?->id ? (int) getAccountUser()->id : null,
        );

        return response()->json([
            'statut' => 1,
            'message' => 'Batch import queued.',
            'count' => count($orders),
        ], 202);
    }

    public function quarantinedForStore(Request $request, $id): JsonResponse
    {
        $request->validate([
            'reason' => 'nullable|string|max:40',
            'resolved' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $store = StoreResolver::resolve($id);
        $perPage = (int) $request->query('per_page', 25);
        $page = (int) $request->query('page', 1);

        $query = OrderQuarantine::with('resolvedCity:id,title')
            ->where('store_id', $store->id)
            ->when($request->query('reason'), fn ($q, $reason) => $q->where('reason', $reason))
            ->when(
                $request->has('resolved'),
                fn ($q) => $request->boolean('resolved') ? $q->whereNotNull('resolved_at') : $q->whereNull('resolved_at'),
                fn ($q) => $q->whereNull('resolved_at')
            )
            ->orderByDesc('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'statut' => 1,
            'data' => $paginator->items(),
            'meta' => [
                'count' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
            ],
        ]);
    }

    public function resolveQuarantined(Request $request, $id, $quarantineId): JsonResponse
    {
        $request->validate([
            'city_id' => 'nullable|integer|exists:cities,id',
            'save_alias' => 'sometimes|boolean',
            'alias' => 'nullable|string|max:150',
            'force_import' => 'sometimes|boolean',
        ]);

        $store = StoreResolver::resolve($id);
        $quarantine = OrderQuarantine::where('store_id', $store->id)->findOrFail($quarantineId);

        $cityId = $request->filled('city_id') ? (int) $request->input('city_id') : null;

        if ($cityId && $request->boolean('save_alias')) {
            $rawAlias = trim((string) ($request->input('alias') ?: $quarantine->raw_city));
            $normalized = CityAliasResolver::normalize($rawAlias);
            if ($normalized !== '') {
                $exists = CityAlias::where('normalized_alias', $normalized)
                    ->where(function ($q) use ($store) {
                        $q->where('account_id', $store->account_id)->orWhereNull('account_id');
                    })
                    ->exists();

                if (! $exists) {
                    CityAlias::create([
                        'account_id' => (int) $store->account_id,
                        'city_id' => $cityId,
                        'alias' => $rawAlias,
                        'normalized_alias' => $normalized,
                    ]);
                }
            }
        }

        $input = ['wc_order_id' => (int) $quarantine->wc_order_id];
        if ($cityId) {
            $input['city_id'] = $cityId;
        }
        if ($request->boolean('force_import')) {
            $input['force_import'] = true;
        }

        $result = (new OrderService($store))->import([$input])[0] ?? null;

        if ($result && (($result['success'] ?? false) || ($result['skipped'] ?? false))) {
            $quarantine->update([
                'resolved_city_id' => $cityId ?? $quarantine->resolved_city_id,
                'resolved_at' => now(),
            ]);

            return response()->json([
                'statut' => 1,
                'message' => $result['message'] ?? 'Quarantined order resolved and imported.',
                'result' => $result,
            ]);
        }

        return response()->json([
            'statut' => 0,
            'message' => $result['message'] ?? 'Failed to resolve quarantined order.',
            'result' => $result,
        ], 422);
    }

    public function updateWcStatus(Request $request, $id): JsonResponse
    {
        $request->validate([
            'wc_order_ids' => 'required|array|min:1|max:50',
            'wc_order_ids.*' => 'integer|min:1',
            'status' => 'required|string|max:40',
        ]);

        $store = StoreResolver::resolve($id);
        $client = WooCommerceClient::fromStore($store);
        $status = (string) $request->input('status');

        $results = [];
        foreach ($request->input('wc_order_ids') as $wcOrderId) {
            try {
                $client->updateOrderStatus((int) $wcOrderId, $status);

                OrderLink::where('store_id', $store->id)
                    ->where('wc_order_id', $wcOrderId)
                    ->update(['last_wc_status' => $status]);

                SyncLog::record($store, 'order', 'status_update', 'success', "Statut WooCommerce changé à '{$status}'", [
                    'wc_order_id' => (int) $wcOrderId,
                    'status' => $status,
                ]);

                $results[] = ['wc_order_id' => (int) $wcOrderId, 'success' => true];
            } catch (\Throwable $e) {
                SyncLog::record($store, 'order', 'status_update', 'failed', "Échec mise à jour statut WooCommerce: " . $e->getMessage(), [
                    'wc_order_id' => (int) $wcOrderId,
                    'error' => $e->getMessage(),
                ]);

                $results[] = ['wc_order_id' => (int) $wcOrderId, 'success' => false, 'error' => $e->getMessage()];
            }
        }

        $succeeded = collect($results)->where('success', true)->count();

        return response()->json([
            'statut' => $succeeded > 0 ? 1 : 0,
            'message' => "{$succeeded} sur " . count($results) . " commande(s) mise(s) à jour avec succès vers '{$status}'.",
            'results' => $results,
        ]);
    }

    // ---- routes that predate multi-store -----------------------------------

    public function getOrdersByStatus(Request $request): JsonResponse
    {
        return $this->listForStore($request, $this->legacyStoreId($request));
    }

    public function showOrder(Request $request, $id): JsonResponse
    {
        return $this->showForStore($this->legacyStoreId($request), $id);
    }

    public function importOrders(Request $request): JsonResponse
    {
        $request->validate([
            'orders' => 'required|array|min:1|max:100',
            'orders.*.wc_order_id' => 'required|integer|min:1',
            'orders.*.warehouse_id' => 'nullable|integer',
            'orders.*.brand_source_id' => 'nullable|integer',
            'orders.*.payment_type_id' => 'nullable|integer',
            'orders.*.payment_method_id' => 'nullable|integer',
            'orders.*.city_id' => 'nullable|integer',
            'wc_update_status' => 'nullable|string|max:40',
        ]);

        return $this->runImport(StoreResolver::resolve($this->legacyStoreId($request)), $request);
    }

    /** Links a WooCommerce variation to a CodConnect one (the order screens' "Sync" button). */
    public function syncProduct(Request $request): JsonResponse
    {
        $request->validate([
            'wc_variation_id' => 'required|integer|min:1',
            'wc_product_id' => 'nullable|integer|min:0',
            'system_pva_id' => 'required|integer',
        ]);

        if (! OrderOwnership::ownsProductVariation($request->system_pva_id)) {
            return response()->json(['statut' => 0, 'message' => 'System product variation not found.'], 404);
        }

        $store = StoreResolver::resolve($this->legacyStoreId($request));
        $pva = ProductVariationAttribute::find($request->system_pva_id);

        VariationLink::updateOrCreate(
            ['store_id' => $store->id, 'wc_product_id' => (int) $request->input('wc_product_id', 0), 'wc_variation_id' => (int) $request->wc_variation_id],
            ['account_id' => $store->account_id, 'product_variation_attribute_id' => $pva->id, 'source' => 'manual']
        );
        SyncLog::record($store, 'mapping', 'variation', 'success', 'Variation linked', ['entity_id' => $pva->id, 'wc_id' => (int) $request->wc_variation_id]);

        // the older screens still read the id from the variation's meta
        $meta = is_array($pva->meta) ? $pva->meta : [];
        if (! collect($meta)->contains(fn ($item) => isset($item['id']) && (int) $item['id'] === (int) $request->wc_variation_id)) {
            $meta[] = ['id' => (int) $request->wc_variation_id];
            $pva->meta = $meta;
            $pva->save();
        }

        return response()->json(['statut' => 1, 'message' => 'Product synced successfully.', 'pva' => $pva]);
    }

    // ---- helpers ------------------------------------------------------------

    private function legacyStoreId(Request $request): ?int
    {
        $id = $request->query('store_id', $request->input('store_id'));

        return $id === null || $id === '' ? null : (int) $id;
    }

    private function runImport(Store $store, Request $request): JsonResponse
    {
        try {
            $actorId = getAccountUser()?->id;
            $results = \App\Services\Notifications\OrderNotificationContext::batch(
                function () use ($store, $request) {
                    $imported = (new OrderService($store))->import($request->input('orders'), $request->input('wc_update_status'));
                    foreach ($imported as $item) {
                        if (($item['success'] ?? false) && ! empty($item['system_order_id'])) {
                            \App\Services\Notifications\OrderNotificationContext::recordExternalOrderCreated(
                                orderId: (int) $item['system_order_id'],
                                accountId: (int) $store->account_id,
                                sourceKey: 'woocommerce',
                                sourceLabel: $store->name ?: 'WooCommerce',
                            );
                        }
                    }

                    return $imported;
                },
                excludeActorId: $actorId ? (int) $actorId : null,
                external: false,
                source: 'woocommerce',
            );
        } catch (\Throwable $e) {
            Log::error('WooCommerce import: ' . $e->getMessage());

            return response()->json(['statut' => 0, 'message' => 'An error occurred during import.'], 500);
        }

        $ok = collect($results)->where('success', true)->count();

        return response()->json([
            'statut' => $ok > 0 ? 1 : 0,
            'message' => "{$ok} of " . count($results) . ' orders imported successfully.',
            'results' => $results,
        ]);
    }

    private function failed(WooCommerceException $e, string $message): JsonResponse
    {
        return response()->json(['statut' => 0, 'message' => $message, 'error' => $e->getMessage()], 502);
    }
}

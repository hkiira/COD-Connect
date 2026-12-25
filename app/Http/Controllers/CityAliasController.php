<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\CityAlias;
use App\Models\WooCommerce\OrderQuarantine;
use App\Models\WooCommerce\Store;
use App\Services\CityAliasResolver;
use App\Services\WooCommerce\OrderService;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * CRUD for city aliases used to normalize FR/AR/Darija city strings into canonical cities.id.
 * Global aliases (account_id = null) are read-only for accounts.
 */
class CityAliasController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:150',
            'city_id' => 'nullable|integer',
            'locale' => 'nullable|string|max:10',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $accountId = (int) getAccountUser()->account_id;
        $perPage = (int) $request->query('per_page', 25);
        $page = (int) $request->query('page', 1);

        $query = CityAlias::with('city:id,title')
            ->visibleTo($accountId)
            ->when($request->query('city_id'), fn ($q, $cityId) => $q->where('city_id', (int) $cityId))
            ->when($request->query('locale'), fn ($q, $locale) => $q->where('locale', $locale))
            ->when($request->query('search'), function ($q, $search) {
                $norm = CityAliasResolver::normalize((string) $search);
                $q->where(function ($sub) use ($search, $norm) {
                    $sub->where('alias', 'like', "%{$search}%");
                    if ($norm !== '') {
                        $sub->orWhere('normalized_alias', 'like', "%{$norm}%");
                    }
                    $sub->orWhereHas('city', fn ($c) => $c->where('title', 'like', "%{$search}%"));
                });
            })
            ->orderByRaw('CASE WHEN account_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('alias');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $data = collect($paginator->items())->map(fn (CityAlias $alias) => $this->formatAlias($alias))->values();

        return response()->json([
            'statut' => 1,
            'data' => $data,
            'meta' => [
                'count' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'city_id' => 'required|integer|exists:cities,id',
            'alias' => 'required|string|max:150',
            'locale' => 'nullable|string|max:10',
            'retry_quarantined' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['statut' => 0, 'data' => $validator->errors()], 422);
        }

        $accountId = (int) getAccountUser()->account_id;
        $aliasText = trim((string) $request->input('alias'));
        $normalized = CityAliasResolver::normalize($aliasText);

        if ($normalized === '') {
            return response()->json(['statut' => 0, 'message' => 'Alias must contain at least one letter or digit.'], 422);
        }

        $exists = CityAlias::where('normalized_alias', $normalized)
            ->where(function ($q) use ($accountId) {
                $q->where('account_id', $accountId)->orWhereNull('account_id');
            })
            ->exists();

        if ($exists) {
            return response()->json(['statut' => 0, 'message' => 'This city alias already exists.'], 422);
        }

        $alias = CityAlias::create([
            'account_id' => $accountId,
            'city_id' => (int) $request->input('city_id'),
            'alias' => $aliasText,
            'normalized_alias' => $normalized,
            'locale' => $request->input('locale') ?: null,
        ]);

        $alias->load('city:id,title');

        $response = [
            'statut' => 1,
            'data' => $this->formatAlias($alias),
        ];

        if ($request->boolean('retry_quarantined')) {
            $retryInfo = $this->retryMatchingQuarantined($accountId, $normalized, (int) $alias->city_id);
            $response['retried'] = $retryInfo['retried'];
            $response['retry_results'] = $retryInfo['results'];
        }

        return response()->json($response, 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $accountId = (int) getAccountUser()->account_id;
        $alias = CityAlias::findOrFail($id);

        if ($alias->account_id === null) {
            return response()->json(['statut' => 0, 'message' => 'Global city aliases cannot be modified.'], 403);
        }

        if ((int) $alias->account_id !== $accountId) {
            return response()->json(['statut' => 0, 'message' => 'City alias not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'city_id' => 'sometimes|required|integer|exists:cities,id',
            'alias' => 'sometimes|required|string|max:150',
            'locale' => 'nullable|string|max:10',
        ]);

        if ($validator->fails()) {
            return response()->json(['statut' => 0, 'data' => $validator->errors()], 422);
        }

        $updates = [];

        if ($request->has('city_id')) {
            $updates['city_id'] = (int) $request->input('city_id');
        }

        if ($request->has('locale')) {
            $updates['locale'] = $request->input('locale') ?: null;
        }

        if ($request->has('alias')) {
            $aliasText = trim((string) $request->input('alias'));
            $normalized = CityAliasResolver::normalize($aliasText);

            if ($normalized === '') {
                return response()->json(['statut' => 0, 'message' => 'Alias must contain at least one letter or digit.'], 422);
            }

            $exists = CityAlias::where('id', '!=', $alias->id)
                ->where('normalized_alias', $normalized)
                ->where(function ($q) use ($accountId) {
                    $q->where('account_id', $accountId)->orWhereNull('account_id');
                })
                ->exists();

            if ($exists) {
                return response()->json(['statut' => 0, 'message' => 'This city alias already exists.'], 422);
            }

            $updates['alias'] = $aliasText;
            $updates['normalized_alias'] = $normalized;
        }

        if ($updates) {
            $alias->update($updates);
        }

        $alias->load('city:id,title');

        return response()->json([
            'statut' => 1,
            'data' => $this->formatAlias($alias),
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $accountId = (int) getAccountUser()->account_id;
        $alias = CityAlias::findOrFail($id);

        if ($alias->account_id === null) {
            return response()->json(['statut' => 0, 'message' => 'Global city aliases cannot be deleted.'], 403);
        }

        if ((int) $alias->account_id !== $accountId) {
            return response()->json(['statut' => 0, 'message' => 'City alias not found.'], 404);
        }

        $alias->delete();

        return response()->json(['statut' => 1]);
    }

    private function formatAlias(CityAlias $alias): array
    {
        return [
            'id' => $alias->id,
            'account_id' => $alias->account_id,
            'city_id' => $alias->city_id,
            'city' => $alias->city ? ['id' => $alias->city->id, 'title' => $alias->city->title] : null,
            'alias' => $alias->alias,
            'normalized_alias' => $alias->normalized_alias,
            'locale' => $alias->locale,
            'is_global' => $alias->account_id === null,
            'created_at' => $alias->created_at?->toIso8601String(),
        ];
    }

    /**
     * Retries unresolved quarantined WooCommerce orders whose raw_city now maps via this alias.
     *
     * @return array{retried: int, results: array<int, array<string, mixed>>}
     */
    private function retryMatchingQuarantined(int $accountId, string $normalizedAlias, int $cityId): array
    {
        $quarantined = AccountContext::run($accountId, function () use ($accountId) {
            return OrderQuarantine::where('account_id', $accountId)
                ->whereNull('resolved_at')
                ->where('reason', OrderQuarantine::REASON_NEEDS_CITY_MAPPING)
                ->get();
        });

        $matching = $quarantined->filter(function (OrderQuarantine $q) use ($normalizedAlias, $cityId, $accountId) {
            $raw = (string) ($q->raw_city ?? '');
            if ($raw === '') {
                return false;
            }

            if (CityAliasResolver::normalize($raw) === $normalizedAlias) {
                return true;
            }

            return CityAliasResolver::resolve($raw, $accountId) === $cityId;
        });

        if ($matching->isEmpty()) {
            return ['retried' => 0, 'results' => []];
        }

        $results = [];
        $grouped = $matching->groupBy('store_id');

        foreach ($grouped as $storeId => $rows) {
            $store = Store::withoutGlobalScopes()
                ->where('account_id', $accountId)
                ->find($storeId);

            if (! $store) {
                continue;
            }

            $inputs = $rows->map(fn (OrderQuarantine $q) => [
                'wc_order_id' => (int) $q->wc_order_id,
                'city_id' => $cityId,
            ])->values()->all();

            try {
                $imported = (new OrderService($store))->import($inputs);
                foreach ($imported as $item) {
                    $results[] = $item;
                    if (($item['success'] ?? false) || ($item['skipped'] ?? false)) {
                        $row = $rows->firstWhere('wc_order_id', (int) $item['wc_order_id']);
                        $row?->update([
                            'resolved_city_id' => $cityId,
                            'resolved_at' => now(),
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("CityAliasController retry failed for store {$storeId}: " . $e->getMessage());
            }
        }

        return [
            'retried' => count($results),
            'results' => $results,
        ];
    }
}

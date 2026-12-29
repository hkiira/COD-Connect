<?php

namespace App\Services;

use App\Http\Controllers\DefaultCodeController;
use App\Models\AccountUser;
use App\Models\CycleCountLine;
use App\Models\CycleCountSession;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\MouvementType;
use App\Models\ProductVariationAttribute;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Support\StockGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CycleCountService
{
    public function __construct(
        private readonly StockMovementService $movementService,
        private readonly WarehouseTransferService $transferService
    ) {
    }

    private function jsonError(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(array_merge([
            'statut' => 0,
            'status' => 'error',
            'code' => $code,
            'message' => $message,
        ], $extra), $status));
    }

    private function generateSessionCode(int $accountId): string
    {
        $prefix = 'CC-' . now()->format('Ymd') . '-';
        for ($i = 0; $i < 10; $i++) {
            $candidate = $prefix . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
            if (!CycleCountSession::withTrashed()->where('account_id', $accountId)->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix . strtoupper(substr(uniqid(), -6));
    }

    private function generateMouvementCode(int $accountId): string
    {
        return DefaultCodeController::getAccountCode('Mouvement', $accountId)
            ?? ('ADJ-' . $accountId . '-' . now()->format('YmdHis') . '-' . strtoupper(substr(uniqid(), -4)));
    }

    private function formatUser(?AccountUser $accountUser): ?array
    {
        if (!$accountUser || !$accountUser->user) {
            return null;
        }
        $u = $accountUser->user;
        $fullName = trim(($u->firstname ?? '') . ' ' . ($u->lastname ?? ''));
        if ($fullName === '') {
            $fullName = (string) ($u->name ?? ('User #' . $u->id));
        }

        return [
            'id' => (int) $u->id,
            'account_user_id' => (int) $accountUser->id,
            'name' => $fullName,
        ];
    }

    private function variationLabel(?ProductVariationAttribute $pva): string
    {
        if (!$pva || !$pva->variationAttribute) {
            return $pva?->code ?: 'Standard';
        }

        $parts = [];
        foreach ($pva->variationAttribute->childVariationAttributes ?? [] as $childVa) {
            $attr = $childVa->attribute;
            if (!$attr) {
                continue;
            }
            $type = $attr->typeAttribute?->title;
            $val = $attr->title;
            if ($val) {
                $parts[] = $type ? "{$type}: {$val}" : $val;
            }
        }

        return $parts !== [] ? implode(' · ', $parts) : ($pva->code ?: 'Standard');
    }

    private function findSessionOrFail(int $id, int $accountId, bool $lock = false): CycleCountSession
    {
        $query = CycleCountSession::where('account_id', $accountId)->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $session = $query->first();

        if (!$session) {
            $this->jsonError(404, 'CYCLE_COUNT_NOT_FOUND', "Session d'inventaire introuvable pour ce compte.");
        }

        return $session;
    }

    private function resolveRootWarehouseId(int $warehouseId, int $accountId): int
    {
        $all = Warehouse::where('account_id', $accountId)->get(['id', 'warehouse_id', 'warehouse_type_id'])->keyBy('id');
        $cur = $warehouseId;
        $visited = [];
        while (isset($all[$cur]) && !isset($visited[$cur])) {
            $visited[$cur] = true;
            $node = $all[$cur];
            if ((int) $node->warehouse_type_id === 1 || $node->warehouse_id === null) {
                return (int) $node->id;
            }
            $cur = (int) $node->warehouse_id;
        }

        return $warehouseId;
    }

    private function baseAccountPvaQuery(int $accountId)
    {
        return DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->where(function ($q) use ($accountId) {
                $q->whereIn('p.account_user_id', function ($sub) use ($accountId) {
                    $sub->select('id')->from('account_user')->where('account_id', $accountId);
                })->orWhereExists(function ($sub) use ($accountId) {
                    $sub->selectRaw('1')
                        ->from('account_product as ap')
                        ->where('ap.account_id', $accountId)
                        ->whereColumn('ap.product_id', 'p.id');
                });
            });
    }

    private function resolveScopePvaIds(int $accountId, int $operationalWarehouseId, string $scopeType, array $filters): array
    {
        if ($scopeType === 'barcode') {
            $explicitIds = array_values(array_unique(array_filter(array_map('intval', $filters['pva_ids'] ?? []))));
            if ($explicitIds === []) {
                return [];
            }
            return $this->baseAccountPvaQuery($accountId)
                ->whereIn('pva.id', $explicitIds)
                ->pluck('pva.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $query = $this->baseAccountPvaQuery($accountId);

        if ($scopeType === 'selected') {
            $pvaIds = array_values(array_unique(array_filter(array_map('intval', $filters['pva_ids'] ?? []))));
            if ($pvaIds === []) {
                throw ValidationException::withMessages(['pva_ids' => 'Sélectionnez au moins un article.']);
            }
            $query->whereIn('pva.id', $pvaIds);
        } elseif ($scopeType === 'category') {
            $catIds = array_values(array_unique(array_filter(array_map('intval', $filters['category_ids'] ?? []))));
            if ($catIds === []) {
                throw ValidationException::withMessages(['category_ids' => 'Sélectionnez au moins une catégorie.']);
            }
            $query->whereExists(function ($sub) use ($accountId, $catIds) {
                $sub->selectRaw('1')
                    ->from('account_product as ap')
                    ->join('taxonomy_product as tp', 'tp.account_product_id', '=', 'ap.id')
                    ->whereColumn('ap.product_id', 'p.id')
                    ->where('ap.account_id', $accountId)
                    ->whereNull('tp.deleted_at')
                    ->whereIn('tp.taxonomy_id', $catIds);
            });
        } elseif ($scopeType === 'brand') {
            $brandIds = array_values(array_unique(array_filter(array_map('intval', $filters['brand_ids'] ?? []))));
            if ($brandIds === []) {
                throw ValidationException::withMessages(['brand_ids' => 'Sélectionnez au moins une marque.']);
            }
            $query->whereExists(function ($sub) use ($accountId, $brandIds) {
                $sub->selectRaw('1')
                    ->from('product_brand_source as pbs')
                    ->join('brand_source as bs', 'bs.id', '=', 'pbs.brand_source_id')
                    ->whereColumn('pbs.product_id', 'p.id')
                    ->where('bs.account_id', $accountId)
                    ->whereNull('pbs.deleted_at')
                    ->whereIn('bs.brand_id', $brandIds);
            });
        }

        if (!empty($filters['only_in_stock']) && $scopeType !== 'selected') {
            $query->whereExists(function ($sub) use ($operationalWarehouseId) {
                $sub->selectRaw('1')
                    ->from('warehouse_pva as wp')
                    ->whereColumn('wp.product_variation_attribute_id', 'pva.id')
                    ->where('wp.warehouse_id', $operationalWarehouseId)
                    ->where('wp.quantity', '!=', 0);
            });
        }

        return $query
            ->orderBy('p.title', 'asc')
            ->orderBy('pva.id', 'asc')
            ->pluck('pva.id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function recomputeSessionSummary(CycleCountSession $session): array
    {
        $agg = DB::table('cycle_count_lines')
            ->where('session_id', $session->id)
            ->selectRaw('
                COUNT(*) as total_items,
                SUM(CASE WHEN counted_quantity IS NOT NULL THEN 1 ELSE 0 END) as counted_items,
                SUM(CASE WHEN counted_quantity IS NOT NULL AND ABS(COALESCE(variance_quantity, 0)) > 0.0001 THEN 1 ELSE 0 END) as variance_items,
                COALESCE(SUM(CASE WHEN counted_quantity IS NOT NULL AND variance_quantity > 0 THEN variance_quantity ELSE 0 END), 0) as positive_variance_qty,
                COALESCE(SUM(CASE WHEN counted_quantity IS NOT NULL AND variance_quantity < 0 THEN variance_quantity ELSE 0 END), 0) as negative_variance_qty,
                COALESCE(SUM(CASE WHEN counted_quantity IS NOT NULL THEN variance_quantity ELSE 0 END), 0) as net_variance_qty,
                COALESCE(SUM(CASE WHEN counted_quantity IS NOT NULL THEN variance_value ELSE 0 END), 0) as variance_value
            ')
            ->first();

        $totalItems = (int) ($agg->total_items ?? 0);
        $countedItems = (int) ($agg->counted_items ?? 0);
        $varianceItems = (int) ($agg->variance_items ?? 0);
        $posQty = round((float) ($agg->positive_variance_qty ?? 0), 2);
        $negQty = round((float) ($agg->negative_variance_qty ?? 0), 2);
        $netQty = round((float) ($agg->net_variance_qty ?? 0), 2);
        $varVal = round((float) ($agg->variance_value ?? 0), 2);

        $session->update([
            'total_items' => $totalItems,
            'counted_items' => $countedItems,
            'variance_items' => $varianceItems,
            'net_variance_qty' => $netQty,
            'variance_value' => $varVal,
        ]);

        return [
            'total_items' => $totalItems,
            'counted_items' => $countedItems,
            'uncounted_items' => max(0, $totalItems - $countedItems),
            'variance_items' => $varianceItems,
            'positive_variance_qty' => $posQty,
            'negative_variance_qty' => $negQty,
            'net_variance_qty' => $netQty,
            'variance_value' => $varVal,
            'accuracy_pct' => $countedItems > 0
                ? round((($countedItems - $varianceItems) / $countedItems) * 100, 1)
                : null,
        ];
    }

    private function formatLine(CycleCountLine $line, ?array $actors = null): array
    {
        $pva = $line->productVariationAttribute;
        $countedByUser = $actors !== null && $line->counted_by
            ? $this->formatUser($actors[$line->counted_by] ?? null)
            : null;

        return [
            'id' => (int) $line->id,
            'session_id' => (int) $line->session_id,
            'pva_id' => (int) $line->product_variation_attribute_id,
            'warehouse_pva_id' => $line->warehouse_pva_id ? (int) $line->warehouse_pva_id : null,
            'product_id' => $pva?->product?->id ? (int) $pva->product->id : null,
            'product_title' => $pva?->product?->title ?? ('Article #' . $line->product_variation_attribute_id),
            'product_reference' => $pva?->product?->reference,
            'pva_code' => $pva?->code,
            'barcode' => $pva?->barcode,
            'variation' => $this->variationLabel($pva),
            'expected_quantity' => round((float) $line->expected_quantity, 2),
            'counted_quantity' => $line->counted_quantity !== null ? round((float) $line->counted_quantity, 2) : null,
            'variance_quantity' => $line->variance_quantity !== null ? round((float) $line->variance_quantity, 2) : null,
            'unit_cost' => round((float) $line->unit_cost, 4),
            'cost_source' => (string) $line->cost_source,
            'variance_value' => $line->variance_value !== null ? round((float) $line->variance_value, 2) : null,
            'reason' => $line->reason,
            'counted_by' => $countedByUser,
            'counted_at' => $line->counted_at?->toISOString(),
            'posted_delta' => $line->posted_delta !== null ? round((float) $line->posted_delta, 2) : null,
            'stock_before_post' => $line->stock_before_post !== null ? round((float) $line->stock_before_post, 2) : null,
            'stock_after_post' => $line->stock_after_post !== null ? round((float) $line->stock_after_post, 2) : null,
        ];
    }

    private function formatHeader(CycleCountSession $session): array
    {
        return [
            'id' => (int) $session->id,
            'code' => (string) $session->code,
            'warehouse_id' => (int) $session->warehouse_id,
            'warehouse_title' => $session->warehouse?->title ?? ('Warehouse #' . $session->warehouse_id),
            'operational_warehouse_id' => (int) $session->operational_warehouse_id,
            'operational_warehouse_title' => $session->operationalWarehouse?->title ?? ('Rayon #' . $session->operational_warehouse_id),
            'scope_type' => (string) $session->scope_type,
            'scope_filters' => $session->scope_filters ?? [],
            'status' => (string) $session->status,
            'notes' => $session->notes,
            'started_by' => $this->formatUser($session->startedByUser),
            'started_at' => $session->started_at?->toISOString(),
            'approved_by' => $this->formatUser($session->approvedByUser),
            'approved_at' => $session->approved_at?->toISOString(),
            'cancelled_by' => $this->formatUser($session->cancelledByUser),
            'cancelled_at' => $session->cancelled_at?->toISOString(),
            'posted_mouvement_in_id' => $session->posted_mouvement_in_id ? (int) $session->posted_mouvement_in_id : null,
            'posted_mouvement_out_id' => $session->posted_mouvement_out_id ? (int) $session->posted_mouvement_out_id : null,
            'total_items' => (int) $session->total_items,
            'counted_items' => (int) $session->counted_items,
            'variance_items' => (int) $session->variance_items,
            'net_variance_qty' => round((float) $session->net_variance_qty, 2),
            'variance_value' => round((float) $session->variance_value, 2),
            'created_at' => $session->created_at?->toISOString(),
            'updated_at' => $session->updated_at?->toISOString(),
        ];
    }

    public function list(int $accountId, array $filters = []): array
    {
        $baseQuery = CycleCountSession::where('account_id', $accountId);

        $rawCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $totalVarianceValue = (float) (clone $baseQuery)
            ->where('status', CycleCountSession::STATUS_POSTED)
            ->sum('variance_value');

        $summary = [
            'in_progress' => (int) ($rawCounts[CycleCountSession::STATUS_IN_PROGRESS] ?? 0),
            'review' => (int) ($rawCounts[CycleCountSession::STATUS_REVIEW] ?? 0),
            'posted' => (int) ($rawCounts[CycleCountSession::STATUS_POSTED] ?? 0),
            'cancelled' => (int) ($rawCounts[CycleCountSession::STATUS_CANCELLED] ?? 0),
            'total_variance_value' => round($totalVarianceValue, 2),
        ];
        $summary['all'] = $summary['in_progress'] + $summary['review'] + $summary['posted'] + $summary['cancelled'];

        $query = clone $baseQuery;

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', (string) $filters['status']);
        }
        if (!empty($filters['warehouse_id'])) {
            $whId = (int) $filters['warehouse_id'];
            $query->where(fn ($q) => $q->where('warehouse_id', $whId)->orWhere('operational_warehouse_id', $whId));
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            if ($s !== '') {
                $query->where(fn ($q) => $q->where('code', 'LIKE', "%{$s}%")->orWhere('notes', 'LIKE', "%{$s}%"));
            }
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = (clone $query)->count();

        $sessions = $query
            ->with(['warehouse:id,title', 'operationalWarehouse:id,title', 'startedByUser.user', 'approvedByUser.user', 'cancelledByUser.user'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return [
            'data' => $sessions->map(fn (CycleCountSession $s) => $this->formatHeader($s))->values()->all(),
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'summary' => $summary,
        ];
    }

    public function createSession(int $accountId, AccountUser $actor, array $payload): array
    {
        return DB::transaction(function () use ($accountId, $actor, $payload) {
            $warehouseId = (int) ($payload['warehouse_id'] ?? 0);
            $warehouse = Warehouse::where('id', $warehouseId)->where('account_id', $accountId)->first();
            if (!$warehouse) {
                $this->jsonError(422, 'INVALID_WAREHOUSE', 'Entrepôt introuvable pour ce compte.');
            }

            $rootWarehouseId = $this->resolveRootWarehouseId($warehouseId, $accountId);
            $operationalWarehouseId = (int) $warehouse->warehouse_type_id === 3
                ? (int) $warehouse->id
                : $this->movementService->resolveOperationalWarehouseId($warehouseId, $accountId, 1);

            $scopeType = (string) ($payload['scope_type'] ?? 'all');
            if (!in_array($scopeType, ['all', 'category', 'brand', 'selected', 'barcode'], true)) {
                throw ValidationException::withMessages(['scope_type' => 'Type de périmètre invalide.']);
            }

            $scopeFilters = [
                'category_ids' => array_values(array_unique(array_filter(array_map('intval', $payload['category_ids'] ?? [])))),
                'brand_ids' => array_values(array_unique(array_filter(array_map('intval', $payload['brand_ids'] ?? [])))),
                'pva_ids' => array_values(array_unique(array_filter(array_map('intval', $payload['pva_ids'] ?? [])))),
                'only_in_stock' => !empty($payload['only_in_stock']),
            ];

            $pvaIds = $this->resolveScopePvaIds($accountId, $operationalWarehouseId, $scopeType, $scopeFilters);
            if ($scopeType !== 'barcode' && $pvaIds === []) {
                $this->jsonError(422, 'EMPTY_SCOPE', 'Aucun article ne correspond aux critères sélectionnés.');
            }

            $session = CycleCountSession::create([
                'account_id' => $accountId,
                'code' => $this->generateSessionCode($accountId),
                'warehouse_id' => $rootWarehouseId,
                'operational_warehouse_id' => $operationalWarehouseId,
                'scope_type' => $scopeType,
                'scope_filters' => $scopeFilters,
                'status' => CycleCountSession::STATUS_IN_PROGRESS,
                'notes' => isset($payload['notes']) ? mb_substr(trim((string) $payload['notes']), 0, 500) : null,
                'started_by' => (int) $actor->id,
                'started_at' => now(),
                'total_items' => count($pvaIds),
            ]);

            if ($pvaIds !== []) {
                $stockRows = DB::table('warehouse_pva')
                    ->where('warehouse_id', $operationalWarehouseId)
                    ->whereIn('product_variation_attribute_id', $pvaIds)
                    ->get(['id', 'product_variation_attribute_id', 'quantity'])
                    ->keyBy('product_variation_attribute_id');

                $costs = $this->transferService->resolveUnitCosts($accountId, $pvaIds);
                $now = now();
                $inserts = [];

                foreach ($pvaIds as $pid) {
                    $wpva = $stockRows->get($pid);
                    $cost = $costs[$pid] ?? ['unit_cost' => 0.0, 'cost_source' => 'none'];

                    $inserts[] = [
                        'session_id' => (int) $session->id,
                        'account_id' => $accountId,
                        'product_variation_attribute_id' => $pid,
                        'warehouse_pva_id' => $wpva ? (int) $wpva->id : null,
                        'expected_quantity' => $wpva ? round((float) $wpva->quantity, 2) : 0.0,
                        'counted_quantity' => null,
                        'variance_quantity' => null,
                        'unit_cost' => (float) $cost['unit_cost'],
                        'cost_source' => (string) $cost['cost_source'],
                        'variance_value' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach (array_chunk($inserts, 200) as $chunk) {
                    DB::table('cycle_count_lines')->insert($chunk);
                }
            }

            return $this->show((int) $session->id, $accountId);
        });
    }

    public function show(int $id, int $accountId, array $filters = []): array
    {
        $session = $this->findSessionOrFail($id, $accountId);
        $session->load(['warehouse:id,title', 'operationalWarehouse:id,title', 'startedByUser.user', 'approvedByUser.user', 'cancelledByUser.user']);

        $summary = $this->recomputeSessionSummary($session);

        $lineQuery = CycleCountLine::with([
            'productVariationAttribute.product:id,title,reference',
            'productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
        ])->where('session_id', $session->id);

        $filter = strtolower((string) ($filters['filter'] ?? 'all'));
        if ($filter === 'counted') {
            $lineQuery->whereNotNull('counted_quantity');
        } elseif ($filter === 'uncounted') {
            $lineQuery->whereNull('counted_quantity');
        } elseif ($filter === 'variance') {
            $lineQuery->whereNotNull('counted_quantity')->whereRaw('ABS(COALESCE(variance_quantity, 0)) > 0.0001');
        } elseif ($filter === 'positive') {
            $lineQuery->whereNotNull('counted_quantity')->where('variance_quantity', '>', 0);
        } elseif ($filter === 'negative') {
            $lineQuery->whereNotNull('counted_quantity')->where('variance_quantity', '<', 0);
        }

        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            if ($s !== '') {
                $lineQuery->whereHas('productVariationAttribute', function ($q) use ($s) {
                    $q->where('code', 'LIKE', "%{$s}%")
                        ->orWhere('barcode', 'LIKE', "%{$s}%")
                        ->orWhereHas('product', fn ($pq) => $pq->where('title', 'LIKE', "%{$s}%")->orWhere('reference', 'LIKE', "%{$s}%"));
                });
            }
        }

        $lines = $lineQuery->orderBy('id', 'asc')->get();
        $countedByIds = $lines->pluck('counted_by')->filter()->unique()->values()->all();
        $actors = $countedByIds !== []
            ? AccountUser::with('user')->whereIn('id', $countedByIds)->get()->keyBy('id')->all()
            : [];

        $header = $this->formatHeader($session);
        $header['summary'] = $summary;
        $header['lines'] = $lines->map(fn (CycleCountLine $l) => $this->formatLine($l, $actors))->values()->all();

        return $header;
    }

    public function saveLines(int $id, int $accountId, AccountUser $actor, array $linesInput): array
    {
        return DB::transaction(function () use ($id, $accountId, $actor, $linesInput) {
            $session = $this->findSessionOrFail($id, $accountId, true);

            if (!in_array($session->status, [CycleCountSession::STATUS_IN_PROGRESS, CycleCountSession::STATUS_REVIEW], true)) {
                $this->jsonError(409, 'SESSION_NOT_EDITABLE', "Cette session ne peut plus être modifiée (statut: {$session->status}).");
            }

            if ($linesInput === []) {
                return $this->show((int) $session->id, $accountId);
            }

            $existingLines = CycleCountLine::where('session_id', $session->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('product_variation_attribute_id');

            $now = now();

            foreach ($linesInput as $idx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $pvaId = (int) ($item['pva_id'] ?? $item['product_variation_attribute_id'] ?? 0);
                if ($pvaId <= 0 || !$existingLines->has($pvaId)) {
                    throw ValidationException::withMessages(["lines.{$idx}.pva_id" => "Article #{$pvaId} introuvable dans cette session."]);
                }

                /** @var CycleCountLine $line */
                $line = $existingLines->get($pvaId);
                $rawQty = $item['counted_quantity'] ?? null;
                $reason = array_key_exists('reason', $item)
                    ? ($item['reason'] !== null ? mb_substr(trim((string) $item['reason']), 0, 255) : null)
                    : $line->reason;

                if ($rawQty === null || $rawQty === '') {
                    $line->update([
                        'counted_quantity' => null,
                        'variance_quantity' => null,
                        'variance_value' => null,
                        'reason' => $reason,
                        'counted_by' => null,
                        'counted_at' => null,
                    ]);
                    continue;
                }

                $countedQty = (float) $rawQty;
                if ($countedQty < 0) {
                    throw ValidationException::withMessages(["lines.{$idx}.counted_quantity" => 'La quantité comptée ne peut pas être négative.']);
                }

                $varianceQty = round($countedQty - (float) $line->expected_quantity, 2);
                $varianceVal = round($varianceQty * (float) $line->unit_cost, 2);

                $line->update([
                    'counted_quantity' => round($countedQty, 2),
                    'variance_quantity' => $varianceQty,
                    'variance_value' => $varianceVal,
                    'reason' => $reason,
                    'counted_by' => (int) $actor->id,
                    'counted_at' => $now,
                ]);
            }

            $this->recomputeSessionSummary($session);

            return $this->show((int) $session->id, $accountId);
        });
    }

    public function scanBarcode(int $id, int $accountId, AccountUser $actor, string $code, string $mode = 'increment', float $quantity = 1): array
    {
        $code = trim($code);
        if ($code === '') {
            throw ValidationException::withMessages(['code' => 'Code-barres ou SKU requis.']);
        }
        if ($quantity < 0) {
            throw ValidationException::withMessages(['quantity' => 'La quantité ne peut pas être négative.']);
        }
        if (!in_array($mode, ['increment', 'set'], true)) {
            $mode = 'increment';
        }

        return DB::transaction(function () use ($id, $accountId, $actor, $code, $mode, $quantity) {
            $session = $this->findSessionOrFail($id, $accountId, true);

            if (!in_array($session->status, [CycleCountSession::STATUS_IN_PROGRESS, CycleCountSession::STATUS_REVIEW], true)) {
                $this->jsonError(409, 'SESSION_NOT_EDITABLE', "Cette session ne peut plus être modifiée (statut: {$session->status}).");
            }

            // Lookup PVA strictly scoped to account: exact barcode -> exact pva code -> exact product reference
            $pvaId = $this->baseAccountPvaQuery($accountId)
                ->where('pva.barcode', $code)
                ->value('pva.id');

            if (!$pvaId) {
                $pvaId = $this->baseAccountPvaQuery($accountId)
                    ->where('pva.code', $code)
                    ->value('pva.id');
            }

            if (!$pvaId) {
                $pvaId = $this->baseAccountPvaQuery($accountId)
                    ->where('p.reference', $code)
                    ->orderBy('pva.id', 'asc')
                    ->value('pva.id');
            }

            if (!$pvaId) {
                $this->jsonError(404, 'BARCODE_NOT_FOUND', "Aucun article trouvé pour le code \"{$code}\".");
            }

            $pvaId = (int) $pvaId;
            $addedOnScan = false;

            $line = CycleCountLine::where('session_id', $session->id)
                ->where('product_variation_attribute_id', $pvaId)
                ->lockForUpdate()
                ->first();

            if (!$line) {
                $wpva = WarehousePva::where('warehouse_id', (int) $session->operational_warehouse_id)
                    ->where('product_variation_attribute_id', $pvaId)
                    ->first();
                $cost = $this->transferService->resolveUnitCosts($accountId, [$pvaId])[$pvaId]
                    ?? ['unit_cost' => 0.0, 'cost_source' => 'none'];

                $line = CycleCountLine::create([
                    'session_id' => (int) $session->id,
                    'account_id' => $accountId,
                    'product_variation_attribute_id' => $pvaId,
                    'warehouse_pva_id' => $wpva?->id ? (int) $wpva->id : null,
                    'expected_quantity' => $wpva ? round((float) $wpva->quantity, 2) : 0.0,
                    'counted_quantity' => null,
                    'variance_quantity' => null,
                    'unit_cost' => (float) $cost['unit_cost'],
                    'cost_source' => (string) $cost['cost_source'],
                    'variance_value' => null,
                ]);
                $addedOnScan = true;
            }

            $newCounted = $mode === 'set'
                ? round($quantity, 2)
                : round(((float) ($line->counted_quantity ?? 0)) + $quantity, 2);

            $varianceQty = round($newCounted - (float) $line->expected_quantity, 2);
            $varianceVal = round($varianceQty * (float) $line->unit_cost, 2);

            $line->update([
                'counted_quantity' => $newCounted,
                'variance_quantity' => $varianceQty,
                'variance_value' => $varianceVal,
                'counted_by' => (int) $actor->id,
                'counted_at' => now(),
            ]);

            $summary = $this->recomputeSessionSummary($session);

            $line->load([
                'productVariationAttribute.product:id,title,reference',
                'productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
            ]);

            return [
                'line' => $this->formatLine($line, [$actor->id => $actor]),
                'added_on_scan' => $addedOnScan,
                'session_summary' => $summary,
            ];
        });
    }

    public function toggleReview(int $id, int $accountId, bool $ready): array
    {
        return DB::transaction(function () use ($id, $accountId, $ready) {
            $session = $this->findSessionOrFail($id, $accountId, true);

            if (!in_array($session->status, [CycleCountSession::STATUS_IN_PROGRESS, CycleCountSession::STATUS_REVIEW], true)) {
                $this->jsonError(409, 'INVALID_SESSION_STATE', "Transition impossible depuis le statut \"{$session->status}\".");
            }

            if ($ready) {
                $countedCount = CycleCountLine::where('session_id', $session->id)->whereNotNull('counted_quantity')->count();
                if ($countedCount === 0) {
                    $this->jsonError(422, 'NO_COUNTED_LINES', 'Comptez au moins un article avant de soumettre pour révision.');
                }
                $session->update(['status' => CycleCountSession::STATUS_REVIEW]);
            } else {
                $session->update(['status' => CycleCountSession::STATUS_IN_PROGRESS]);
            }

            return $this->show((int) $session->id, $accountId);
        });
    }

    public function approveAndPost(int $id, int $accountId, AccountUser $actor, array $options = []): array
    {
        return DB::transaction(function () use ($id, $accountId, $actor, $options) {
            $session = $this->findSessionOrFail($id, $accountId, true);

            if ($session->status === CycleCountSession::STATUS_POSTED) {
                $this->jsonError(409, 'ALREADY_POSTED', "Cette session d'inventaire a déjà été validée et comptabilisée.");
            }
            if ($session->status === CycleCountSession::STATUS_CANCELLED) {
                $this->jsonError(409, 'SESSION_CANCELLED', "Impossible de valider une session annulée.");
            }

            $countedLines = CycleCountLine::with([
                'productVariationAttribute.product:id,title,reference',
                'productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
            ])
                ->where('session_id', $session->id)
                ->whereNotNull('counted_quantity')
                ->orderBy('product_variation_attribute_id', 'asc')
                ->lockForUpdate()
                ->get();

            if ($countedLines->isEmpty()) {
                $this->jsonError(422, 'NO_COUNTED_LINES', 'Aucun article compté à valider.');
            }

            $operationalWarehouseId = (int) $session->operational_warehouse_id;
            $acknowledgeDrift = !empty($options['acknowledge_drift']);

            // Safeguard 2: Lock live warehouse_pva rows on operational_warehouse_id & compute drift against expected_quantity.
            $lockedWpvas = [];
            $driftedLines = [];
            $deltasByLineId = [];
            $liveStockByLineId = [];
            $outDemands = [];

            foreach ($countedLines as $line) {
                $pvaId = (int) $line->product_variation_attribute_id;
                $wpva = $this->movementService->lockOrCreateWarehousePva($operationalWarehouseId, $pvaId);
                $lockedWpvas[$pvaId] = $wpva;

                $liveStock = (float) $wpva->quantity;
                $expectedQty = (float) $line->expected_quantity;
                $countedQty = (float) $line->counted_quantity;
                $postedDelta = round($countedQty - $liveStock, 2);

                $liveStockByLineId[$line->id] = $liveStock;
                $deltasByLineId[$line->id] = $postedDelta;

                if (abs($liveStock - $expectedQty) > 0.0001) {
                    $pva = $line->productVariationAttribute;
                    $driftedLines[] = [
                        'pva_id' => $pvaId,
                        'product_title' => $pva?->product?->title ?? ('Article #' . $pvaId),
                        'variation' => $this->variationLabel($pva),
                        'expected_quantity' => round($expectedQty, 2),
                        'live_stock' => round($liveStock, 2),
                        'counted_quantity' => round($countedQty, 2),
                        'posted_delta' => $postedDelta,
                    ];
                }

                if ($postedDelta < 0) {
                    $outDemands[$pvaId] = ($outDemands[$pvaId] ?? 0.0) + abs($postedDelta);
                }
            }

            if ($driftedLines !== [] && !$acknowledgeDrift) {
                $this->jsonError(
                    409,
                    'STOCK_DRIFT_DETECTED',
                    'Le stock en direct a changé depuis le début du comptage pour ' . count($driftedLines) . ' article(s). Confirmez pour ajuster vers la quantité physiquement comptée.',
                    ['drifted_lines' => $driftedLines]
                );
            }

            $guardOptions = [
                'account_id' => $accountId,
                'account_user' => $actor,
                'force_negative_stock' => !empty($options['force_negative_stock']),
                'override_reason' => $options['override_reason'] ?? null,
            ];

            $overrideShortages = [];
            if ($outDemands !== []) {
                ksort($outDemands);
                $overrideShortages = StockGuard::checkOrFail($operationalWarehouseId, $outDemands, $guardOptions);
            }

            $hasPositive = false;
            $hasNegative = false;
            foreach ($deltasByLineId as $delta) {
                if ($delta > 0) {
                    $hasPositive = true;
                } elseif ($delta < 0) {
                    $hasNegative = true;
                }
            }

            $inMvt = null;
            if ($hasPositive) {
                $inData = [
                    'code' => $this->generateMouvementCode($accountId),
                    'mouvement_type_id' => MouvementType::ADJUSTMENT,
                    'from_warehouse' => null,
                    'to_warehouse' => $operationalWarehouseId,
                    'description' => "Ajustement d'inventaire: Cycle count {$session->code} (Entrée)",
                    'statut' => 1,
                    'account_user_id' => (int) $actor->id,
                ];
                if (Schema::hasColumn('mouvements', 'account_id')) {
                    $inData['account_id'] = $accountId;
                }
                $inMvt = Mouvement::create($inData);
            }

            $outMvt = null;
            if ($hasNegative) {
                $outData = [
                    'code' => $this->generateMouvementCode($accountId),
                    'mouvement_type_id' => MouvementType::ADJUSTMENT,
                    'from_warehouse' => $operationalWarehouseId,
                    'to_warehouse' => null,
                    'description' => "Ajustement d'inventaire: Cycle count {$session->code} (Sortie)",
                    'statut' => 1,
                    'account_user_id' => (int) $actor->id,
                ];
                if (Schema::hasColumn('mouvements', 'account_id')) {
                    $outData['account_id'] = $accountId;
                }
                $outMvt = Mouvement::create($outData);
            }

            $restockedPvaIds = [];

            foreach ($countedLines as $line) {
                $pvaId = (int) $line->product_variation_attribute_id;
                $liveStock = (float) $liveStockByLineId[$line->id];
                $countedQty = (float) $line->counted_quantity;
                $postedDelta = (float) $deltasByLineId[$line->id];
                $unitCost = (float) $line->unit_cost;

                if ($postedDelta > 0 && $inMvt) {
                    $mp = MouvementPva::create([
                        'mouvement_id' => (int) $inMvt->id,
                        'product_variation_attribute_id' => $pvaId,
                        'quantity' => $postedDelta,
                        'price' => round($unitCost, 2),
                        'account_user_id' => (int) $actor->id,
                        'statut' => 1,
                    ]);
                    $this->movementService->mouve($mp, $inMvt, [
                        'skip_guard' => true,
                        'account_id' => $accountId,
                        'account_user' => $actor,
                    ]);
                } elseif ($postedDelta < 0 && $outMvt) {
                    $mp = MouvementPva::create([
                        'mouvement_id' => (int) $outMvt->id,
                        'product_variation_attribute_id' => $pvaId,
                        'quantity' => abs($postedDelta),
                        'price' => round($unitCost, 2),
                        'account_user_id' => (int) $actor->id,
                        'statut' => 1,
                    ]);
                    $this->movementService->mouve($mp, $outMvt, [
                        'skip_guard' => true,
                        'account_id' => $accountId,
                        'account_user' => $actor,
                    ]);
                }

                if (abs($postedDelta) > 0.0001) {
                    $reason = $line->reason
                        ? "Inventaire {$session->code}: {$line->reason}"
                        : "Inventaire tournant {$session->code} ({$liveStock} -> {$countedQty})";

                    $this->movementService->logStockAuditRow(
                        $accountId,
                        $operationalWarehouseId,
                        $pvaId,
                        $liveStock,
                        $countedQty,
                        $reason,
                        (int) $actor->id,
                        'cycle_count',
                        CycleCountSession::class,
                        (int) $session->id
                    );
                }

                $varianceQty = round($countedQty - (float) $line->expected_quantity, 2);
                $line->update([
                    'warehouse_pva_id' => (int) $lockedWpvas[$pvaId]->id,
                    'stock_before_post' => round($liveStock, 2),
                    'posted_delta' => $postedDelta,
                    'stock_after_post' => round($countedQty, 2),
                    'variance_quantity' => $varianceQty,
                    'variance_value' => round($varianceQty * $unitCost, 2),
                ]);

                if ($liveStock <= 0 && $countedQty > 0) {
                    $restockedPvaIds[] = $pvaId;
                }
            }

            foreach ($overrideShortages as $s) {
                $newQty = (float) $s['available'] - (float) $s['requested'];
                if ($newQty < 0) {
                    $this->movementService->logNegativeStockOverride(
                        $accountId,
                        (int) $s['warehouse_id'],
                        (int) $s['pva_id'],
                        (float) $s['available'],
                        $newQty,
                        (string) ($options['override_reason'] ?? ''),
                        (int) $actor->id,
                        CycleCountSession::class,
                        (int) $session->id
                    );
                }
            }

            $session->update([
                'status' => CycleCountSession::STATUS_POSTED,
                'approved_by' => (int) $actor->id,
                'approved_at' => now(),
                'posted_mouvement_in_id' => $inMvt?->id ? (int) $inMvt->id : null,
                'posted_mouvement_out_id' => $outMvt?->id ? (int) $outMvt->id : null,
            ]);
            $this->recomputeSessionSummary($session);

            $uniqueRestocked = array_values(array_unique($restockedPvaIds));
            if ($uniqueRestocked !== []) {
                DB::afterCommit(function () use ($accountId, $uniqueRestocked, $operationalWarehouseId) {
                    app(BackInStockTriggerService::class)->handleStockEntered($accountId, $uniqueRestocked, $operationalWarehouseId);
                });
            }

            NavBadgeService::forget($accountId, 'low_stock_alerts');
            return $this->show((int) $session->id, $accountId);
        });
    }

    public function cancel(int $id, int $accountId, AccountUser $actor): array
    {
        return DB::transaction(function () use ($id, $accountId, $actor) {
            $session = $this->findSessionOrFail($id, $accountId, true);

            if ($session->status === CycleCountSession::STATUS_POSTED) {
                $this->jsonError(409, 'ALREADY_POSTED', "Impossible d'annuler une session déjà validée.");
            }
            if ($session->status === CycleCountSession::STATUS_CANCELLED) {
                $this->jsonError(409, 'ALREADY_CANCELLED', "Cette session est déjà annulée.");
            }

            $session->update([
                'status' => CycleCountSession::STATUS_CANCELLED,
                'cancelled_by' => (int) $actor->id,
                'cancelled_at' => now(),
            ]);

            return $this->show((int) $session->id, $accountId);
        });
    }

    public function generatePdf(int $id, int $accountId): string
    {
        $detail = $this->show($id, $accountId);
        $html = view('pdf.cycleCount', ['session' => $detail])->render();

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'orientation' => 'P',
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => 10,
            'margin_bottom' => 10,
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $mpdf->WriteHTML($html);
        return base64_encode($mpdf->Output('', 'S'));
    }
}

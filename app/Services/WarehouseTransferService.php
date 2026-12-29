<?php

namespace App\Services;

use App\Http\Controllers\DefaultCodeController;
use App\Models\AccountUser;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\MouvementType;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\Warehouse;
use App\Support\StockGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class WarehouseTransferService
{
    public function __construct(
        private readonly StockMovementService $movementService,
        private readonly StockAvailabilityService $availabilityService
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

    private function generateCode(int $accountId, string $controller = 'Deplacement', string $prefix = 'TRF'): string
    {
        $code = DefaultCodeController::getAccountCode($controller, $accountId);
        if ($code) {
            return $code;
        }

        return sprintf('%s-%d-%s-%s', $prefix, $accountId, now()->format('YmdHis'), strtoupper(substr(uniqid(), -4)));
    }

    private function buildWarehouseDisplayMap(int $accountId): array
    {
        $warehouses = Warehouse::where('account_id', $accountId)
            ->get(['id', 'title', 'code', 'warehouse_id', 'warehouse_type_id', 'warehouse_nature_id'])
            ->keyBy('id');

        $map = [];
        foreach ($warehouses as $id => $wh) {
            $root = $wh;
            $guard = 0;
            while ($root->warehouse_id && isset($warehouses[$root->warehouse_id]) && $guard < 6) {
                $root = $warehouses[$root->warehouse_id];
                $guard++;
            }

            $map[(int) $id] = [
                'id' => (int) $wh->id,
                'code' => $wh->code,
                'title' => (string) $wh->title,
                'root_id' => (int) $root->id,
                'root_title' => (string) $root->title,
                'warehouse_type_id' => (int) $wh->warehouse_type_id,
                'warehouse_nature_id' => (int) ($wh->warehouse_nature_id ?? 1),
                'display_title' => ((int) $root->id !== (int) $wh->id)
                    ? $root->title . ' (' . $wh->title . ')'
                    : (string) $wh->title,
            ];
        }

        return $map;
    }

    private function resolveAccountWarehouse(int $warehouseId, int $accountId, bool $resolveToRayon = true): Warehouse
    {
        $warehouse = Warehouse::where('id', $warehouseId)
            ->where('account_id', $accountId)
            ->first();

        if (!$warehouse) {
            $this->jsonError(422, 'INVALID_WAREHOUSE', "Entrepôt #{$warehouseId} introuvable pour ce compte.");
        }

        if ($resolveToRayon && (int) $warehouse->warehouse_type_id !== 3) {
            $rayonId = $this->movementService->resolveOperationalWarehouseId((int) $warehouse->id, $accountId, 1);
            $rayon = Warehouse::where('id', $rayonId)->where('account_id', $accountId)->first();
            if ($rayon) {
                return $rayon;
            }
        }

        return $warehouse;
    }

    private function accountOwnedPvaIds(int $accountId, array $pvaIds): array
    {
        $pvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds), fn (int $id) => $id > 0)));
        if ($pvaIds === []) {
            return [];
        }

        return DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereIn('pva.id', $pvaIds)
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
            })
            ->pluck('pva.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param array<int> $pvaIds
     * @return array<int, array{unit_cost: float, cost_source: string}>
     */
    public function resolveUnitCosts(int $accountId, array $pvaIds): array
    {
        $pvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds), fn (int $id) => $id > 0)));
        if ($pvaIds === []) {
            return [];
        }

        $hasWacCol = Schema::hasColumn('product_variation_attribute', 'wac_cost');

        $rows = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereIn('pva.id', $pvaIds)
            ->selectRaw('pva.id as pva_id, p.cost_price as product_cost, ' . ($hasWacCol ? 'pva.wac_cost' : 'NULL as wac_cost'))
            ->get()
            ->keyBy('pva_id');

        $supplierAvg = DB::table('supplier_pva as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->whereIn('sp.product_variation_attribute_id', $pvaIds)
            ->where('s.account_id', $accountId)
            ->where('sp.price', '>', 0)
            ->groupBy('sp.product_variation_attribute_id')
            ->selectRaw('sp.product_variation_attribute_id as pva_id, AVG(sp.price) as avg_price')
            ->pluck('avg_price', 'pva_id');

        $result = [];
        foreach ($pvaIds as $pid) {
            $row = $rows->get($pid);
            $wac = $row && $row->wac_cost !== null ? (float) $row->wac_cost : 0.0;
            $prodCost = $row && $row->product_cost !== null ? (float) $row->product_cost : 0.0;
            $suppCost = isset($supplierAvg[$pid]) ? (float) $supplierAvg[$pid] : 0.0;

            if ($wac > 0) {
                $result[$pid] = ['unit_cost' => round($wac, 4), 'cost_source' => 'wac'];
            } elseif ($prodCost > 0) {
                $result[$pid] = ['unit_cost' => round($prodCost, 4), 'cost_source' => 'product'];
            } elseif ($suppCost > 0) {
                $result[$pid] = ['unit_cost' => round($suppCost, 4), 'cost_source' => 'supplier'];
            } else {
                $result[$pid] = ['unit_cost' => 0.0, 'cost_source' => 'none'];
            }
        }

        return $result;
    }

    private function formatUser(?AccountUser $accountUser): ?array
    {
        if (!$accountUser) {
            return null;
        }
        $u = $accountUser->user;
        if (!$u) {
            return null;
        }
        $fullName = trim(($u->firstname ?? '') . ' ' . ($u->lastname ?? ''));
        if ($fullName === '') {
            $fullName = (string) ($u->name ?? ('User #' . $u->id));
        }

        return [
            'id' => (int) $u->id,
            'account_user_id' => (int) $accountUser->id,
            'name' => $fullName,
            'firstname' => $u->firstname,
            'lastname' => $u->lastname,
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

    private function baseTransferQuery(int $accountId)
    {
        $hasAccountId = Schema::hasColumn('mouvements', 'account_id');
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id')->all();
        $accountWarehouseIds = Warehouse::where('account_id', $accountId)->pluck('id')->all();

        return Mouvement::query()
            ->whereIn('mouvement_type_id', [MouvementType::MOVE, MouvementType::TRANSFER])
            ->whereNotNull('from_warehouse')
            ->whereNotNull('to_warehouse')
            ->where(function ($q) use ($accountId, $accountUserIds, $accountWarehouseIds, $hasAccountId) {
                if ($hasAccountId) {
                    $q->where('account_id', $accountId);
                }
                if ($accountUserIds !== []) {
                    $q->orWhereIn('account_user_id', $accountUserIds);
                }
                if ($accountWarehouseIds !== []) {
                    $q->orWhereIn('from_warehouse', $accountWarehouseIds)
                        ->orWhereIn('to_warehouse', $accountWarehouseIds);
                }
            });
    }

    public function findTransferOrFail(int $id, int $accountId, bool $lock = false): Mouvement
    {
        $query = $this->baseTransferQuery($accountId)->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $transfer = $query->first();

        if (!$transfer) {
            $this->jsonError(404, 'TRANSFER_NOT_FOUND', 'Transfert introuvable pour ce compte.');
        }

        return $transfer;
    }

    private function effectiveStatus(Mouvement $m): string
    {
        if (!empty($m->transfer_status)) {
            return (string) $m->transfer_status;
        }

        return (int) $m->statut === 1 ? Mouvement::TRANSFER_RECEIVED : Mouvement::TRANSFER_DRAFT;
    }

    private function expandWarehouseIds(array $warehouseIds, int $accountId): array
    {
        $warehouseIds = array_values(array_filter(array_map('intval', $warehouseIds)));
        if ($warehouseIds === []) {
            return [];
        }

        $all = Warehouse::where('account_id', $accountId)->get(['id', 'warehouse_id']);
        $expanded = array_fill_keys($warehouseIds, true);
        $added = true;

        while ($added) {
            $added = false;
            foreach ($all as $wh) {
                $id = (int) $wh->id;
                $parentId = $wh->warehouse_id ? (int) $wh->warehouse_id : null;
                if ($parentId && isset($expanded[$parentId]) && !isset($expanded[$id])) {
                    $expanded[$id] = true;
                    $added = true;
                }
            }
        }

        return array_keys($expanded);
    }

    public function list(int $accountId, array $filters = []): array
    {
        $warehouseMap = $this->buildWarehouseDisplayMap($accountId);
        $baseQuery = $this->baseTransferQuery($accountId);

        // Status counts (unfiltered by status tab)
        $hasTransferStatus = Schema::hasColumn('mouvements', 'transfer_status');
        if ($hasTransferStatus) {
            $rawCounts = (clone $baseQuery)
                ->selectRaw("COALESCE(transfer_status, CASE WHEN statut = 1 THEN 'received' ELSE 'draft' END) as eff_status, COUNT(*) as cnt")
                ->groupBy('eff_status')
                ->pluck('cnt', 'eff_status');
        } else {
            $rawCounts = (clone $baseQuery)
                ->selectRaw("CASE WHEN statut = 1 THEN 'received' ELSE 'draft' END as eff_status, COUNT(*) as cnt")
                ->groupBy('eff_status')
                ->pluck('cnt', 'eff_status');
        }

        $counts = [
            'draft' => (int) ($rawCounts[Mouvement::TRANSFER_DRAFT] ?? 0),
            'in_transit' => (int) ($rawCounts[Mouvement::TRANSFER_IN_TRANSIT] ?? 0),
            'received' => (int) ($rawCounts[Mouvement::TRANSFER_RECEIVED] ?? 0),
            'cancelled' => (int) ($rawCounts[Mouvement::TRANSFER_CANCELLED] ?? 0),
        ];
        $counts['all'] = array_sum($counts);

        $query = clone $baseQuery;

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $status = strtolower((string) $filters['status']);
            if ($hasTransferStatus) {
                $query->where(function ($q) use ($status) {
                    $q->where('transfer_status', $status);
                    if ($status === Mouvement::TRANSFER_RECEIVED) {
                        $q->orWhere(fn ($sub) => $sub->whereNull('transfer_status')->where('statut', 1));
                    } elseif ($status === Mouvement::TRANSFER_DRAFT) {
                        $q->orWhere(fn ($sub) => $sub->whereNull('transfer_status')->where('statut', '!=', 1));
                    }
                });
            }
        }

        if (!empty($filters['from_warehouse_id'])) {
            $fromIds = $this->expandWarehouseIds([(int) $filters['from_warehouse_id']], $accountId);
            if ($fromIds !== []) {
                $query->whereIn('from_warehouse', $fromIds);
            }
        }

        if (!empty($filters['to_warehouse_id'])) {
            $toIds = $this->expandWarehouseIds([(int) $filters['to_warehouse_id']], $accountId);
            if ($toIds !== []) {
                $query->whereIn('to_warehouse', $toIds);
            }
        }

        if (!empty($filters['warehouse_id'])) {
            $whIds = $this->expandWarehouseIds([(int) $filters['warehouse_id']], $accountId);
            if ($whIds !== []) {
                $query->where(fn ($q) => $q->whereIn('from_warehouse', $whIds)->orWhereIn('to_warehouse', $whIds));
            }
        }

        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            if ($s !== '') {
                $query->where(function ($q) use ($s) {
                    $q->where('code', 'LIKE', "%{$s}%")
                        ->orWhere('description', 'LIKE', "%{$s}%")
                        ->orWhereExists(function ($sub) use ($s) {
                            $sub->selectRaw('1')
                                ->from('mouvement_pva as mp')
                                ->join('product_variation_attribute as pva', 'pva.id', '=', 'mp.product_variation_attribute_id')
                                ->join('products as p', 'p.id', '=', 'pva.product_id')
                                ->whereColumn('mp.mouvement_id', 'mouvements.id')
                                ->whereNull('mp.deleted_at')
                                ->where(function ($pq) use ($s) {
                                    $pq->where('p.title', 'LIKE', "%{$s}%")
                                        ->orWhere('p.reference', 'LIKE', "%{$s}%")
                                        ->orWhere('pva.code', 'LIKE', "%{$s}%")
                                        ->orWhere('pva.barcode', 'LIKE', "%{$s}%");
                                });
                        });
                });
            }
        }

        if (!empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', (string) $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', (string) $filters['date_to']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = (clone $query)->count();

        $rows = $query
            ->with([
                'mouvementPvas',
                'accountUser.user',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $data = $rows->map(function (Mouvement $m) use ($warehouseMap) {
            $lines = $m->mouvementPvas;
            $dispatchedQty = (float) $lines->sum('quantity');
            $receivedQty = (float) $lines->sum(fn ($l) => $l->received_quantity !== null ? (float) $l->received_quantity : 0.0);
            $damagedQty = (float) $lines->sum(fn ($l) => (float) ($l->damaged_quantity ?? 0));
            $totalValue = (float) $lines->sum(fn ($l) => (float) $l->quantity * (float) $l->price);
            $status = $this->effectiveStatus($m);

            $fromInfo = $m->from_warehouse ? ($warehouseMap[(int) $m->from_warehouse] ?? ['id' => (int) $m->from_warehouse, 'title' => 'Warehouse #' . $m->from_warehouse, 'root_id' => (int) $m->from_warehouse, 'root_title' => 'Warehouse #' . $m->from_warehouse, 'display_title' => 'Warehouse #' . $m->from_warehouse]) : null;
            $toInfo = $m->to_warehouse ? ($warehouseMap[(int) $m->to_warehouse] ?? ['id' => (int) $m->to_warehouse, 'title' => 'Warehouse #' . $m->to_warehouse, 'root_id' => (int) $m->to_warehouse, 'root_title' => 'Warehouse #' . $m->to_warehouse, 'display_title' => 'Warehouse #' . $m->to_warehouse]) : null;

            return [
                'id' => (int) $m->id,
                'code' => (string) $m->code,
                'description' => $m->description,
                'statut' => (int) $m->statut,
                'transfer_status' => $status,
                'mouvement_type_id' => (int) $m->mouvement_type_id,
                'from_warehouse' => $fromInfo,
                'to_warehouse' => $toInfo,
                'lines_count' => $lines->count(),
                'total_quantity' => round($dispatchedQty, 2),
                'total_received_quantity' => $status === Mouvement::TRANSFER_RECEIVED ? round($receivedQty, 2) : null,
                'total_damaged_quantity' => round($damagedQty, 2),
                'total_shortage_quantity' => $status === Mouvement::TRANSFER_RECEIVED
                    ? round(max(0, $dispatchedQty - $receivedQty - $damagedQty), 2)
                    : 0.0,
                'total_value' => round($totalValue, 2),
                'source_stock_applied' => (bool) ($m->source_stock_applied ?? false),
                'destination_stock_applied' => (bool) ($m->destination_stock_applied ?? false),
                'discrepancy_mouvement_id' => $m->discrepancy_mouvement_id ? (int) $m->discrepancy_mouvement_id : null,
                'dispatched_at' => $m->dispatched_at?->toISOString(),
                'received_at' => $m->received_at?->toISOString(),
                'cancelled_at' => $m->cancelled_at?->toISOString(),
                'created_at' => $m->created_at?->toISOString(),
                'updated_at' => $m->updated_at?->toISOString(),
                'user' => $this->formatUser($m->accountUser),
            ];
        })->values()->all();

        return [
            'data' => $data,
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'counts' => $counts,
        ];
    }

    public function sourceStock(int $accountId, int $fromWarehouseId, ?int $toWarehouseId = null, array $filters = []): array
    {
        $fromWarehouse = $this->resolveAccountWarehouse($fromWarehouseId, $accountId, false);
        $toWarehouse = $toWarehouseId ? $this->resolveAccountWarehouse($toWarehouseId, $accountId, false) : null;

        $query = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('p.statut', '!=', 0)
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

        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            if ($s !== '') {
                $query->where(function ($q) use ($s) {
                    $q->where('p.title', 'LIKE', "%{$s}%")
                        ->orWhere('p.reference', 'LIKE', "%{$s}%")
                        ->orWhere('pva.code', 'LIKE', "%{$s}%")
                        ->orWhere('pva.barcode', 'LIKE', "%{$s}%");
                });
            }
        }

        if (!empty($filters['only_in_stock'])) {
            $fromScopeIds = $this->expandWarehouseIds([(int) $fromWarehouse->id], $accountId);
            $query->whereExists(function ($sub) use ($fromScopeIds) {
                $sub->selectRaw('1')
                    ->from('warehouse_pva as wp')
                    ->join('warehouses as w', 'w.id', '=', 'wp.warehouse_id')
                    ->whereColumn('wp.product_variation_attribute_id', 'pva.id')
                    ->whereIn('wp.warehouse_id', $fromScopeIds)
                    ->whereRaw('COALESCE(w.warehouse_nature_id, 1) != 2')
                    ->where('wp.quantity', '>', 0);
            });
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = (clone $query)->count();

        $pvaIds = (clone $query)
            ->orderBy('p.title', 'asc')
            ->orderBy('pva.id', 'asc')
            ->forPage($page, $perPage)
            ->pluck('pva.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($pvaIds === []) {
            return [
                'data' => [],
                'meta' => [
                    'total' => $total,
                    'per_page' => $perPage,
                    'current_page' => $page,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                ],
            ];
        }

        $pvas = ProductVariationAttribute::with([
            'product:id,title,reference,cost_price',
            'variationAttribute.childVariationAttributes.attribute.typeAttribute',
        ])
            ->whereIn('id', $pvaIds)
            ->get()
            ->keyBy('id');

        $sourceAvail = $this->availabilityService->forPvas($pvaIds, $accountId, (int) $fromWarehouse->id);
        $destAvail = $toWarehouse ? $this->availabilityService->forPvas($pvaIds, $accountId, (int) $toWarehouse->id) : [];
        $costs = $this->resolveUnitCosts($accountId, $pvaIds);

        $data = [];
        foreach ($pvaIds as $pid) {
            $pva = $pvas->get($pid);
            if (!$pva || !$pva->product) {
                continue;
            }
            $s = $sourceAvail[$pid] ?? ['on_hand' => 0.0, 'reserved' => 0.0, 'incoming' => 0.0, 'atp' => 0.0];
            $d = $destAvail[$pid] ?? ['on_hand' => 0.0, 'reserved' => 0.0, 'incoming' => 0.0, 'atp' => 0.0];
            $c = $costs[$pid] ?? ['unit_cost' => 0.0, 'cost_source' => 'none'];

            $data[] = [
                'pva_id' => $pid,
                'product_id' => (int) $pva->product->id,
                'product_title' => (string) $pva->product->title,
                'product_reference' => $pva->product->reference,
                'pva_code' => $pva->code,
                'barcode' => $pva->barcode,
                'variation' => $this->variationLabel($pva),
                'source_on_hand' => round((float) $s['on_hand'], 2),
                'source_reserved' => round((float) $s['reserved'], 2),
                'source_atp' => round((float) $s['atp'], 2),
                'dest_on_hand' => round((float) $d['on_hand'], 2),
                'dest_reserved' => round((float) $d['reserved'], 2),
                'dest_atp' => round((float) $d['atp'], 2),
                'dest_incoming' => round((float) $d['incoming'], 2),
                'unit_cost' => (float) $c['unit_cost'],
                'cost_source' => (string) $c['cost_source'],
            ];
        }

        return [
            'data' => $data,
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    public function show(int $id, int $accountId): array
    {
        $transfer = $this->findTransferOrFail($id, $accountId);
        return $this->formatTransferDetail($transfer, $accountId);
    }

    public function formatTransferDetail(Mouvement $transfer, int $accountId): array
    {
        $transfer->load([
            'accountUser.user',
            'discrepancyMouvement.mouvementPvas',
            'mouvementPvas.productVariationAttribute.product:id,title,reference,cost_price',
            'mouvementPvas.productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
        ]);

        $warehouseMap = $this->buildWarehouseDisplayMap($accountId);
        $status = $this->effectiveStatus($transfer);

        $actorIds = array_values(array_filter([
            $transfer->dispatched_by,
            $transfer->received_by,
            $transfer->cancelled_by,
        ]));
        $actors = $actorIds !== []
            ? AccountUser::with('user')->whereIn('id', $actorIds)->get()->keyBy('id')
            : collect();

        $pvaIds = $transfer->mouvementPvas
            ->pluck('product_variation_attribute_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $sourceAvail = $transfer->from_warehouse ? $this->availabilityService->forPvas($pvaIds, $accountId, (int) $transfer->from_warehouse) : [];
        $destAvail = $transfer->to_warehouse ? $this->availabilityService->forPvas($pvaIds, $accountId, (int) $transfer->to_warehouse) : [];
        $costs = $this->resolveUnitCosts($accountId, $pvaIds);

        $totalDispatched = 0.0;
        $totalReceived = 0.0;
        $totalDamaged = 0.0;
        $totalShortage = 0.0;
        $totalValue = 0.0;

        $lines = $transfer->mouvementPvas->map(function (MouvementPva $line) use (
            $status,
            $sourceAvail,
            $destAvail,
            $costs,
            &$totalDispatched,
            &$totalReceived,
            &$totalDamaged,
            &$totalShortage,
            &$totalValue
        ) {
            $pva = $line->productVariationAttribute;
            $pid = (int) $line->product_variation_attribute_id;
            $dispatched = (float) $line->quantity;
            $received = $line->received_quantity !== null
                ? (float) $line->received_quantity
                : ($status === Mouvement::TRANSFER_RECEIVED ? $dispatched : null);
            $damaged = (float) ($line->damaged_quantity ?? 0);
            $shortage = $received !== null ? max(0.0, round($dispatched - $received - $damaged, 2)) : 0.0;
            $price = (float) $line->price;

            $totalDispatched += $dispatched;
            $totalReceived += $received ?? 0.0;
            $totalDamaged += $damaged;
            $totalShortage += $shortage;
            $totalValue += $dispatched * $price;

            $s = $sourceAvail[$pid] ?? ['on_hand' => 0.0, 'reserved' => 0.0, 'atp' => 0.0];
            $d = $destAvail[$pid] ?? ['on_hand' => 0.0, 'reserved' => 0.0, 'incoming' => 0.0, 'atp' => 0.0];
            $c = $costs[$pid] ?? ['unit_cost' => 0.0, 'cost_source' => 'none'];

            return [
                'id' => (int) $line->id,
                'pva_id' => $pid,
                'product_id' => $pva?->product?->id ? (int) $pva->product->id : null,
                'product_title' => $pva?->product?->title ?? ('Article #' . $pid),
                'product_reference' => $pva?->product?->reference,
                'pva_code' => $pva?->code,
                'barcode' => $pva?->barcode,
                'variation' => $this->variationLabel($pva),
                'quantity' => round($dispatched, 2),
                'received_quantity' => $received !== null ? round($received, 2) : null,
                'damaged_quantity' => round($damaged, 2),
                'shortage_quantity' => round($shortage, 2),
                'discrepancy_reason' => $line->discrepancy_reason,
                'price' => round($price, 2),
                'unit_cost' => (float) $c['unit_cost'],
                'cost_source' => (string) $c['cost_source'],
                'line_total' => round($dispatched * $price, 2),
                'source_on_hand' => round((float) $s['on_hand'], 2),
                'source_atp' => round((float) $s['atp'], 2),
                'dest_on_hand' => round((float) $d['on_hand'], 2),
                'dest_incoming' => round((float) $d['incoming'], 2),
            ];
        })->values()->all();

        $fromInfo = $transfer->from_warehouse ? ($warehouseMap[(int) $transfer->from_warehouse] ?? ['id' => (int) $transfer->from_warehouse, 'title' => 'Warehouse #' . $transfer->from_warehouse, 'root_id' => (int) $transfer->from_warehouse, 'root_title' => 'Warehouse #' . $transfer->from_warehouse, 'display_title' => 'Warehouse #' . $transfer->from_warehouse]) : null;
        $toInfo = $transfer->to_warehouse ? ($warehouseMap[(int) $transfer->to_warehouse] ?? ['id' => (int) $transfer->to_warehouse, 'title' => 'Warehouse #' . $transfer->to_warehouse, 'root_id' => (int) $transfer->to_warehouse, 'root_title' => 'Warehouse #' . $transfer->to_warehouse, 'display_title' => 'Warehouse #' . $transfer->to_warehouse]) : null;

        return [
            'id' => (int) $transfer->id,
            'code' => (string) $transfer->code,
            'description' => $transfer->description,
            'statut' => (int) $transfer->statut,
            'transfer_status' => $status,
            'mouvement_type_id' => (int) $transfer->mouvement_type_id,
            'from_warehouse' => $fromInfo,
            'to_warehouse' => $toInfo,
            'source_stock_applied' => (bool) ($transfer->source_stock_applied ?? false),
            'destination_stock_applied' => (bool) ($transfer->destination_stock_applied ?? false),
            'discrepancy_mouvement_id' => $transfer->discrepancy_mouvement_id ? (int) $transfer->discrepancy_mouvement_id : null,
            'discrepancy_mouvement_code' => $transfer->discrepancyMouvement?->code,
            'dispatched_at' => $transfer->dispatched_at?->toISOString(),
            'received_at' => $transfer->received_at?->toISOString(),
            'cancelled_at' => $transfer->cancelled_at?->toISOString(),
            'dispatched_by' => $transfer->dispatched_by ? $this->formatUser($actors->get($transfer->dispatched_by)) : null,
            'received_by' => $transfer->received_by ? $this->formatUser($actors->get($transfer->received_by)) : null,
            'cancelled_by' => $transfer->cancelled_by ? $this->formatUser($actors->get($transfer->cancelled_by)) : null,
            'user' => $this->formatUser($transfer->accountUser),
            'created_at' => $transfer->created_at?->toISOString(),
            'updated_at' => $transfer->updated_at?->toISOString(),
            'total_quantity' => round($totalDispatched, 2),
            'total_received_quantity' => $status === Mouvement::TRANSFER_RECEIVED ? round($totalReceived, 2) : null,
            'total_damaged_quantity' => round($totalDamaged, 2),
            'total_shortage_quantity' => $status === Mouvement::TRANSFER_RECEIVED ? round($totalShortage, 2) : 0.0,
            'total_value' => round($totalValue, 2),
            'lines' => $lines,
        ];
    }

    private function normalizeInputLines(array $rawLines, int $accountId): array
    {
        if ($rawLines === []) {
            $this->jsonError(422, 'EMPTY_LINES', 'Ajoutez au moins un article au transfert.');
        }

        $aggregated = [];
        foreach ($rawLines as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $pvaId = (int) ($item['pva_id'] ?? $item['product_variation_attribute_id'] ?? $item['id'] ?? 0);
            $qty = (float) ($item['quantity'] ?? 0);
            $price = array_key_exists('price', $item) && $item['price'] !== null && $item['price'] !== ''
                ? (float) $item['price']
                : null;

            if ($pvaId <= 0) {
                throw ValidationException::withMessages(["lines.{$idx}.pva_id" => 'Variation produit invalide.']);
            }
            if ($qty <= 0) {
                throw ValidationException::withMessages(["lines.{$idx}.quantity" => 'La quantité doit être supérieure à 0.']);
            }
            if ($price !== null && $price < 0) {
                throw ValidationException::withMessages(["lines.{$idx}.price" => 'Le prix ne peut pas être négatif.']);
            }

            if (!isset($aggregated[$pvaId])) {
                $aggregated[$pvaId] = [
                    'pva_id' => $pvaId,
                    'quantity' => 0.0,
                    'price' => $price,
                ];
            }
            $aggregated[$pvaId]['quantity'] += $qty;
            if ($price !== null) {
                $aggregated[$pvaId]['price'] = $price;
            }
        }

        if ($aggregated === []) {
            $this->jsonError(422, 'EMPTY_LINES', 'Ajoutez au moins un article au transfert.');
        }

        $owned = $this->accountOwnedPvaIds($accountId, array_keys($aggregated));
        $missing = array_diff(array_keys($aggregated), $owned);
        if ($missing !== []) {
            $this->jsonError(422, 'INVALID_PVA', 'Articles introuvables pour ce compte: ' . implode(', ', $missing));
        }

        $costs = $this->resolveUnitCosts($accountId, array_keys($aggregated));
        ksort($aggregated);

        foreach ($aggregated as $pvaId => &$row) {
            if ($row['price'] === null) {
                $row['price'] = round((float) ($costs[$pvaId]['unit_cost'] ?? 0), 2);
            }
        }
        unset($row);

        return array_values($aggregated);
    }

    public function create(int $accountId, AccountUser $actor, array $payload): array
    {
        return DB::transaction(function () use ($accountId, $actor, $payload) {
            $fromRaw = (int) ($payload['from_warehouse_id'] ?? $payload['from_warehouse'] ?? 0);
            $toRaw = (int) ($payload['to_warehouse_id'] ?? $payload['to_warehouse'] ?? 0);

            if ($fromRaw <= 0 || $toRaw <= 0) {
                $this->jsonError(422, 'INVALID_WAREHOUSE', 'Les entrepôts source et destination sont obligatoires.');
            }

            $fromWarehouse = $this->resolveAccountWarehouse($fromRaw, $accountId, true);
            $toWarehouse = $this->resolveAccountWarehouse($toRaw, $accountId, true);

            if ((int) $fromWarehouse->id === (int) $toWarehouse->id) {
                $this->jsonError(422, 'SAME_WAREHOUSE', "L'entrepôt de destination doit être différent de l'entrepôt source.");
            }

            $rawLines = $payload['lines'] ?? $payload['productVariationAttributes'] ?? [];
            $lines = $this->normalizeInputLines(is_array($rawLines) ? $rawLines : [], $accountId);

            $mouvementTypeId = in_array((int) ($payload['mouvement_type_id'] ?? 0), [MouvementType::MOVE, MouvementType::TRANSFER], true)
                ? (int) $payload['mouvement_type_id']
                : MouvementType::TRANSFER;

            $codeController = $payload['code_controller'] ?? ($mouvementTypeId === MouvementType::TRANSFER ? 'Transfert' : 'Deplacement');
            $code = $this->generateCode($accountId, $codeController, 'TRF');

            $transferData = [
                'code' => $code,
                'mouvement_type_id' => $mouvementTypeId,
                'from_warehouse' => (int) $fromWarehouse->id,
                'to_warehouse' => (int) $toWarehouse->id,
                'from_nature' => (int) ($fromWarehouse->warehouse_nature_id ?? 1),
                'to_nature' => (int) ($toWarehouse->warehouse_nature_id ?? 1),
                'description' => isset($payload['description']) ? mb_substr(trim((string) $payload['description']), 0, 1000) : null,
                'statut' => 0,
                'account_user_id' => (int) $actor->id,
            ];

            if (Schema::hasColumn('mouvements', 'account_id')) {
                $transferData['account_id'] = $accountId;
            }
            if (Schema::hasColumn('mouvements', 'transfer_status')) {
                $transferData['transfer_status'] = Mouvement::TRANSFER_DRAFT;
                $transferData['source_stock_applied'] = false;
                $transferData['destination_stock_applied'] = false;
            }

            $transfer = Mouvement::create($transferData);

            foreach ($lines as $line) {
                MouvementPva::create([
                    'mouvement_id' => (int) $transfer->id,
                    'product_variation_attribute_id' => (int) $line['pva_id'],
                    'quantity' => (float) $line['quantity'],
                    'price' => (float) $line['price'],
                    'account_user_id' => (int) $actor->id,
                    'statut' => 1,
                ]);
            }

            $overrideOptions = [
                'force_negative_stock' => !empty($payload['force_negative_stock']),
                'override_reason' => $payload['override_reason'] ?? null,
            ];

            if (!empty($payload['dispatch_now'])) {
                $this->dispatchInternal($transfer, $accountId, $actor, $overrideOptions);
            } elseif (!empty($payload['complete_now'])) {
                $this->dispatchInternal($transfer, $accountId, $actor, $overrideOptions);
                $this->receiveInternal($transfer, $accountId, $actor, []);
            }

            return $this->formatTransferDetail($transfer->fresh(), $accountId);
        });
    }

    public function updateDraft(int $id, int $accountId, AccountUser $actor, array $payload): array
    {
        return DB::transaction(function () use ($id, $accountId, $actor, $payload) {
            $transfer = $this->findTransferOrFail($id, $accountId, true);
            $status = $this->effectiveStatus($transfer);

            if ($status !== Mouvement::TRANSFER_DRAFT) {
                $this->jsonError(422, 'TRANSFER_NOT_DRAFT', 'Seuls les transferts en brouillon peuvent être modifiés.');
            }

            $fromId = $transfer->from_warehouse ? (int) $transfer->from_warehouse : 0;
            $toId = $transfer->to_warehouse ? (int) $transfer->to_warehouse : 0;

            if (array_key_exists('from_warehouse_id', $payload) || array_key_exists('from_warehouse', $payload)) {
                $fromWh = $this->resolveAccountWarehouse((int) ($payload['from_warehouse_id'] ?? $payload['from_warehouse']), $accountId, true);
                $fromId = (int) $fromWh->id;
            }
            if (array_key_exists('to_warehouse_id', $payload) || array_key_exists('to_warehouse', $payload)) {
                $toWh = $this->resolveAccountWarehouse((int) ($payload['to_warehouse_id'] ?? $payload['to_warehouse']), $accountId, true);
                $toId = (int) $toWh->id;
            }

            if ($fromId <= 0 || $toId <= 0 || $fromId === $toId) {
                $this->jsonError(422, 'SAME_WAREHOUSE', "Les entrepôts source et destination doivent être valides et différents.");
            }

            $updates = [
                'from_warehouse' => $fromId,
                'to_warehouse' => $toId,
            ];
            if (array_key_exists('description', $payload)) {
                $updates['description'] = $payload['description'] !== null ? mb_substr(trim((string) $payload['description']), 0, 1000) : null;
            }
            if (Schema::hasColumn('mouvements', 'account_id') && empty($transfer->account_id)) {
                $updates['account_id'] = $accountId;
            }
            $transfer->update($updates);

            if (array_key_exists('lines', $payload) || array_key_exists('productVariationAttributes', $payload)) {
                $rawLines = $payload['lines'] ?? $payload['productVariationAttributes'] ?? [];
                $lines = $this->normalizeInputLines(is_array($rawLines) ? $rawLines : [], $accountId);

                MouvementPva::where('mouvement_id', $transfer->id)->delete();
                foreach ($lines as $line) {
                    MouvementPva::create([
                        'mouvement_id' => (int) $transfer->id,
                        'product_variation_attribute_id' => (int) $line['pva_id'],
                        'quantity' => (float) $line['quantity'],
                        'price' => (float) $line['price'],
                        'account_user_id' => (int) $actor->id,
                        'statut' => 1,
                    ]);
                }
            }

            return $this->formatTransferDetail($transfer->fresh(), $accountId);
        });
    }

    public function dispatch(int $id, int $accountId, AccountUser $actor, array $options = []): array
    {
        return DB::transaction(function () use ($id, $accountId, $actor, $options) {
            $transfer = $this->findTransferOrFail($id, $accountId, true);
            $this->dispatchInternal($transfer, $accountId, $actor, $options);
            return $this->formatTransferDetail($transfer->fresh(), $accountId);
        });
    }

    private function dispatchInternal(Mouvement $transfer, int $accountId, AccountUser $actor, array $options): void
    {
        $status = $this->effectiveStatus($transfer);
        if ($status !== Mouvement::TRANSFER_DRAFT) {
            $this->jsonError(409, 'INVALID_TRANSFER_STATE', "Ce transfert ne peut pas être expédié (statut actuel: {$status}).");
        }

        $lines = MouvementPva::where('mouvement_id', $transfer->id)
            ->where('statut', 1)
            ->orderBy('product_variation_attribute_id', 'asc')
            ->lockForUpdate()
            ->get();

        if ($lines->isEmpty()) {
            $this->jsonError(422, 'EMPTY_LINES', 'Impossible d\'expédier un transfert sans articles.');
        }

        $fromWarehouseId = (int) $transfer->from_warehouse;
        $demandsByPva = [];
        foreach ($lines as $line) {
            $pid = (int) $line->product_variation_attribute_id;
            $qty = (float) $line->quantity;
            if ($pid > 0 && $qty > 0) {
                $demandsByPva[$pid] = ($demandsByPva[$pid] ?? 0.0) + $qty;
            }
        }
        ksort($demandsByPva);

        $guardOptions = [
            'account_id' => $accountId,
            'account_user' => $actor,
            'force_negative_stock' => !empty($options['force_negative_stock']),
            'override_reason' => $options['override_reason'] ?? null,
        ];

        // Throws InsufficientStockException (422) if blocked; returns shortages when overridden with reason.
        $shortages = StockGuard::checkOrFail($fromWarehouseId, $demandsByPva, $guardOptions);

        foreach ($lines as $line) {
            $this->movementService->mouve($line, $transfer, [
                'apply_from' => true,
                'apply_to' => false,
                'skip_guard' => true,
                'account_id' => $accountId,
                'account_user' => $actor,
            ]);
        }

        foreach ($shortages as $s) {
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
                    Mouvement::class,
                    (int) $transfer->id
                );
            }
        }

        $transfer->update([
            'account_id' => $accountId,
            'statut' => 0,
            'transfer_status' => Mouvement::TRANSFER_IN_TRANSIT,
            'source_stock_applied' => true,
            'destination_stock_applied' => false,
            'dispatched_at' => now(),
            'dispatched_by' => (int) $actor->id,
        ]);
        NavBadgeService::forget($accountId, 'in_transit_transfers', 'low_stock_alerts');
    }

    public function receive(int $id, int $accountId, AccountUser $actor, array $payload = []): array
    {
        return DB::transaction(function () use ($id, $accountId, $actor, $payload) {
            $transfer = $this->findTransferOrFail($id, $accountId, true);
            $this->receiveInternal($transfer, $accountId, $actor, $payload);
            return $this->formatTransferDetail($transfer->fresh(), $accountId);
        });
    }

    private function receiveInternal(Mouvement $transfer, int $accountId, AccountUser $actor, array $payload): void
    {
        $status = $this->effectiveStatus($transfer);
        if ($status === Mouvement::TRANSFER_RECEIVED) {
            $this->jsonError(409, 'ALREADY_RECEIVED', 'Ce transfert a déjà été réceptionné.');
        }
        if ($status !== Mouvement::TRANSFER_IN_TRANSIT) {
            $this->jsonError(422, 'INVALID_TRANSFER_STATE', "Seuls les transferts en transit peuvent être réceptionnés (statut actuel: {$status}).");
        }

        $lines = MouvementPva::where('mouvement_id', $transfer->id)
            ->where('statut', 1)
            ->orderBy('product_variation_attribute_id', 'asc')
            ->lockForUpdate()
            ->get();

        if ($lines->isEmpty()) {
            $this->jsonError(422, 'EMPTY_LINES', 'Aucune ligne à réceptionner.');
        }

        $inputByPva = [];
        if (!empty($payload['lines']) && is_array($payload['lines'])) {
            foreach ($payload['lines'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int) ($row['pva_id'] ?? $row['product_variation_attribute_id'] ?? $row['id'] ?? 0);
                if ($pid > 0) {
                    $inputByPva[$pid] = $row;
                }
            }
        }

        $toWarehouseId = (int) $transfer->to_warehouse;
        $damagedLines = [];
        $usableReceivedPvaIds = [];

        foreach ($lines as $line) {
            $pid = (int) $line->product_variation_attribute_id;
            $dispatchedQty = (float) $line->quantity;

            $input = $inputByPva[$pid] ?? null;
            $receivedQty = ($input !== null && array_key_exists('received_quantity', $input))
                ? (float) $input['received_quantity']
                : $dispatchedQty;
            $damagedQty = ($input !== null && array_key_exists('damaged_quantity', $input))
                ? (float) $input['damaged_quantity']
                : 0.0;
            $reason = ($input !== null && isset($input['discrepancy_reason']))
                ? mb_substr(trim((string) $input['discrepancy_reason']), 0, 255)
                : null;

            if ($receivedQty < 0 || $damagedQty < 0) {
                throw ValidationException::withMessages([
                    'lines' => "Quantités négatives interdites pour la variation #{$pid}.",
                ]);
            }

            if (round($receivedQty + $damagedQty, 4) > round($dispatchedQty, 4)) {
                throw ValidationException::withMessages([
                    'lines' => "La somme reçue + endommagée dépasse la quantité expédiée ({$dispatchedQty}) pour la variation #{$pid}.",
                ]);
            }

            // Safeguard 3: skip normal-rayon mouve() & BackInStockTriggerService when received_quantity == 0.
            if ($receivedQty > 0) {
                $this->movementService->mouve($line, $transfer, [
                    'apply_from' => false,
                    'apply_to' => true,
                    'quantity_override' => $receivedQty,
                    'skip_guard' => true,
                    'account_id' => $accountId,
                    'account_user' => $actor,
                ]);
                $usableReceivedPvaIds[] = $pid;
            }

            if ($damagedQty > 0) {
                $damagedLines[] = [
                    'pva_id' => $pid,
                    'quantity' => $damagedQty,
                    'price' => (float) $line->price,
                    'reason' => $reason,
                ];
            }

            $shortageQty = round($dispatchedQty - $receivedQty - $damagedQty, 2);
            if ($shortageQty > 0) {
                $auditReason = $reason ?: "Manquant en transit ({$transfer->code})";
                $this->movementService->logStockAuditRow(
                    $accountId,
                    $toWarehouseId,
                    $pid,
                    $dispatchedQty,
                    round($receivedQty + $damagedQty, 2),
                    $auditReason,
                    (int) $actor->id,
                    'transfer_shortage',
                    Mouvement::class,
                    (int) $transfer->id
                );
            }

            $line->update([
                'received_quantity' => round($receivedQty, 2),
                'damaged_quantity' => round($damagedQty, 2),
                'discrepancy_reason' => $reason ?: null,
            ]);
        }

        // Route damaged units into destination quarantine rayon (natureId = 2)
        $discrepancyMouvementId = null;
        if ($damagedLines !== []) {
            $quarantineWarehouseId = $this->movementService->resolveOperationalWarehouseId($toWarehouseId, $accountId, 2);

            $damagedMvtData = [
                'code' => $this->generateCode($accountId, 'Deplacement', 'TRF-DMG'),
                'mouvement_type_id' => MouvementType::MOVE,
                'from_warehouse' => null,
                'to_warehouse' => $quarantineWarehouseId,
                'to_nature' => 2,
                'description' => 'Rebut réception transfert ' . $transfer->code,
                'statut' => 1,
                'account_user_id' => (int) $actor->id,
            ];
            if (Schema::hasColumn('mouvements', 'account_id')) {
                $damagedMvtData['account_id'] = $accountId;
            }

            $damagedMvt = Mouvement::create($damagedMvtData);

            foreach ($damagedLines as $dl) {
                $dmgLine = MouvementPva::create([
                    'mouvement_id' => (int) $damagedMvt->id,
                    'product_variation_attribute_id' => (int) $dl['pva_id'],
                    'quantity' => (float) $dl['quantity'],
                    'price' => (float) $dl['price'],
                    'discrepancy_reason' => $dl['reason'],
                    'account_user_id' => (int) $actor->id,
                    'statut' => 1,
                ]);

                $this->movementService->mouve($dmgLine, $damagedMvt, [
                    'apply_from' => false,
                    'apply_to' => true,
                    'skip_guard' => true,
                    'account_id' => $accountId,
                    'account_user' => $actor,
                ]);
            }

            $discrepancyMouvementId = (int) $damagedMvt->id;
        }

        $transfer->update([
            'account_id' => $accountId,
            'statut' => 1,
            'transfer_status' => Mouvement::TRANSFER_RECEIVED,
            'destination_stock_applied' => true,
            'received_at' => now(),
            'received_by' => (int) $actor->id,
            'discrepancy_mouvement_id' => $discrepancyMouvementId,
        ]);

        NavBadgeService::forget($accountId, 'in_transit_transfers', 'low_stock_alerts');
        // Fire back-in-stock hook ONLY for usable units received into normal rayon
        $uniqueUsable = array_values(array_unique($usableReceivedPvaIds));
        if ($uniqueUsable !== []) {
            DB::afterCommit(function () use ($accountId, $uniqueUsable, $toWarehouseId) {
                app(BackInStockTriggerService::class)->handleStockEntered($accountId, $uniqueUsable, $toWarehouseId);
            });
        }
    }

    public function cancelOrReverse(int $id, int $accountId, AccountUser $actor, array $options = []): array
    {
        return DB::transaction(function () use ($id, $accountId, $actor, $options) {
            $transfer = $this->findTransferOrFail($id, $accountId, true);
            $status = $this->effectiveStatus($transfer);

            if ($status === Mouvement::TRANSFER_CANCELLED) {
                $this->jsonError(409, 'ALREADY_CANCELLED', 'Ce transfert est déjà annulé.');
            }

            if ($status === Mouvement::TRANSFER_DRAFT) {
                $transfer->update([
                    'account_id' => $accountId,
                    'statut' => 0,
                    'transfer_status' => Mouvement::TRANSFER_CANCELLED,
                    'cancelled_at' => now(),
                    'cancelled_by' => (int) $actor->id,
                ]);

                NavBadgeService::forget($accountId, 'in_transit_transfers', 'low_stock_alerts');
                return $this->formatTransferDetail($transfer->fresh(), $accountId);
            }

            $lines = MouvementPva::where('mouvement_id', $transfer->id)
                ->where('statut', 1)
                ->orderBy('product_variation_attribute_id', 'asc')
                ->lockForUpdate()
                ->get();

            $fromWarehouseId = $transfer->from_warehouse ? (int) $transfer->from_warehouse : null;
            $toWarehouseId = $transfer->to_warehouse ? (int) $transfer->to_warehouse : null;
            $sourceApplied = (bool) ($transfer->source_stock_applied ?? ($status !== Mouvement::TRANSFER_DRAFT));
            $destApplied = (bool) ($transfer->destination_stock_applied ?? ($status === Mouvement::TRANSFER_RECEIVED));

            $discrepancyMvt = $transfer->discrepancy_mouvement_id
                ? Mouvement::where('id', (int) $transfer->discrepancy_mouvement_id)->lockForUpdate()->first()
                : null;
            $quarantineWarehouseId = ($discrepancyMvt && (int) $discrepancyMvt->statut === 1 && $discrepancyMvt->to_warehouse)
                ? (int) $discrepancyMvt->to_warehouse
                : null;

            $guardOptions = [
                'account_id' => $accountId,
                'account_user' => $actor,
                'force_negative_stock' => !empty($options['force_negative_stock']),
                'override_reason' => $options['override_reason'] ?? null,
            ];

            $normalDemands = [];
            $quarantineDemands = [];
            $restoreFromDemands = [];

            foreach ($lines as $line) {
                $pid = (int) $line->product_variation_attribute_id;
                $dispatchedQty = (float) $line->quantity;
                if ($pid <= 0 || $dispatchedQty <= 0) {
                    continue;
                }

                if ($sourceApplied) {
                    $restoreFromDemands[$pid] = ($restoreFromDemands[$pid] ?? 0.0) + $dispatchedQty;
                }

                if ($status === Mouvement::TRANSFER_RECEIVED && $destApplied) {
                    $receivedQty = $line->received_quantity !== null ? (float) $line->received_quantity : $dispatchedQty;
                    $damagedQty = (float) ($line->damaged_quantity ?? 0);

                    if ($receivedQty > 0 && $toWarehouseId) {
                        $normalDemands[$pid] = ($normalDemands[$pid] ?? 0.0) + $receivedQty;
                    }
                    if ($damagedQty > 0 && $quarantineWarehouseId) {
                        $quarantineDemands[$pid] = ($quarantineDemands[$pid] ?? 0.0) + $damagedQty;
                    }
                }
            }

            // Safeguard 3: Run batched StockGuard::checkOrFail() on BOTH destination normal rayon AND quarantine rayon BEFORE reversing any stock!
            $overrideShortages = [];
            if ($normalDemands !== [] && $toWarehouseId) {
                ksort($normalDemands);
                $normalShortages = StockGuard::checkOrFail($toWarehouseId, $normalDemands, $guardOptions);
                $overrideShortages = array_merge($overrideShortages, $normalShortages);
            }
            if ($quarantineDemands !== [] && $quarantineWarehouseId) {
                ksort($quarantineDemands);
                $quarantineShortages = StockGuard::checkOrFail($quarantineWarehouseId, $quarantineDemands, $guardOptions);
                $overrideShortages = array_merge($overrideShortages, $quarantineShortages);
            }

            // Lock all involved (warehouse_id, pva_id) pairs deterministically
            $pairs = [];
            if ($fromWarehouseId) {
                foreach (array_keys($restoreFromDemands) as $pid) {
                    $pairs["{$fromWarehouseId}:{$pid}"] = [$fromWarehouseId, $pid];
                }
            }
            if ($toWarehouseId) {
                foreach (array_keys($normalDemands) as $pid) {
                    $pairs["{$toWarehouseId}:{$pid}"] = [$toWarehouseId, $pid];
                }
            }
            if ($quarantineWarehouseId) {
                foreach (array_keys($quarantineDemands) as $pid) {
                    $pairs["{$quarantineWarehouseId}:{$pid}"] = [$quarantineWarehouseId, $pid];
                }
            }

            usort($pairs, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $locked = [];
            foreach ($pairs as [$wid, $pid]) {
                $locked["{$wid}:{$pid}"] = $this->movementService->lockOrCreateWarehousePva($wid, $pid);
            }

            $now = now();

            // Deduct destination normal rayon
            if ($toWarehouseId) {
                foreach ($normalDemands as $pid => $qty) {
                    DB::table('warehouse_pva')
                        ->where('id', $locked["{$toWarehouseId}:{$pid}"]->id)
                        ->decrement('quantity', $qty, ['updated_at' => $now]);
                }
            }

            // Deduct destination quarantine rayon & deactivate discrepancy movement
            if ($quarantineWarehouseId && $discrepancyMvt) {
                foreach ($quarantineDemands as $pid => $qty) {
                    DB::table('warehouse_pva')
                        ->where('id', $locked["{$quarantineWarehouseId}:{$pid}"]->id)
                        ->decrement('quantity', $qty, ['updated_at' => $now]);
                }
                MouvementPva::where('mouvement_id', $discrepancyMvt->id)->update(['statut' => 0]);
                $discrepancyMvt->update(['statut' => 0]);
            }

            // Restore source warehouse
            if ($fromWarehouseId) {
                foreach ($restoreFromDemands as $pid => $qty) {
                    DB::table('warehouse_pva')
                        ->where('id', $locked["{$fromWarehouseId}:{$pid}"]->id)
                        ->increment('quantity', $qty, ['updated_at' => $now]);
                }
            }

            // Audit negative stock overrides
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
                        Mouvement::class,
                        (int) $transfer->id
                    );
                }
            }

            $transfer->update([
                'account_id' => $accountId,
                'statut' => 0,
                'transfer_status' => Mouvement::TRANSFER_CANCELLED,
                'source_stock_applied' => false,
                'destination_stock_applied' => false,
                'cancelled_at' => $now,
                'cancelled_by' => (int) $actor->id,
            ]);

            NavBadgeService::forget($accountId, 'in_transit_transfers', 'low_stock_alerts');
            return $this->formatTransferDetail($transfer->fresh(), $accountId);
        });
    }

    public function delete(int $id, int $accountId): array
    {
        return DB::transaction(function () use ($id, $accountId) {
            $transfer = $this->findTransferOrFail($id, $accountId, true);
            $status = $this->effectiveStatus($transfer);

            if (!in_array($status, [Mouvement::TRANSFER_DRAFT, Mouvement::TRANSFER_CANCELLED], true)) {
                $this->jsonError(422, 'CANNOT_DELETE_ACTIVE_TRANSFER', 'Seuls les transferts en brouillon ou annulés peuvent être supprimés.');
            }

            MouvementPva::where('mouvement_id', $transfer->id)->delete();
            NavBadgeService::forget($accountId, 'in_transit_transfers', 'low_stock_alerts');
            $transfer->delete();

            return ['id' => (int) $transfer->id, 'deleted' => true];
        });
    }

    public function generatePdf(int $id, int $accountId): string
    {
        $detail = $this->show($id, $accountId);

        $viewData = [
            'code' => $detail['code'],
            'status' => $detail['transfer_status'],
            'description' => $detail['description'],
            'user' => $detail['user']['name'] ?? 'Système',
            'fromWarehouse' => $detail['from_warehouse']['display_title'] ?? '—',
            'toWarehouse' => $detail['to_warehouse']['display_title'] ?? '—',
            'createdAt' => $detail['created_at'],
            'dispatchedAt' => $detail['dispatched_at'],
            'receivedAt' => $detail['received_at'],
            'products' => array_map(fn (array $l) => [
                'title' => $l['product_title'] . ($l['variation'] ? ' : ' . $l['variation'] : ''),
                'quantity' => $l['quantity'],
                'received_quantity' => $l['received_quantity'],
                'damaged_quantity' => $l['damaged_quantity'],
                'shortage_quantity' => $l['shortage_quantity'],
                'price' => $l['price'],
                'discrepancy_reason' => $l['discrepancy_reason'],
            ], $detail['lines']),
            'total' => $detail['total_value'],
            'totalQuantity' => $detail['total_quantity'],
            'totalReceived' => $detail['total_received_quantity'],
            'totalDamaged' => $detail['total_damaged_quantity'],
            'totalShortage' => $detail['total_shortage_quantity'],
        ];

        $html = view('pdf.deplacement', $viewData)->render();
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

    public function generateInventoryPdf(int $id, int $accountId): string
    {
        $transfer = $this->findTransferOrFail($id, $accountId);
        $transfer->load(['fromWarehouse', 'toWarehouse', 'mouvementPvas.productVariationAttribute.product', 'mouvementPvas.productVariationAttribute.variationAttribute.childVariationAttributes.attribute', 'inventories.inventoryPvas.productVariationAttribute.product', 'inventories.inventoryPvas.productVariationAttribute.variationAttribute.childVariationAttributes.attribute']);

        $datas = [
            'code' => (string) $transfer->code,
            'status' => $this->effectiveStatus($transfer),
            'fromWarehouse' => [
                'title' => $transfer->fromWarehouse?->title ?? '—',
                'products' => [],
            ],
            'toWarehouse' => [
                'title' => $transfer->toWarehouse?->title ?? '—',
                'products' => [],
            ],
        ];

        $beforeInventory = $transfer->inventories->where('warehouse_id', $transfer->from_warehouse)->values();
        $afterInventory = $transfer->inventories->where('warehouse_id', $transfer->to_warehouse)->values();

        if ($beforeInventory->isNotEmpty() && $beforeInventory->first()?->inventoryPvas) {
            foreach ($beforeInventory->first()->inventoryPvas as $invPva) {
                $pva = $invPva->productVariationAttribute;
                $datas['fromWarehouse']['products'][$invPva->product_variation_attribute_id] = [
                    'title' => ($pva?->product?->title ?? 'Article') . ' : ' . $this->variationLabel($pva),
                    'before' => $invPva->quantity,
                    'after' => '—',
                    'quantity' => 0,
                    'received' => '—',
                    'damaged' => 0,
                    'shortage' => 0,
                ];
            }
            if ($beforeInventory->count() > 1 && $beforeInventory->last()?->inventoryPvas) {
                foreach ($beforeInventory->last()->inventoryPvas as $invPva) {
                    $datas['fromWarehouse']['products'][$invPva->product_variation_attribute_id]['after'] = $invPva->quantity;
                }
            }
        }

        if ($afterInventory->isNotEmpty() && $afterInventory->first()?->inventoryPvas) {
            foreach ($afterInventory->first()->inventoryPvas as $invPva) {
                $pva = $invPva->productVariationAttribute;
                $datas['toWarehouse']['products'][$invPva->product_variation_attribute_id] = [
                    'title' => ($pva?->product?->title ?? 'Article') . ' : ' . $this->variationLabel($pva),
                    'before' => $invPva->quantity,
                    'after' => '—',
                    'quantity' => 0,
                    'received' => '—',
                    'damaged' => 0,
                    'shortage' => 0,
                ];
            }
            if ($afterInventory->count() > 1 && $afterInventory->last()?->inventoryPvas) {
                foreach ($afterInventory->last()->inventoryPvas as $invPva) {
                    $datas['toWarehouse']['products'][$invPva->product_variation_attribute_id]['after'] = $invPva->quantity;
                }
            }
        }

        $status = $this->effectiveStatus($transfer);
        foreach ($transfer->mouvementPvas as $mp) {
            $pid = (int) $mp->product_variation_attribute_id;
            $pva = $mp->productVariationAttribute;
            $title = ($pva?->product?->title ?? 'Article #' . $pid) . ' : ' . $this->variationLabel($pva);
            $dispatched = (float) $mp->quantity;
            $received = $mp->received_quantity !== null
                ? (float) $mp->received_quantity
                : ($status === Mouvement::TRANSFER_RECEIVED ? $dispatched : null);
            $damaged = (float) ($mp->damaged_quantity ?? 0);
            $shortage = $received !== null ? max(0.0, round($dispatched - $received - $damaged, 2)) : 0.0;

            if (!isset($datas['fromWarehouse']['products'][$pid])) {
                $datas['fromWarehouse']['products'][$pid] = [
                    'title' => $title,
                    'before' => '—',
                    'after' => '—',
                ];
            }
            $datas['fromWarehouse']['products'][$pid]['quantity'] = $dispatched;
            $datas['fromWarehouse']['products'][$pid]['received'] = $received !== null ? $received : '—';
            $datas['fromWarehouse']['products'][$pid]['damaged'] = $damaged;
            $datas['fromWarehouse']['products'][$pid]['shortage'] = $shortage;

            if (!isset($datas['toWarehouse']['products'][$pid])) {
                $datas['toWarehouse']['products'][$pid] = [
                    'title' => $title,
                    'before' => '—',
                    'after' => '—',
                ];
            }
            $datas['toWarehouse']['products'][$pid]['quantity'] = $dispatched;
            $datas['toWarehouse']['products'][$pid]['received'] = $received !== null ? $received : '—';
            $datas['toWarehouse']['products'][$pid]['damaged'] = $damaged;
            $datas['toWarehouse']['products'][$pid]['shortage'] = $shortage;
        }

        $html = view('pdf.deplacementInventory', $datas)->render();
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

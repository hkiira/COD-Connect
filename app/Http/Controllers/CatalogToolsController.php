<?php

namespace App\Http\Controllers;

use App\Models\ProductVariationAttribute;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderPva;
use App\Models\SupplierPva;
use App\Models\Warehouse;
use App\Http\Controllers\DefaultCodeController;
use App\Services\CatalogHygieneService;
use App\Services\CatalogImportExportService;
use App\Services\CatalogStockService;
use App\Services\InventorySettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stock monitoring (alerts, reconciliation, adjustment) and catalog CSV tools
 * (export, import preview/commit, bulk edit). Everything is limited to the
 * authenticated user's account.
 */
class CatalogToolsController extends Controller
{
    public function __construct(
        private readonly CatalogStockService $stock,
        private readonly CatalogImportExportService $files,
        private readonly InventorySettingsService $inventorySettings,
    ) {
    }

    private function accountId(): int
    {
        return (int) getAccountUser()->account_id;
    }

    // region settings

    public function inventorySettings(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->inventorySettings->forAccount($this->accountId()),
        ]);
    }

    public function updateInventorySettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'block_negative_stock' => ['sometimes', 'nullable', 'boolean'],
            'allow_negative_stock_override' => ['sometimes', 'boolean'],
            'default_low_stock_threshold' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventorySettings->update($this->accountId(), $data),
        ]);
    }

    // endregion

    // region stock

    public function stockAlerts(Request $request): JsonResponse
    {
        $window = $request->filled('window') ? (int) $request->input('window') : null;
        $coverDays = $request->filled('cover_days') ? (int) $request->input('cover_days') : null;
        $limit = (int) $request->input('limit', 200);
        $warehouseId = $request->filled('warehouse_id') ? (int) $request->input('warehouse_id') : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->stock->alerts($this->accountId(), $limit, $window, $coverDays, $warehouseId),
        ]);
    }

    public function generateSupplierOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'merge_open_order' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.pva_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:1'],
            'items.*.price' => ['nullable', 'numeric'],
        ]);

        $accountId = $this->accountId();
        $accountUserId = getAccountUser()->id;

        // Validate supplier belongs to this account
        $supplierExists = Supplier::where('id', $data['supplier_id'])
            ->where('account_id', $accountId)
            ->whereNull('deleted_at')
            ->exists();
        if (! $supplierExists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier not found for this account.',
                'errors' => ['supplier_id' => ['Supplier not found for this account.']],
            ], 422);
        }

        // Validate warehouse (no silent fallback on invalid warehouse_id)
        if ($request->filled('warehouse_id')) {
            $warehouseId = (int) $data['warehouse_id'];
            $warehouseExists = Warehouse::where('id', $warehouseId)
                ->where('account_id', $accountId)
                ->whereNull('deleted_at')
                ->exists();
            if (! $warehouseExists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Warehouse not found for this account.',
                    'errors' => ['warehouse_id' => ['Warehouse not found for this account.']],
                ], 422);
            }
        } else {
            $warehouseId = Warehouse::where(['account_id' => $accountId, 'warehouse_type_id' => 1, 'statut' => 1])
                ->whereNull('deleted_at')
                ->value('id');
            if (! $warehouseId) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No active root warehouse found for this account.',
                    'errors' => ['warehouse_id' => ['No active root warehouse found for this account.']],
                ], 422);
            }
            $warehouseId = (int) $warehouseId;
        }

        // Validate every pva_id belongs to this account
        $itemPvaIds = array_values(array_unique(array_map(fn ($item) => (int) $item['pva_id'], $data['items'])));
        $ownedPvaIds = ProductVariationAttribute::whereIn('id', $itemPvaIds)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($accountId) {
                $q->where('account_id', $accountId)
                    ->orWhereIn('product_id', fn ($sub) => $sub->select('product_id')->from('account_product')->where('account_id', $accountId));
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $invalidPvaIds = array_values(array_diff($itemPvaIds, $ownedPvaIds));
        if ($invalidPvaIds !== []) {
            return response()->json([
                'status' => 'error',
                'message' => 'One or more variations do not belong to this account.',
                'errors' => ['items' => ['Invalid variation IDs: ' . implode(', ', $invalidPvaIds)]],
            ], 422);
        }

        $warnings = [];
        $wasMerged = false;

        $order = DB::transaction(function () use ($data, $accountId, $accountUserId, $warehouseId, &$warnings, &$wasMerged) {
            $order = null;
            if (! empty($data['merge_open_order'])) {
                $order = SupplierOrder::where('supplier_id', $data['supplier_id'])
                    ->where('warehouse_id', $warehouseId)
                    ->whereIn('statut', [SupplierOrder::STATUS_PENDING, SupplierOrder::STATUS_PARTIAL])
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->first();
                $wasMerged = $order !== null;
            }

            if (! $order) {
                $order = SupplierOrder::create([
                    'code' => DefaultCodeController::getAccountCode('SupplierOrder', $accountId),
                    'supplier_id' => $data['supplier_id'],
                    'account_user_id' => $accountUserId,
                    'warehouse_id' => $warehouseId,
                    'statut' => SupplierOrder::STATUS_PENDING,
                ]);
            }

            foreach ($data['items'] as $item) {
                $pvaId = (int) $item['pva_id'];
                $incomingPrice = isset($item['price']) ? (float) $item['price'] : 0.0;

                $catalogPrice = (float) (SupplierPva::where('supplier_id', $data['supplier_id'])
                    ->where('product_variation_attribute_id', $pvaId)
                    ->where('statut', 1)
                    ->value('price') ?? 0);

                if ($incomingPrice > 0 && $catalogPrice > 0 && abs($incomingPrice - $catalogPrice) >= 0.01) {
                    $warnings[] = [
                        'pva_id' => $pvaId,
                        'existing_price' => $catalogPrice,
                        'incoming_price' => $incomingPrice,
                        'source' => 'supplier_catalog',
                        'message' => "Price mismatch vs supplier catalog ({$catalogPrice} vs {$incomingPrice}) for variation #{$pvaId}.",
                    ];
                }

                $existingLine = SupplierOrderPva::where('supplier_order_id', $order->id)
                    ->where('product_variation_attribute_id', $pvaId)
                    ->whereNull('supplier_receipt_id')
                    ->whereNull('deleted_at')
                    ->first();

                if ($existingLine) {
                    $existingPrice = (float) $existingLine->price;
                    if ($incomingPrice > 0 && $existingPrice > 0 && abs($incomingPrice - $existingPrice) >= 0.01) {
                        $warnings[] = [
                            'pva_id' => $pvaId,
                            'existing_price' => $existingPrice,
                            'incoming_price' => $incomingPrice,
                            'source' => 'order_line',
                            'message' => "Price mismatch vs existing order line ({$existingPrice} vs {$incomingPrice}) for variation #{$pvaId}.",
                        ];
                    }

                    $existingLine->update([
                        'quantity' => (float) $existingLine->quantity + (float) $item['quantity'],
                        'price' => $incomingPrice > 0 ? $incomingPrice : $existingLine->price,
                    ]);
                } else {
                    SupplierOrderPva::create([
                        'supplier_order_id' => $order->id,
                        'supplier_receipt_id' => null,
                        'product_variation_attribute_id' => $pvaId,
                        'quantity' => $item['quantity'],
                        'received_quantity' => 0,
                        'cancelled_quantity' => 0,
                        'hors_commande_quantity' => 0,
                        'price' => $incomingPrice,
                        'sop_type_id' => 1,
                        'statut' => 1,
                        'account_user_id' => $accountUserId,
                    ]);
                }
            }

            return $order;
        });

        return response()->json([
            'status' => 'success',
            'data' => $order->load('supplier'),
            'merged' => $wasMerged,
            'warnings' => $warnings,
            'message' => 'Supplier order generated successfully',
        ]);
    }

    public function stockReconciliation(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $this->stock->reconciliation($this->accountId())]);
    }

    public function stockAdjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_pva_id'     => ['required', 'integer'],
            'quantity'             => ['required', 'numeric'],
            'reason'               => ['required', 'string', 'min:3', 'max:255'],
            'force_negative_stock' => ['sometimes', 'boolean'],
            'override_reason'      => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $result = $this->stock->adjust(
            $this->accountId(),
            (int) $data['warehouse_pva_id'],
            (float) $data['quantity'],
            $data['reason'],
            getAccountUser()->id,
            [
                'force_negative_stock' => (bool) ($data['force_negative_stock'] ?? false),
                'override_reason'      => $data['override_reason'] ?? null,
                'account_user'         => getAccountUser(),
            ]
        );

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    // endregion

    // region files

    /**
     * Paginated account-scoped product picker for Bulk Edit & Export filters.
     * GET api/catalog-tools/picker
     */
    public function picker(Request $request): JsonResponse
    {
        $accountId = $this->accountId();
        $perPage = max(1, min(100, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));

        $rawIds = $request->query('ids');
        $ids = [];
        if (is_array($rawIds)) {
            $ids = array_map('intval', $rawIds);
        } elseif (is_string($rawIds) && trim($rawIds) !== '') {
            $ids = array_map('intval', explode(',', $rawIds));
        }
        $cleanIds = array_values(array_unique(array_filter($ids, fn ($id) => $id > 0)));

        $filters = [
            'ids' => $cleanIds,
            'search' => $request->query('search'),
            'status' => $request->query('status'),
            'brand_id' => $request->query('brand_id'),
            'category_id' => $request->query('category_id'),
            'supplier_id' => $request->query('supplier_id'),
        ];

        $query = DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId));

        $this->files->applyFilters($query, $accountId, $filters);

        $total = (clone $query)->count('p.id');

        $productRows = $query
            ->orderBy('p.title', 'asc')
            ->orderBy('p.id', 'asc')
            ->forPage($page, $perPage)
            ->selectRaw(
                "p.id, p.code, p.reference, p.title, p.statut, p.cost_price, p.compare_at_price, p.low_stock_threshold,
                (SELECT MAX(o.price) FROM offerables ofr
                    JOIN offers o ON o.id = ofr.offer_id
                    WHERE ofr.offerable_type = 'App\\\\Models\\\\Product' AND ofr.offerable_id = p.id
                    AND ofr.deleted_at IS NULL AND o.deleted_at IS NULL
                    AND o.account_id = ? AND o.offer_type_id = 1 AND o.statut = 1) as price,
                (SELECT b.title FROM product_brand_source pbs
                    JOIN brand_source bs ON bs.id = pbs.brand_source_id
                    JOIN brands b ON b.id = bs.brand_id
                    WHERE pbs.product_id = p.id AND bs.account_id = ? AND pbs.deleted_at IS NULL AND b.deleted_at IS NULL
                    LIMIT 1) as brand,
                (SELECT GROUP_CONCAT(DISTINCT t.title SEPARATOR ' / ') FROM taxonomy_product tp
                    JOIN account_product ap ON ap.id = tp.account_product_id
                    JOIN taxonomies t ON t.id = tp.taxonomy_id
                    WHERE ap.product_id = p.id AND ap.account_id = ? AND tp.deleted_at IS NULL AND t.deleted_at IS NULL) as categories,
                (SELECT COUNT(*) FROM product_variation_attribute pva
                    WHERE pva.product_id = p.id AND pva.deleted_at IS NULL) as variations_count,
                (SELECT COALESCE(SUM(wp.quantity), 0) FROM product_variation_attribute pva
                    JOIN warehouse_pva wp ON wp.product_variation_attribute_id = pva.id
                    JOIN warehouses w ON w.id = wp.warehouse_id
                    WHERE pva.product_id = p.id AND pva.deleted_at IS NULL AND w.account_id = ?
                    AND w.deleted_at IS NULL AND COALESCE(w.warehouse_nature_id, 1) != 2) as stock",
                [$accountId, $accountId, $accountId, $accountId]
            )
            ->get();

        $productIds = $productRows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $variationsByProduct = [];

        if ($productIds !== []) {
            $labelSql = "(SELECT GROUP_CONCAT(CONCAT(ta.title, ': ', a.title) ORDER BY ta.title SEPARATOR ' / ')
                FROM variation_attributes va JOIN attributes a ON a.id = va.attribute_id
                JOIN type_attributes ta ON ta.id = a.types_attribute_id
                WHERE va.variation_attribute_id = pva.variation_attribute_id)";

            $pvaRows = DB::table('product_variation_attribute as pva')
                ->whereIn('pva.product_id', $productIds)
                ->whereNull('pva.deleted_at')
                ->where(function ($q) use ($accountId) {
                    $q->where('pva.account_id', $accountId)
                        ->orWhereIn('pva.product_id', fn ($sub) => $sub->select('product_id')->from('account_product')->where('account_id', $accountId));
                })
                ->orderBy('pva.product_id', 'asc')
                ->orderBy('pva.id', 'asc')
                ->selectRaw(
                    "pva.id, pva.product_id, pva.code as pva_code, pva.barcode, pva.low_stock_threshold,
                    {$labelSql} as variation,
                    (SELECT COALESCE(SUM(wp.quantity), 0) FROM warehouse_pva wp
                        JOIN warehouses w ON w.id = wp.warehouse_id
                        WHERE wp.product_variation_attribute_id = pva.id AND w.account_id = ?
                        AND w.deleted_at IS NULL AND COALESCE(w.warehouse_nature_id, 1) != 2) as stock,
                    (SELECT sp.supplier_id FROM supplier_pva sp
                        JOIN suppliers s ON s.id = sp.supplier_id
                        WHERE sp.product_variation_attribute_id = pva.id AND s.account_id = ? AND s.deleted_at IS NULL AND sp.statut = 1
                        ORDER BY sp.id ASC LIMIT 1) as supplier_id,
                    (SELECT sp.price FROM supplier_pva sp
                        JOIN suppliers s ON s.id = sp.supplier_id
                        WHERE sp.product_variation_attribute_id = pva.id AND s.account_id = ? AND s.deleted_at IS NULL AND sp.statut = 1
                        ORDER BY sp.id ASC LIMIT 1) as supplier_price",
                    [$accountId, $accountId, $accountId]
                )
                ->get();

            foreach ($pvaRows as $v) {
                $variationsByProduct[(int) $v->product_id][] = [
                    'id' => (int) $v->id,
                    'pva_id' => (int) $v->id,
                    'pva_code' => $v->pva_code,
                    'barcode' => $v->barcode,
                    'variation' => $v->variation,
                    'low_stock_threshold' => $v->low_stock_threshold !== null ? (int) $v->low_stock_threshold : null,
                    'stock' => (float) $v->stock,
                    'supplier_id' => $v->supplier_id !== null ? (int) $v->supplier_id : null,
                    'supplier_price' => $v->supplier_price !== null ? (float) $v->supplier_price : null,
                ];
            }
        }

        $rows = $productRows->map(fn ($r) => [
            'id' => (int) $r->id,
            'code' => $r->code,
            'reference' => $r->reference,
            'title' => $r->title,
            'status' => (int) $r->statut,
            'price' => $r->price !== null ? (float) $r->price : null,
            'compare_at_price' => $r->compare_at_price !== null ? (float) $r->compare_at_price : null,
            'cost_price' => $r->cost_price !== null ? (float) $r->cost_price : null,
            'low_stock_threshold' => $r->low_stock_threshold !== null ? (int) $r->low_stock_threshold : null,
            'brand' => $r->brand,
            'categories' => $r->categories,
            'variations_count' => (int) $r->variations_count,
            'variations' => $variationsByProduct[(int) $r->id] ?? [],
            'stock' => (float) $r->stock,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $rows,
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $accountId = $this->accountId();
        $filename = 'catalog-' . now()->format('Ymd-His') . '.csv';

        $rawIds = $request->query('ids');
        $ids = [];
        if (is_array($rawIds)) {
            $ids = array_map('intval', $rawIds);
        } elseif (is_string($rawIds) && trim($rawIds) !== '') {
            $ids = array_map('intval', explode(',', $rawIds));
        }

        $filters = [
            'ids' => array_values(array_unique(array_filter($ids, fn ($id) => $id > 0))),
            'status' => $request->query('status'),
            'search' => $request->query('search'),
            'brand_id' => $request->query('brand_id'),
            'category_id' => $request->query('category_id'),
            'supplier_id' => $request->query('supplier_id'),
        ];

        return response()->streamDownload(function () use ($accountId, $filters) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads accents correctly
            foreach ($this->files->export($accountId, $filters) as $row) {
                fputcsv($out, $row, CatalogImportExportService::DELIMITER);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Dry run by default; send commit=1 to write the changes. */
    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt']]);

        $result = $this->files->preview($this->accountId(), $request->file('file')->getRealPath());

        return $this->respond($request, $result);
    }

    public function bulkUpdate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids'                            => ['nullable', 'array', 'max:500', 'required_without:pva_ids'],
            'ids.*'                          => ['integer'],
            'pva_ids'                        => ['nullable', 'array', 'max:500', 'required_without:ids'],
            'pva_ids.*'                      => ['integer'],
            'fields'                         => ['required', 'array', 'min:1'],
            'fields.status'                  => ['sometimes'],
            'fields.price'                   => ['sometimes'],
            'fields.compare_at_price'        => ['sometimes'],
            'fields.cost_price'              => ['sometimes'],
            'fields.low_stock_threshold'     => ['sometimes'],
            'fields.category_id'             => ['sometimes'],
            'fields.brand_id'                => ['sometimes'],
            'fields.supplier_id'             => ['sometimes'],
            'fields.supplier_price'          => ['sometimes'],
            'fields.pva_code'                => ['sometimes'],
            'fields.barcode'                 => ['sometimes'],
            'fields.pva_low_stock_threshold' => ['sometimes'],
        ]);

        $result = $this->files->previewBulk(
            $this->accountId(),
            $data['ids'] ?? [],
            $data['fields'],
            $data['pva_ids'] ?? []
        );

        return $this->respond($request, $result);
    }

    /**
     * 1-click catalog hygiene fixes.
     * POST api/catalog-tools/hygiene/fix
     */
    public function hygieneFix(Request $request, CatalogHygieneService $hygiene): JsonResponse
    {
        $data = $request->validate([
            'action' => [
                'required',
                'string',
                'in:generate_missing_skus,fill_missing_cost,apply_low_stock_threshold,fix_price_margin_anomaly,assign_brand,assign_category,merge_duplicate_categories',
            ],
            'product_id'               => ['sometimes', 'nullable', 'integer'],
            'product_ids'              => ['sometimes', 'array'],
            'product_ids.*'            => ['integer'],
            'pva_ids'                  => ['sometimes', 'array'],
            'pva_ids.*'                => ['integer'],
            'cost_mode'                => ['sometimes', 'string', 'in:from_supplier,explicit'],
            'cost_price'               => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'price'                    => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'compare_at_price'         => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'clear_invalid_compare_at' => ['sometimes', 'boolean'],
            'low_stock_threshold'      => ['sometimes', 'nullable', 'integer', 'min:1'],
            'brand_id'                 => ['sometimes', 'integer'],
            'taxonomy_id'              => ['sometimes', 'integer'],
            'target_taxonomy_id'       => ['sometimes', 'integer'],
            'source_taxonomy_ids'      => ['sometimes', 'array'],
            'source_taxonomy_ids.*'    => ['integer'],
        ]);

        $result = $hygiene->fix($this->accountId(), $data['action'], $data, getAccountUser()->id);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    private function respond(Request $request, array $result): JsonResponse
    {
        $committed = false;
        $updatedProducts = 0;
        $updatedVariations = 0;

        if ($request->boolean('commit')) {
            if ($result['errors'] !== []) {
                return response()->json(['status' => 'error', 'message' => 'Fix the errors before confirming.', 'data' => $result + ['committed' => false]], 422);
            }
            $this->files->apply($this->accountId(), $result['changes'], getAccountUser()->id);
            $stats = $this->files->getLastApplyStats();
            $updatedProducts = $stats['updated_products'];
            $updatedVariations = $stats['updated_variations'];
            $committed = true;
        }

        return response()->json([
            'status' => 'success',
            'data' => $result + [
                'committed' => $committed,
                'updated_products' => $updatedProducts,
                'updated_variations' => $updatedVariations,
            ],
        ]);
    }

    // endregion
}

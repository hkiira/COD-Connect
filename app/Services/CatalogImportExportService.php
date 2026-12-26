<?php

namespace App\Services;

use App\Http\Controllers\DefaultCodeController;
use Illuminate\Support\Facades\DB;

/**
 * CSV export/import and bulk edit for the account's catalog.
 * Supports product-level fields (status, base price, compare_at_price, cost_price,
 * low_stock_threshold, brand, category) and variation-level fields (pva_code,
 * barcode, pva_low_stock_threshold, supplier_id, supplier_price).
 *
 * Strictly tenant-scoped; bulk/import price changes ONLY touch base offers
 * (offer_type_id = 1) and NEVER touch promotional offers (offer_type_id != 1).
 */
class CatalogImportExportService
{
    public const DELIMITER = ';';

    public const EXPORT_COLUMNS = [
        'product_id',
        'product_code',
        'product_reference',
        'product_title',
        'status',
        'brand',
        'categories',
        'price',
        'compare_at_price',
        'cost_price',
        'low_stock_threshold',
        'pva_id',
        'pva_code',
        'barcode',
        'variation',
        'pva_low_stock_threshold',
        'supplier_id',
        'supplier_name',
        'supplier_price',
        'stock',
        'wac_cost',
    ];

    /** CSV / bulk column => products column (direct scalar columns) */
    private const PRODUCT_SCALAR = [
        'status'              => 'statut',
        'compare_at_price'    => 'compare_at_price',
        'cost_price'          => 'cost_price',
        'low_stock_threshold' => 'low_stock_threshold',
    ];

    /** CSV / bulk column => product_variation_attribute column */
    private const VARIATION_SCALAR = [
        'pva_code'                => 'code',
        'barcode'                 => 'barcode',
        'pva_low_stock_threshold' => 'low_stock_threshold',
    ];

    /** All columns editable via CSV import */
    private const IMPORT_FIELDS = [
        'status',
        'price',
        'compare_at_price',
        'cost_price',
        'low_stock_threshold',
        'pva_code',
        'barcode',
        'pva_low_stock_threshold',
        'supplier_id',
        'supplier_price',
    ];

    /** All fields editable via bulk edit */
    private const BULK_FIELDS = [
        'status',
        'price',
        'compare_at_price',
        'cost_price',
        'low_stock_threshold',
        'category_id',
        'brand_id',
        'supplier_id',
        'supplier_price',
        'pva_code',
        'barcode',
        'pva_low_stock_threshold',
    ];

    /** @var array{updated_products: int, updated_variations: int} */
    private array $lastApplyStats = [
        'updated_products' => 0,
        'updated_variations' => 0,
    ];

    /** @return array{updated_products: int, updated_variations: int} */
    public function getLastApplyStats(): array
    {
        return $this->lastApplyStats;
    }

    // region export

    /**
     * @param array<string, mixed> $filters ids, status, search, brand_id, category_id, supplier_id
     * @return \Generator<int, array<int, string>> header first, then one row per variation.
     */
    public function export(int $accountId, array $filters = []): \Generator
    {
        yield self::EXPORT_COLUMNS;

        $label = "(SELECT GROUP_CONCAT(CONCAT(ta.title, ': ', a.title) ORDER BY ta.title SEPARATOR ' / ')
            FROM variation_attributes va JOIN attributes a ON a.id = va.attribute_id
            JOIN type_attributes ta ON ta.id = a.types_attribute_id
            WHERE va.variation_attribute_id = pva.variation_attribute_id)";

        $query = DB::table('products as p')
            ->leftJoin('product_variation_attribute as pva', function ($j) {
                $j->on('pva.product_id', '=', 'p.id')->whereNull('pva.deleted_at');
            })
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId));

        $this->applyFilters($query, $accountId, $filters);

        $query->orderBy('p.id', 'asc')
            ->orderBy('pva.id', 'asc')
            ->selectRaw(
                "p.id as product_id,
                p.code as product_code,
                p.reference as product_reference,
                p.title as product_title,
                p.statut,
                p.compare_at_price,
                p.cost_price,
                p.low_stock_threshold,
                pva.id as pva_id,
                pva.code as pva_code,
                pva.barcode as barcode,
                {$label} as variation,
                pva.low_stock_threshold as pva_low_stock_threshold,
                pva.wac_cost as wac_cost,
                (SELECT b.title FROM product_brand_source pbs
                    JOIN brand_source bs ON bs.id = pbs.brand_source_id
                    JOIN brands b ON b.id = bs.brand_id
                    WHERE pbs.product_id = p.id AND bs.account_id = ? AND pbs.deleted_at IS NULL AND b.deleted_at IS NULL
                    LIMIT 1) as brand,
                (SELECT GROUP_CONCAT(DISTINCT t.title SEPARATOR ' / ') FROM taxonomy_product tp
                    JOIN account_product ap ON ap.id = tp.account_product_id
                    JOIN taxonomies t ON t.id = tp.taxonomy_id
                    WHERE ap.product_id = p.id AND ap.account_id = ? AND tp.deleted_at IS NULL AND t.deleted_at IS NULL) as categories,
                (SELECT MAX(o.price) FROM offerables ofr
                    JOIN offers o ON o.id = ofr.offer_id
                    WHERE ofr.offerable_type = 'App\\\\Models\\\\Product' AND ofr.offerable_id = p.id
                    AND ofr.deleted_at IS NULL AND o.deleted_at IS NULL
                    AND o.account_id = ? AND o.offer_type_id = 1 AND o.statut = 1) as price,
                (SELECT sp.supplier_id FROM supplier_pva sp
                    JOIN suppliers s ON s.id = sp.supplier_id
                    WHERE sp.product_variation_attribute_id = pva.id AND s.account_id = ? AND s.deleted_at IS NULL AND sp.statut = 1
                    ORDER BY sp.id ASC LIMIT 1) as supplier_id,
                (SELECT s.title FROM supplier_pva sp
                    JOIN suppliers s ON s.id = sp.supplier_id
                    WHERE sp.product_variation_attribute_id = pva.id AND s.account_id = ? AND s.deleted_at IS NULL AND sp.statut = 1
                    ORDER BY sp.id ASC LIMIT 1) as supplier_name,
                (SELECT sp.price FROM supplier_pva sp
                    JOIN suppliers s ON s.id = sp.supplier_id
                    WHERE sp.product_variation_attribute_id = pva.id AND s.account_id = ? AND s.deleted_at IS NULL AND sp.statut = 1
                    ORDER BY sp.id ASC LIMIT 1) as supplier_price,
                (SELECT COALESCE(SUM(wp.quantity), 0) FROM warehouse_pva wp
                    JOIN warehouses w ON w.id = wp.warehouse_id
                    WHERE wp.product_variation_attribute_id = pva.id AND w.account_id = ?
                    AND w.deleted_at IS NULL AND COALESCE(w.warehouse_nature_id, 1) != 2) as stock",
                [$accountId, $accountId, $accountId, $accountId, $accountId, $accountId, $accountId]
            );

        // Chunked streaming (500 rows per query) without loading full catalog into memory
        $page = 1;
        $chunkSize = 500;
        do {
            $batch = (clone $query)->forPage($page, $chunkSize)->get();
            foreach ($batch as $r) {
                yield array_map([OperationsOverviewService::class, 'csvCell'], [
                    $r->product_id,
                    $r->product_code,
                    $r->product_reference,
                    $r->product_title,
                    $r->statut,
                    $r->brand,
                    $r->categories,
                    $r->price,
                    $r->compare_at_price,
                    $r->cost_price,
                    $r->low_stock_threshold,
                    $r->pva_id,
                    $r->pva_code,
                    $r->barcode,
                    $r->variation,
                    $r->pva_low_stock_threshold,
                    $r->supplier_id,
                    $r->supplier_name,
                    $r->supplier_price,
                    $r->stock,
                    $r->wac_cost,
                ]);
            }
            $page++;
        } while ($batch->count() === $chunkSize);
    }

    /** Shared filter logic for export and catalog picker */
    public function applyFilters($query, int $accountId, array $filters): void
    {
        if (!empty($filters['ids']) && is_array($filters['ids'])) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $filters['ids']), fn ($id) => $id > 0)));
            if ($ids !== []) {
                $query->whereIn('p.id', $ids);
            }
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('p.statut', (int) $filters['status']);
        }

        if (!empty($filters['search'])) {
            $like = '%' . trim((string) $filters['search']) . '%';
            $query->where(function ($q) use ($like) {
                $q->where('p.title', 'like', $like)
                    ->orWhere('p.reference', 'like', $like)
                    ->orWhere('p.code', 'like', $like)
                    ->orWhereExists(function ($sub) use ($like) {
                        $sub->select(DB::raw(1))
                            ->from('product_variation_attribute as spva')
                            ->whereColumn('spva.product_id', 'p.id')
                            ->whereNull('spva.deleted_at')
                            ->where(function ($v) use ($like) {
                                $v->where('spva.code', 'like', $like)
                                    ->orWhere('spva.barcode', 'like', $like);
                            });
                    });
            });
        }

        if (!empty($filters['brand_id'])) {
            $brandId = (int) $filters['brand_id'];
            $query->whereExists(function ($sub) use ($accountId, $brandId) {
                $sub->select(DB::raw(1))
                    ->from('product_brand_source as pbs')
                    ->join('brand_source as bs', 'bs.id', '=', 'pbs.brand_source_id')
                    ->whereColumn('pbs.product_id', 'p.id')
                    ->where('bs.account_id', $accountId)
                    ->where('bs.brand_id', $brandId)
                    ->whereNull('pbs.deleted_at');
            });
        }

        if (!empty($filters['category_id'])) {
            $categoryId = (int) $filters['category_id'];
            $query->whereExists(function ($sub) use ($accountId, $categoryId) {
                $sub->select(DB::raw(1))
                    ->from('taxonomy_product as tp')
                    ->join('account_product as ap', 'ap.id', '=', 'tp.account_product_id')
                    ->whereColumn('ap.product_id', 'p.id')
                    ->where('ap.account_id', $accountId)
                    ->where('tp.taxonomy_id', $categoryId)
                    ->whereNull('tp.deleted_at');
            });
        }

        if (!empty($filters['supplier_id'])) {
            $supplierId = (int) $filters['supplier_id'];
            $query->whereExists(function ($sub) use ($accountId, $supplierId) {
                $sub->select(DB::raw(1))
                    ->from('product_variation_attribute as spva')
                    ->join('supplier_pva as sp', 'sp.product_variation_attribute_id', '=', 'spva.id')
                    ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
                    ->whereColumn('spva.product_id', 'p.id')
                    ->where('s.account_id', $accountId)
                    ->where('sp.supplier_id', $supplierId)
                    ->where('sp.statut', 1)
                    ->whereNull('spva.deleted_at');
            });
        }
    }

    // endregion

    // region import

    /**
     * Reads a CSV and works out the changes. Nothing is written here.
     *
     * @return array{changes: array<int, array<string,mixed>>, errors: array<int, array<string,mixed>>, products: int, rows: int}
     */
    public function preview(int $accountId, string $path): array
    {
        $handle = fopen($path, 'r');
        if (! $handle) {
            return ['changes' => [], 'errors' => [['line' => 0, 'message' => 'Unreadable file.']], 'products' => 0, 'rows' => 0];
        }

        // SAFEGUARD 3: strip UTF-8 BOM from first line & auto-detect ',' vs ';' cleanly
        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);
            return ['changes' => [], 'errors' => [['line' => 1, 'message' => 'Empty file.']], 'products' => 0, 'rows' => 0];
        }
        $cleanFirstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine);
        $delimiter = substr_count((string) $cleanFirstLine, ';') >= substr_count((string) $cleanFirstLine, ',') ? ';' : ',';

        rewind($handle);
        $rawHeader = fgetcsv($handle, 0, $delimiter) ?: [];
        $header = $this->normalizeHeader($rawHeader);

        $errors = [];
        $perProduct = [];
        $perVariation = [];
        $rows = 0;

        if (! in_array('product_id', $header, true) && ! in_array('pva_id', $header, true)) {
            fclose($handle);
            return ['changes' => [], 'errors' => [['line' => 1, 'message' => 'Missing column "product_id" or "pva_id".']], 'products' => 0, 'rows' => 0];
        }

        $line = 1;
        while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn ($c) => $c !== null && $c !== '')) === 0) {
                continue;
            }
            $rows++;
            $row = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), null));
            $productId = isset($row['product_id']) && trim((string) $row['product_id']) !== '' ? (int) $row['product_id'] : 0;
            $pvaId = isset($row['pva_id']) && trim((string) $row['pva_id']) !== '' ? (int) $row['pva_id'] : 0;

            if ($productId <= 0 && $pvaId <= 0) {
                $errors[] = ['line' => $line, 'message' => 'Invalid product_id and pva_id.'];
                continue;
            }

            if ($productId > 0) {
                foreach (['status', 'price', 'compare_at_price', 'cost_price', 'low_stock_threshold'] as $column) {
                    if (! array_key_exists($column, $row) || $row[$column] === null || trim((string) $row[$column]) === '') {
                        continue;
                    }
                    [$ok, $value] = $this->parseValue($column, (string) $row[$column]);
                    if (! $ok) {
                        $errors[] = ['line' => $line, 'message' => "Invalid value for \"$column\": {$row[$column]}."];
                        continue;
                    }
                    if (isset($perProduct[$productId][$column]) && $perProduct[$productId][$column] !== $value) {
                        $errors[] = ['line' => $line, 'message' => "Conflicting values for \"$column\" on product $productId."];
                        continue;
                    }
                    $perProduct[$productId][$column] = $value;
                }
                $perProduct[$productId] ??= [];
            }

            if ($pvaId > 0) {
                $vFields = [];
                foreach (['pva_code', 'barcode', 'pva_low_stock_threshold', 'supplier_id', 'supplier_price'] as $column) {
                    if (! array_key_exists($column, $row) || $row[$column] === null || trim((string) $row[$column]) === '') {
                        continue;
                    }
                    [$ok, $value] = $this->parseValue($column, (string) $row[$column]);
                    if (! $ok) {
                        $errors[] = ['line' => $line, 'message' => "Invalid value for \"$column\": {$row[$column]}."];
                        continue;
                    }
                    $vFields[$column] = $value;
                }

                if ($vFields !== [] || $productId > 0) {
                    $perVariation[$pvaId] = [
                        'line' => $line,
                        'expected_product_id' => $productId > 0 ? $productId : null,
                        'fields' => array_merge($perVariation[$pvaId]['fields'] ?? [], $vFields),
                    ];
                }
            }
        }
        fclose($handle);

        return $this->diff($accountId, $perProduct, $perVariation, $errors, $rows);
    }

    /**
     * Same diff for a bulk edit of explicit product ids and/or variation ids.
     *
     * @param int[] $ids
     * @param array<string, mixed> $fields
     * @param int[] $pvaIds
     */
    public function previewBulk(int $accountId, array $ids, array $fields, array $pvaIds = []): array
    {
        $errors = [];
        $productValues = [];
        $variationValues = [];

        foreach ($fields as $column => $raw) {
            if (! in_array($column, self::BULK_FIELDS, true)) {
                $errors[] = ['line' => 0, 'message' => "Field cannot be edited: $column."];
                continue;
            }
            if ($raw === null || $raw === '') {
                continue;
            }
            [$ok, $value] = $this->parseValue($column, (string) $raw);
            if (! $ok) {
                $errors[] = ['line' => 0, 'message' => "Invalid value for \"$column\"."];
                continue;
            }
            if (in_array($column, ['pva_code', 'barcode', 'pva_low_stock_threshold'], true)) {
                $variationValues[$column] = $value;
            } elseif ($column === 'supplier_id' || $column === 'supplier_price') {
                $variationValues[$column] = $value;
                $productValues[$column] = $value;
            } else {
                $productValues[$column] = $value;
            }
        }

        // Verify ownership on referenced relational entities upfront
        if (isset($productValues['brand_id'])) {
            $brandOk = DB::table('brands')
                ->where('id', (int) $productValues['brand_id'])
                ->where('account_id', $accountId)
                ->whereNull('deleted_at')
                ->exists();
            if (! $brandOk) {
                $errors[] = ['line' => 0, 'message' => "Brand {$productValues['brand_id']} not found for this account."];
                unset($productValues['brand_id']);
            }
        }

        if (isset($productValues['category_id'])) {
            $accountUserIds = DB::table('account_user')->where('account_id', $accountId)->pluck('id')->all();
            $catOk = DB::table('taxonomies')
                ->where('id', (int) $productValues['category_id'])
                ->whereIn('account_user_id', $accountUserIds)
                ->whereNull('deleted_at')
                ->exists();
            if (! $catOk) {
                $errors[] = ['line' => 0, 'message' => "Category {$productValues['category_id']} not found for this account."];
                unset($productValues['category_id']);
            }
        }

        if (isset($productValues['supplier_id']) || isset($variationValues['supplier_id'])) {
            $sid = (int) ($productValues['supplier_id'] ?? $variationValues['supplier_id']);
            $supOk = DB::table('suppliers')
                ->where('id', $sid)
                ->where('account_id', $accountId)
                ->whereNull('deleted_at')
                ->exists();
            if (! $supOk) {
                $errors[] = ['line' => 0, 'message' => "Supplier {$sid} not found for this account."];
                unset($productValues['supplier_id'], $variationValues['supplier_id'], $productValues['supplier_price'], $variationValues['supplier_price']);
            }
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($i) => $i > 0)));
        $cleanPvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds), fn ($i) => $i > 0)));

        $perProduct = [];
        foreach ($cleanIds as $id) {
            // Avoid duplicating supplier fields on both product and variation when explicit pvaIds are supplied
            $pVals = $productValues;
            if ($cleanPvaIds !== []) {
                unset($pVals['supplier_id'], $pVals['supplier_price']);
            }
            $perProduct[$id] = $pVals;
        }

        $perVariation = [];
        if ($cleanPvaIds !== []) {
            foreach ($cleanPvaIds as $pid) {
                $perVariation[$pid] = [
                    'line' => 0,
                    'expected_product_id' => null,
                    'fields' => $variationValues,
                ];
            }
        } elseif ($cleanIds !== [] && (isset($productValues['supplier_id']) || isset($productValues['supplier_price']))) {
            // Expand product-level supplier edit to owned variations of those products
            $ownedPids = $this->ownedProductIds($accountId, $cleanIds);
            if ($ownedPids !== []) {
                $pvas = DB::table('product_variation_attribute')
                    ->whereIn('product_id', $ownedPids)
                    ->whereNull('deleted_at')
                    ->get(['id', 'product_id']);
                foreach ($pvas as $pva) {
                    $vFields = [];
                    if (isset($productValues['supplier_id'])) {
                        $vFields['supplier_id'] = $productValues['supplier_id'];
                    }
                    if (isset($productValues['supplier_price'])) {
                        $vFields['supplier_price'] = $productValues['supplier_price'];
                    }
                    $perVariation[(int) $pva->id] = [
                        'line' => 0,
                        'expected_product_id' => (int) $pva->product_id,
                        'fields' => $vFields,
                    ];
                }
            }
            foreach ($cleanIds as $id) {
                unset($perProduct[$id]['supplier_id'], $perProduct[$id]['supplier_price']);
            }
        }

        return $this->diff($accountId, $perProduct, $perVariation, $errors, max(count($perProduct), count($perVariation)));
    }

    /** Writes the changes of a preview; only changed, owned products & variations. */
    public function apply(int $accountId, array $changes, ?int $accountUserId = null): int
    {
        $accountUserId ??= (int) (DB::table('account_user')
            ->where('account_id', $accountId)
            ->where('statut', 1)
            ->value('id') ?? 0);

        $stats = DB::transaction(function () use ($accountId, $changes, $accountUserId) {
            $productIds = collect($changes)->pluck('product_id')->filter()->unique()->map(fn ($i) => (int) $i)->values()->all();
            $ownedProducts = $this->ownedProductIds($accountId, $productIds);

            $pvaIds = collect($changes)->pluck('pva_id')->filter()->unique()->map(fn ($i) => (int) $i)->values()->all();
            $ownedPvas = $this->ownedPvaMap($accountId, $pvaIds);

            $updatedProducts = [];
            $updatedVariations = [];

            // Group product-level changes
            $productChanges = collect($changes)->filter(fn ($c) => ($c['scope'] ?? 'product') === 'product');
            foreach ($productChanges->groupBy('product_id') as $productId => $items) {
                $pid = (int) $productId;
                if (! in_array($pid, $ownedProducts, true)) {
                    continue;
                }

                $scalarUpdate = [];
                foreach ($items as $change) {
                    $field = (string) ($change['field'] ?? '');
                    $new = $change['new'] ?? null;

                    if (array_key_exists($field, self::PRODUCT_SCALAR)) {
                        $scalarUpdate[self::PRODUCT_SCALAR[$field]] = $new;
                    } elseif ($field === 'price') {
                        $this->upsertBaseOfferPrice($accountId, $pid, (float) $new, $accountUserId);
                        $updatedProducts[$pid] = true;
                    } elseif ($field === 'category_id') {
                        $this->attachCategory($accountId, $pid, (int) $new);
                        $updatedProducts[$pid] = true;
                    } elseif ($field === 'brand_id') {
                        $this->attachBrand($accountId, $pid, (int) $new, $accountUserId);
                        $updatedProducts[$pid] = true;
                    }
                }

                if ($scalarUpdate !== []) {
                    $scalarUpdate['updated_at'] = now();
                    if (DB::table('products')->where('id', $pid)->update($scalarUpdate)) {
                        $updatedProducts[$pid] = true;
                    }
                }
            }

            // Group variation-level changes
            $variationChanges = collect($changes)->filter(fn ($c) => ($c['scope'] ?? 'product') === 'variation');
            foreach ($variationChanges->groupBy('pva_id') as $pvaId => $items) {
                $vid = (int) $pvaId;
                if (! isset($ownedPvas[$vid])) {
                    continue;
                }

                $scalarUpdate = [];
                $supplierId = null;
                $supplierPrice = null;
                $hasSupplierChange = false;

                foreach ($items as $change) {
                    $field = (string) ($change['field'] ?? '');
                    $new = $change['new'] ?? null;

                    if (array_key_exists($field, self::VARIATION_SCALAR)) {
                        $scalarUpdate[self::VARIATION_SCALAR[$field]] = $new;
                    } elseif ($field === 'supplier_id') {
                        $supplierId = (int) $new;
                        $hasSupplierChange = true;
                    } elseif ($field === 'supplier_price') {
                        $supplierPrice = (float) $new;
                        $supplierId ??= isset($change['meta']['supplier_id']) ? (int) $change['meta']['supplier_id'] : null;
                        $hasSupplierChange = true;
                    }
                }

                if ($scalarUpdate !== []) {
                    $scalarUpdate['updated_at'] = now();
                    if (DB::table('product_variation_attribute')->where('id', $vid)->update($scalarUpdate)) {
                        $updatedVariations[$vid] = true;
                    }
                }

                if ($hasSupplierChange) {
                    if ($supplierId === null || $supplierId <= 0) {
                        $supplierId = (int) (DB::table('supplier_pva as sp')
                            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
                            ->where('sp.product_variation_attribute_id', $vid)
                            ->where('s.account_id', $accountId)
                            ->where('sp.statut', 1)
                            ->orderBy('sp.id', 'asc')
                            ->value('sp.supplier_id') ?? 0);
                    }
                    if ($supplierId > 0) {
                        $supOwned = DB::table('suppliers')
                            ->where('id', $supplierId)
                            ->where('account_id', $accountId)
                            ->whereNull('deleted_at')
                            ->exists();
                        if ($supOwned) {
                            $existing = DB::table('supplier_pva')
                                ->where('supplier_id', $supplierId)
                                ->where('product_variation_attribute_id', $vid)
                                ->first();
                            if ($existing) {
                                $upd = ['statut' => 1, 'account_id' => $accountId, 'updated_at' => now()];
                                if ($supplierPrice !== null) {
                                    $upd['price'] = $supplierPrice;
                                }
                                DB::table('supplier_pva')->where('id', $existing->id)->update($upd);
                            } else {
                                DB::table('supplier_pva')->insert([
                                    'supplier_id' => $supplierId,
                                    'product_variation_attribute_id' => $vid,
                                    'price' => $supplierPrice ?? 0,
                                    'statut' => 1,
                                    'account_id' => $accountId,
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ]);
                            }
                            $updatedVariations[$vid] = true;
                        }
                    }
                }
            }

            return [
                'updated_products' => count($updatedProducts),
                'updated_variations' => count($updatedVariations),
            ];
        });

        $this->lastApplyStats = $stats;

        return $stats['updated_products'] + $stats['updated_variations'];
    }

    /**
     * Update ONLY the account-scoped base retail Offer (offer_type_id = 1) for a product.
     * NEVER modifies promotional offers (offer_type_id != 1).
     */
    public function upsertBaseOfferPrice(int $accountId, int $productId, float $newPrice, int $accountUserId = 0): void
    {
        $activeBaseOffers = DB::table('offers as o')
            ->join('offerables as ofr', 'ofr.offer_id', '=', 'o.id')
            ->where('ofr.offerable_type', 'App\\Models\\Product')
            ->where('ofr.offerable_id', $productId)
            ->whereNull('ofr.deleted_at')
            ->whereNull('o.deleted_at')
            ->where('o.account_id', $accountId)
            ->where('o.offer_type_id', 1)
            ->where('o.statut', 1)
            ->select('o.id', 'o.price')
            ->get();

        if ($activeBaseOffers->count() === 1 && (float) $activeBaseOffers->first()->price === $newPrice) {
            return;
        }

        if ($activeBaseOffers->isNotEmpty()) {
            DB::table('offers')
                ->whereIn('id', $activeBaseOffers->pluck('id')->all())
                ->where('account_id', $accountId)
                ->where('offer_type_id', 1)
                ->update(['statut' => 0, 'updated_at' => now()]);
        }

        $productTitle = (string) (DB::table('products')->where('id', $productId)->value('title') ?? ('Product #' . $productId));
        $offerId = DB::table('offers')->insertGetId([
            'code' => DefaultCodeController::getAccountCode('Offer', $accountId),
            'title' => $productTitle,
            'price' => round($newPrice, 2),
            'account_id' => $accountId,
            'offer_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('offerables')->insert([
            'offer_id' => $offerId,
            'offerable_type' => 'App\\Models\\Product',
            'offerable_id' => $productId,
            'account_user_id' => $accountUserId > 0 ? $accountUserId : null,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function attachCategory(int $accountId, int $productId, int $taxonomyId): void
    {
        $apId = DB::table('account_product')
            ->where('account_id', $accountId)
            ->where('product_id', $productId)
            ->value('id');
        if (! $apId) {
            $apId = DB::table('account_product')->insertGetId([
                'account_id' => $accountId,
                'product_id' => $productId,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $existing = DB::table('taxonomy_product')
            ->where('account_product_id', $apId)
            ->where('taxonomy_id', $taxonomyId)
            ->first();

        if ($existing) {
            DB::table('taxonomy_product')->where('id', $existing->id)->update([
                'statut' => 1,
                'deleted_at' => null,
                'updated_at' => now(),
            ]);
        } else {
            DB::table('taxonomy_product')->insert([
                'account_product_id' => $apId,
                'taxonomy_id' => $taxonomyId,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function attachBrand(int $accountId, int $productId, int $brandId, int $accountUserId = 0): void
    {
        $brandSourceIds = DB::table('brand_source')
            ->where('account_id', $accountId)
            ->where('brand_id', $brandId)
            ->pluck('id')
            ->all();

        if ($brandSourceIds === []) {
            $sourceId = DB::table('sources')->whereNull('deleted_at')->orderBy('id', 'asc')->value('id');
            if ($sourceId) {
                $brandSourceIds[] = DB::table('brand_source')->insertGetId([
                    'account_id' => $accountId,
                    'brand_id' => $brandId,
                    'source_id' => $sourceId,
                    'statut' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        foreach ($brandSourceIds as $bsId) {
            $existing = DB::table('product_brand_source')
                ->where('product_id', $productId)
                ->where('brand_source_id', $bsId)
                ->first();
            if ($existing) {
                DB::table('product_brand_source')->where('id', $existing->id)->update([
                    'statut' => 1,
                    'deleted_at' => null,
                    'account_user_id' => $accountUserId > 0 ? $accountUserId : $existing->account_user_id,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('product_brand_source')->insert([
                    'product_id' => $productId,
                    'brand_source_id' => $bsId,
                    'account_user_id' => $accountUserId > 0 ? $accountUserId : null,
                    'statut' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    // endregion

    // region helpers

    /**
     * @param array<int, array<string, mixed>> $perProduct
     * @param array<int, array{line: int, expected_product_id: int|null, fields: array<string, mixed>}> $perVariation
     */
    private function diff(int $accountId, array $perProduct, array $perVariation, array $errors, int $rows): array
    {
        $ownedProducts = $this->ownedProductIds($accountId, array_keys($perProduct));
        $currentProducts = $ownedProducts !== []
            ? DB::table('products')
                ->whereIn('id', $ownedProducts)
                ->get(['id', 'title', 'statut', 'compare_at_price', 'cost_price', 'low_stock_threshold'])
                ->keyBy('id')
            : collect();

        $basePrices = $ownedProducts !== []
            ? DB::table('offerables as ofr')
                ->join('offers as o', 'o.id', '=', 'ofr.offer_id')
                ->where('ofr.offerable_type', 'App\\Models\\Product')
                ->whereIn('ofr.offerable_id', $ownedProducts)
                ->whereNull('ofr.deleted_at')
                ->whereNull('o.deleted_at')
                ->where('o.account_id', $accountId)
                ->where('o.offer_type_id', 1)
                ->where('o.statut', 1)
                ->groupBy('ofr.offerable_id')
                ->selectRaw('ofr.offerable_id as product_id, MAX(o.price) as price')
                ->pluck('price', 'product_id')
            : collect();

        $changes = [];

        foreach ($perProduct as $productId => $columns) {
            if (! in_array((int) $productId, $ownedProducts, true)) {
                $errors[] = ['line' => 0, 'message' => "Product $productId not found for this account."];
                continue;
            }
            $product = $currentProducts[$productId];

            foreach ($columns as $column => $value) {
                if (array_key_exists($column, self::PRODUCT_SCALAR)) {
                    $old = $product->{self::PRODUCT_SCALAR[$column]};
                } elseif ($column === 'price') {
                    $old = isset($basePrices[$productId]) ? (float) $basePrices[$productId] : null;
                } elseif ($column === 'brand_id') {
                    $old = DB::table('product_brand_source as pbs')
                        ->join('brand_source as bs', 'bs.id', '=', 'pbs.brand_source_id')
                        ->where('pbs.product_id', $productId)
                        ->where('bs.account_id', $accountId)
                        ->whereNull('pbs.deleted_at')
                        ->value('bs.brand_id');
                } elseif ($column === 'category_id') {
                    $old = DB::table('taxonomy_product as tp')
                        ->join('account_product as ap', 'ap.id', '=', 'tp.account_product_id')
                        ->where('ap.product_id', $productId)
                        ->where('ap.account_id', $accountId)
                        ->whereNull('tp.deleted_at')
                        ->where('tp.taxonomy_id', (int) $value)
                        ->value('tp.taxonomy_id');
                } else {
                    continue;
                }

                if ((string) $old === (string) $value || (is_numeric($old) && is_numeric($value) && (float) $old === (float) $value)) {
                    continue;
                }

                $changes[] = [
                    'product_id' => (int) $productId,
                    'title'      => $product->title,
                    'scope'      => 'product',
                    'pva_id'     => null,
                    'variation'  => null,
                    'field'      => $column,
                    'old'        => $old,
                    'new'        => $value,
                ];
            }
        }

        // Variation-level diff
        if ($perVariation !== []) {
            $ownedPvas = $this->ownedPvaMap($accountId, array_keys($perVariation));
            $variationLabels = $this->variationLabels(array_keys($ownedPvas));

            foreach ($perVariation as $pvaId => $entry) {
                $lineNo = (int) $entry['line'];
                $expectedPid = $entry['expected_product_id'];
                $vFields = $entry['fields'];

                if (! isset($ownedPvas[$pvaId])) {
                    $errors[] = ['line' => $lineNo, 'message' => "Variation $pvaId not found for this account."];
                    continue;
                }

                $pvaRow = $ownedPvas[$pvaId];
                if ($expectedPid !== null && (int) $pvaRow->product_id !== $expectedPid) {
                    $errors[] = ['line' => $lineNo, 'message' => "Variation $pvaId does not belong to product $expectedPid."];
                    continue;
                }

                // Verify supplier ownership if supplier_id is present
                $rowSupplierId = isset($vFields['supplier_id']) ? (int) $vFields['supplier_id'] : null;
                if ($rowSupplierId !== null && $rowSupplierId > 0) {
                    $supOk = DB::table('suppliers')
                        ->where('id', $rowSupplierId)
                        ->where('account_id', $accountId)
                        ->whereNull('deleted_at')
                        ->exists();
                    if (! $supOk) {
                        $errors[] = ['line' => $lineNo, 'message' => "Supplier $rowSupplierId not found for this account."];
                        unset($vFields['supplier_id'], $vFields['supplier_price']);
                    }
                }

                $currentSupplierRow = DB::table('supplier_pva as sp')
                    ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
                    ->where('sp.product_variation_attribute_id', $pvaId)
                    ->where('s.account_id', $accountId)
                    ->where('sp.statut', 1)
                    ->when($rowSupplierId, fn ($q) => $q->where('sp.supplier_id', $rowSupplierId))
                    ->orderBy('sp.id', 'asc')
                    ->first(['sp.supplier_id', 'sp.price']);

                foreach ($vFields as $column => $value) {
                    if (array_key_exists($column, self::VARIATION_SCALAR)) {
                        $old = $pvaRow->{self::VARIATION_SCALAR[$column]};
                        if ((string) $old === (string) $value || (is_numeric($old) && is_numeric($value) && (float) $old === (float) $value)) {
                            continue;
                        }
                        $changes[] = [
                            'product_id' => (int) $pvaRow->product_id,
                            'title'      => $pvaRow->product_title,
                            'scope'      => 'variation',
                            'pva_id'     => (int) $pvaId,
                            'variation'  => $variationLabels[$pvaId] ?? null,
                            'field'      => $column,
                            'old'        => $old,
                            'new'        => $value,
                        ];
                    } elseif ($column === 'supplier_id') {
                        $old = $currentSupplierRow ? (int) $currentSupplierRow->supplier_id : null;
                        if ($old === (int) $value) {
                            continue;
                        }
                        $changes[] = [
                            'product_id' => (int) $pvaRow->product_id,
                            'title'      => $pvaRow->product_title,
                            'scope'      => 'variation',
                            'pva_id'     => (int) $pvaId,
                            'variation'  => $variationLabels[$pvaId] ?? null,
                            'field'      => 'supplier_id',
                            'old'        => $old,
                            'new'        => (int) $value,
                        ];
                    } elseif ($column === 'supplier_price') {
                        $old = $currentSupplierRow ? (float) $currentSupplierRow->price : null;
                        if ($old !== null && $old === (float) $value) {
                            continue;
                        }
                        $changes[] = [
                            'product_id' => (int) $pvaRow->product_id,
                            'title'      => $pvaRow->product_title,
                            'scope'      => 'variation',
                            'pva_id'     => (int) $pvaId,
                            'variation'  => $variationLabels[$pvaId] ?? null,
                            'field'      => 'supplier_price',
                            'old'        => $old,
                            'new'        => (float) $value,
                            'meta'       => ['supplier_id' => $rowSupplierId ?? ($currentSupplierRow?->supplier_id ?? null)],
                        ];
                    }
                }
            }
        }

        $productCount = count(array_unique(array_merge(
            array_keys($perProduct),
            array_map(fn ($r) => (int) $r->product_id, $this->ownedPvaMap($accountId, array_keys($perVariation)))
        )));

        return [
            'changes'  => $changes,
            'errors'   => $errors,
            'products' => $productCount,
            'rows'     => $rows,
        ];
    }

    /** @param int[] $ids @return int[] */
    private function ownedProductIds(int $accountId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('account_product')->where('account_id', $accountId)
            ->whereIn('product_id', $ids)->pluck('product_id')->map(fn ($i) => (int) $i)->all();
    }

    /** @param int[] $pvaIds @return array<int, object> */
    private function ownedPvaMap(int $accountId, array $pvaIds): array
    {
        if ($pvaIds === []) {
            return [];
        }

        return DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereIn('pva.id', $pvaIds)
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->where(function ($q) use ($accountId) {
                $q->where('pva.account_id', $accountId)
                    ->orWhereIn('pva.product_id', fn ($sub) => $sub->select('product_id')->from('account_product')->where('account_id', $accountId));
            })
            ->get(['pva.id', 'pva.product_id', 'pva.code', 'pva.barcode', 'pva.low_stock_threshold', 'p.title as product_title'])
            ->keyBy('id')
            ->all();
    }

    /** @param int[] $pvaIds @return array<int, string> */
    private function variationLabels(array $pvaIds): array
    {
        if ($pvaIds === []) {
            return [];
        }

        return DB::table('product_variation_attribute as pva')
            ->join('variation_attributes as va', 'va.variation_attribute_id', '=', 'pva.variation_attribute_id')
            ->join('attributes as a', 'a.id', '=', 'va.attribute_id')
            ->join('type_attributes as ta', 'ta.id', '=', 'a.types_attribute_id')
            ->whereIn('pva.id', $pvaIds)
            ->orderBy('ta.title')
            ->orderBy('a.title')
            ->get(['pva.id as pva_id', 'ta.title as type', 'a.title as value'])
            ->groupBy('pva_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => $r->type . ': ' . $r->value)->implode(' / '))
            ->all();
    }

    /** @return array{0: bool, 1: mixed} */
    private function parseValue(string $column, string $raw): array
    {
        $raw = trim($raw);

        return match ($column) {
            'status' => match (mb_strtolower($raw)) {
                '2', 'draft', 'brouillon' => [true, 2],
                '1', 'actif', 'active', 'oui', 'yes' => [true, 1],
                '0', 'inactif', 'inactive', 'non', 'no' => [true, 0],
                default => [false, null],
            },
            'price', 'compare_at_price', 'cost_price', 'supplier_price' => is_numeric($n = str_replace(',', '.', $raw)) && (float) $n >= 0
                ? [true, round((float) $n, 2)]
                : [false, null],
            'low_stock_threshold', 'pva_low_stock_threshold' => ctype_digit($raw)
                ? [true, (int) $raw]
                : [false, null],
            'category_id', 'brand_id', 'supplier_id' => ctype_digit($raw) && (int) $raw > 0
                ? [true, (int) $raw]
                : [false, null],
            'pva_code', 'barcode' => strlen($raw) <= 128
                ? [true, $raw]
                : [false, null],
            default => [false, null],
        };
    }

    /** @param array<int, string|null> $header @return string[] */
    private function normalizeHeader(array $header): array
    {
        return array_map(
            fn ($h) => trim(mb_strtolower(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))),
            $header
        );
    }

    // endregion
}

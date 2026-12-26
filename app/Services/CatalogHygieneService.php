<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tenant-scoped transactional 1-click catalog hygiene fixes.
 */
class CatalogHygieneService
{
    public function __construct(
        private readonly CatalogImportExportService $importExport,
        private readonly InventorySettingsService $inventorySettings,
    ) {
    }

    /**
     * Dispatch a hygiene fix action inside a database transaction.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function fix(int $accountId, string $action, array $payload, ?int $accountUserId = null): array
    {
        $accountUserId ??= (int) (DB::table('account_user')
            ->where('account_id', $accountId)
            ->where('statut', 1)
            ->value('id') ?? 0);

        return DB::transaction(function () use ($accountId, $action, $payload, $accountUserId) {
            return match ($action) {
                'generate_missing_skus'       => $this->generateMissingSkus($accountId, $payload),
                'fill_missing_cost'           => $this->fillMissingCost($accountId, $payload),
                'apply_low_stock_threshold'   => $this->applyLowStockThreshold($accountId, $payload),
                'fix_price_margin_anomaly'    => $this->fixPriceMarginAnomaly($accountId, $payload, $accountUserId),
                'assign_brand'                => $this->assignBrand($accountId, $payload, $accountUserId),
                'assign_category'             => $this->assignCategory($accountId, $payload),
                'merge_duplicate_categories'  => $this->mergeDuplicateCategories($accountId, $payload),
                default => throw ValidationException::withMessages(['action' => ["Unknown hygiene action: {$action}."]]),
            };
        });
    }

    /**
     * Generate unique SKUs for products missing `reference` and variations missing `code`.
     * Enforces uniqueness per account across all existing `products.reference` and
     * `product_variation_attribute.code` values, appending incremental suffixes (-1, -2, ...) on collision.
     */
    private function generateMissingSkus(int $accountId, array $payload): array
    {
        $productFilterIds = !empty($payload['product_ids']) && is_array($payload['product_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $payload['product_ids']), fn ($id) => $id > 0)))
            : null;
        $pvaFilterIds = !empty($payload['pva_ids']) && is_array($payload['pva_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $payload['pva_ids']), fn ($id) => $id > 0)))
            : null;

        // Collect all existing non-empty SKUs in this account (case-insensitive)
        $usedSkus = [];
        $existingProductRefs = DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
            ->whereNotNull('p.reference')
            ->whereRaw("TRIM(p.reference) != ''")
            ->pluck('p.reference');
        foreach ($existingProductRefs as $ref) {
            $usedSkus[mb_strtolower(trim((string) $ref))] = true;
        }

        $existingPvaCodes = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
            ->whereNotNull('pva.code')
            ->whereRaw("TRIM(pva.code) != ''")
            ->pluck('pva.code');
        foreach ($existingPvaCodes as $code) {
            $usedSkus[mb_strtolower(trim((string) $code))] = true;
        }

        $allocateUnique = function (string $base) use (&$usedSkus): string {
            $candidate = Str::upper(trim($base));
            if ($candidate === '') {
                $candidate = 'SKU';
            }
            $key = mb_strtolower($candidate);
            if (!isset($usedSkus[$key])) {
                $usedSkus[$key] = true;
                return $candidate;
            }
            $suffix = 1;
            while (isset($usedSkus[mb_strtolower("{$candidate}-{$suffix}")])) {
                $suffix++;
            }
            $unique = "{$candidate}-{$suffix}";
            $usedSkus[mb_strtolower($unique)] = true;
            return $unique;
        };

        $updatedProducts = 0;
        $updatedVariations = 0;
        $productRefMap = [];

        // Load owned products to keep reference map ready for variation codes
        $products = DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
            ->orderBy('p.id', 'asc')
            ->get(['p.id', 'p.title', 'p.reference']);

        foreach ($products as $p) {
            $pid = (int) $p->id;
            $ref = trim((string) ($p->reference ?? ''));
            if ($ref !== '') {
                $productRefMap[$pid] = $ref;
                continue;
            }
            if ($productFilterIds !== null && !in_array($pid, $productFilterIds, true)) {
                $productRefMap[$pid] = "PRD-{$pid}";
                continue;
            }
            if ($pvaFilterIds !== null && $productFilterIds === null) {
                $productRefMap[$pid] = "PRD-{$pid}";
                continue;
            }

            $prefix = Str::upper(Str::slug(Str::limit((string) $p->title, 8, ''), ''));
            $base = ($prefix !== '' ? "{$prefix}-" : 'PRD-') . $pid;
            $sku = $allocateUnique($base);

            DB::table('products')->where('id', $pid)->update([
                'reference' => $sku,
                'updated_at' => now(),
            ]);
            $productRefMap[$pid] = $sku;
            $updatedProducts++;
        }

        // Fill missing variation codes
        $pvasQuery = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
            ->where(fn ($q) => $q->whereNull('pva.code')->orWhereRaw("TRIM(pva.code) = ''"))
            ->orderBy('pva.product_id', 'asc')
            ->orderBy('pva.id', 'asc');

        if ($productFilterIds !== null) {
            $pvasQuery->whereIn('pva.product_id', $productFilterIds);
        }
        if ($pvaFilterIds !== null) {
            $pvasQuery->whereIn('pva.id', $pvaFilterIds);
        }

        $missingPvas = $pvasQuery->get(['pva.id', 'pva.product_id']);
        foreach ($missingPvas as $pva) {
            $vid = (int) $pva->id;
            $pid = (int) $pva->product_id;
            $parentSku = $productRefMap[$pid] ?? "PRD-{$pid}";
            $sku = $allocateUnique("{$parentSku}-V{$vid}");

            DB::table('product_variation_attribute')->where('id', $vid)->update([
                'code' => $sku,
                'updated_at' => now(),
            ]);
            $updatedVariations++;
        }

        return [
            'action' => 'generate_missing_skus',
            'affected_count' => $updatedProducts + $updatedVariations,
            'updated_products' => $updatedProducts,
            'updated_variations' => $updatedVariations,
        ];
    }

    private function fillMissingCost(int $accountId, array $payload): array
    {
        $costMode = (string) ($payload['cost_mode'] ?? 'from_supplier');
        $explicitCost = isset($payload['cost_price']) && $payload['cost_price'] !== ''
            ? round((float) $payload['cost_price'], 2)
            : null;
        $productIds = !empty($payload['product_ids']) && is_array($payload['product_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $payload['product_ids']), fn ($id) => $id > 0)))
            : null;

        if ($costMode === 'explicit' && ($explicitCost === null || $explicitCost < 0)) {
            throw ValidationException::withMessages(['cost_price' => ['A valid cost_price >= 0 is required for explicit mode.']]);
        }

        $query = DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
            ->where(fn ($q) => $q->whereNull('p.cost_price')->orWhere('p.cost_price', '<=', 0));

        if ($productIds !== null) {
            $query->whereIn('p.id', $productIds);
        }

        $targets = $query->pluck('p.id')->map(fn ($id) => (int) $id)->all();
        if ($targets === []) {
            return ['action' => 'fill_missing_cost', 'affected_count' => 0, 'updated_products' => 0];
        }

        $updated = 0;
        if ($costMode === 'explicit') {
            $updated = DB::table('products')
                ->whereIn('id', $targets)
                ->update(['cost_price' => $explicitCost, 'updated_at' => now()]);
        } else {
            $supplierAvgByProduct = DB::table('product_variation_attribute as pva')
                ->leftJoin('supplier_pva as sp', function ($j) use ($accountId) {
                    $j->on('sp.product_variation_attribute_id', '=', 'pva.id')
                        ->where('sp.statut', 1)
                        ->where('sp.price', '>', 0)
                        ->whereIn('sp.supplier_id', fn ($sub) => $sub->select('id')->from('suppliers')->where('account_id', $accountId)->whereNull('deleted_at'));
                })
                ->whereIn('pva.product_id', $targets)
                ->whereNull('pva.deleted_at')
                ->groupBy('pva.product_id')
                ->selectRaw('pva.product_id, AVG(NULLIF(COALESCE(NULLIF(pva.wac_cost, 0), sp.price), 0)) as suggested_cost')
                ->pluck('suggested_cost', 'product_id')
                ->all();

            foreach ($targets as $pid) {
                $avg = isset($supplierAvgByProduct[$pid]) ? (float) $supplierAvgByProduct[$pid] : 0.0;
                if ($avg > 0) {
                    $updated += DB::table('products')
                        ->where('id', $pid)
                        ->update(['cost_price' => round($avg, 2), 'updated_at' => now()]);
                }
            }
        }

        return [
            'action' => 'fill_missing_cost',
            'cost_mode' => $costMode,
            'affected_count' => $updated,
            'updated_products' => $updated,
        ];
    }

    private function applyLowStockThreshold(int $accountId, array $payload): array
    {
        $settings = $this->inventorySettings->forAccount($accountId);
        $threshold = isset($payload['low_stock_threshold']) && $payload['low_stock_threshold'] !== ''
            ? (int) $payload['low_stock_threshold']
            : (int) $settings['default_low_stock_threshold'];

        if ($threshold <= 0) {
            throw ValidationException::withMessages(['low_stock_threshold' => ['Threshold must be greater than 0.']]);
        }

        $productIds = !empty($payload['product_ids']) && is_array($payload['product_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $payload['product_ids']), fn ($id) => $id > 0)))
            : null;

        $query = DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId));

        if ($productIds !== null) {
            $query->whereIn('p.id', $productIds);
        } else {
            $query->where(fn ($q) => $q->whereNull('p.low_stock_threshold')->orWhere('p.low_stock_threshold', '<=', 0));
        }

        $updated = $query->update([
            'p.low_stock_threshold' => $threshold,
            'p.updated_at' => now(),
        ]);

        return [
            'action' => 'apply_low_stock_threshold',
            'low_stock_threshold' => $threshold,
            'affected_count' => $updated,
            'updated_products' => $updated,
        ];
    }

    private function fixPriceMarginAnomaly(int $accountId, array $payload, int $accountUserId): array
    {
        if (!empty($payload['clear_invalid_compare_at'])) {
            $rows = DB::table('products as p')
                ->whereNull('p.deleted_at')
                ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
                ->where('p.compare_at_price', '>', 0)
                ->selectRaw(
                    "p.id, p.compare_at_price,
                    (SELECT MAX(o.price) FROM offerables ofr
                        JOIN offers o ON o.id = ofr.offer_id
                        WHERE ofr.offerable_type = 'App\\\\Models\\\\Product' AND ofr.offerable_id = p.id
                        AND ofr.deleted_at IS NULL AND o.deleted_at IS NULL
                        AND o.account_id = ? AND o.offer_type_id = 1 AND o.statut = 1) as price",
                    [$accountId]
                )
                ->get();

            $toClear = [];
            foreach ($rows as $r) {
                $price = $r->price !== null ? (float) $r->price : 0.0;
                if ($price > 0 && (float) $r->compare_at_price < $price) {
                    $toClear[] = (int) $r->id;
                }
            }

            $updated = $toClear !== []
                ? DB::table('products')->whereIn('id', $toClear)->update(['compare_at_price' => null, 'updated_at' => now()])
                : 0;

            return [
                'action' => 'fix_price_margin_anomaly',
                'affected_count' => $updated,
                'cleared_compare_at' => $updated,
                'updated_products' => $updated,
            ];
        }

        $productId = (int) ($payload['product_id'] ?? 0);
        $owned = $productId > 0 && DB::table('account_product')
            ->where('account_id', $accountId)
            ->where('product_id', $productId)
            ->exists();
        if (! $owned) {
            throw ValidationException::withMessages(['product_id' => ['Product not found for this account.']]);
        }

        $updates = [];
        if (array_key_exists('cost_price', $payload) && $payload['cost_price'] !== '') {
            $updates['cost_price'] = $payload['cost_price'] === null ? null : round(max(0.0, (float) $payload['cost_price']), 2);
        }
        if (array_key_exists('compare_at_price', $payload)) {
            $updates['compare_at_price'] = ($payload['compare_at_price'] === null || $payload['compare_at_price'] === '')
                ? null
                : round(max(0.0, (float) $payload['compare_at_price']), 2);
        }

        if ($updates !== []) {
            $updates['updated_at'] = now();
            DB::table('products')->where('id', $productId)->update($updates);
        }

        if (array_key_exists('price', $payload) && $payload['price'] !== null && $payload['price'] !== '') {
            $newPrice = round((float) $payload['price'], 2);
            if ($newPrice < 0) {
                throw ValidationException::withMessages(['price' => ['Price must be >= 0.']]);
            }
            $this->importExport->upsertBaseOfferPrice($accountId, $productId, $newPrice, $accountUserId);
        }

        return [
            'action' => 'fix_price_margin_anomaly',
            'product_id' => $productId,
            'affected_count' => 1,
            'updated_products' => 1,
        ];
    }

    private function assignBrand(int $accountId, array $payload, int $accountUserId): array
    {
        $brandId = (int) ($payload['brand_id'] ?? 0);
        $productIds = array_values(array_unique(array_filter(array_map('intval', $payload['product_ids'] ?? []), fn ($id) => $id > 0)));

        $brandOwned = $brandId > 0 && DB::table('brands')
            ->where('id', $brandId)
            ->where('account_id', $accountId)
            ->whereNull('deleted_at')
            ->exists();
        if (! $brandOwned) {
            throw ValidationException::withMessages(['brand_id' => ['Brand not found for this account.']]);
        }

        $ownedProducts = $productIds !== []
            ? DB::table('account_product')->where('account_id', $accountId)->whereIn('product_id', $productIds)->pluck('product_id')->map(fn ($i) => (int) $i)->all()
            : [];

        foreach ($ownedProducts as $pid) {
            $this->importExport->attachBrand($accountId, $pid, $brandId, $accountUserId);
        }

        return [
            'action' => 'assign_brand',
            'brand_id' => $brandId,
            'affected_count' => count($ownedProducts),
            'updated_products' => count($ownedProducts),
        ];
    }

    private function assignCategory(int $accountId, array $payload): array
    {
        $taxonomyId = (int) ($payload['taxonomy_id'] ?? 0);
        $productIds = array_values(array_unique(array_filter(array_map('intval', $payload['product_ids'] ?? []), fn ($id) => $id > 0)));

        $accountUserIds = DB::table('account_user')->where('account_id', $accountId)->pluck('id')->all();
        $catOwned = $taxonomyId > 0 && DB::table('taxonomies')
            ->where('id', $taxonomyId)
            ->whereIn('account_user_id', $accountUserIds)
            ->whereNull('deleted_at')
            ->exists();
        if (! $catOwned) {
            throw ValidationException::withMessages(['taxonomy_id' => ['Category not found for this account.']]);
        }

        $ownedProducts = $productIds !== []
            ? DB::table('account_product')->where('account_id', $accountId)->whereIn('product_id', $productIds)->pluck('product_id')->map(fn ($i) => (int) $i)->all()
            : [];

        foreach ($ownedProducts as $pid) {
            $this->importExport->attachCategory($accountId, $pid, $taxonomyId);
        }

        return [
            'action' => 'assign_category',
            'taxonomy_id' => $taxonomyId,
            'affected_count' => count($ownedProducts),
            'updated_products' => count($ownedProducts),
        ];
    }

    private function mergeDuplicateCategories(int $accountId, array $payload): array
    {
        $targetId = (int) ($payload['target_taxonomy_id'] ?? 0);
        $sourceIds = array_values(array_unique(array_filter(
            array_map('intval', $payload['source_taxonomy_ids'] ?? []),
            fn ($id) => $id > 0 && $id !== $targetId
        )));

        if ($targetId <= 0 || $sourceIds === []) {
            throw ValidationException::withMessages([
                'source_taxonomy_ids' => ['Provide a valid target_taxonomy_id and at least one distinct source_taxonomy_id.'],
            ]);
        }

        $accountUserIds = DB::table('account_user')->where('account_id', $accountId)->pluck('id')->all();
        $ownedTarget = DB::table('taxonomies')
            ->where('id', $targetId)
            ->whereIn('account_user_id', $accountUserIds)
            ->whereNull('deleted_at')
            ->exists();
        if (! $ownedTarget) {
            throw ValidationException::withMessages(['target_taxonomy_id' => ['Target category not found for this account.']]);
        }

        $ownedSources = DB::table('taxonomies')
            ->whereIn('id', $sourceIds)
            ->whereIn('account_user_id', $accountUserIds)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($ownedSources) !== count($sourceIds)) {
            throw ValidationException::withMessages(['source_taxonomy_ids' => ['One or more source categories do not belong to this account.']]);
        }

        $existingTargetApIds = DB::table('taxonomy_product')
            ->where('taxonomy_id', $targetId)
            ->whereNull('deleted_at')
            ->pluck('account_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $sourceLinks = DB::table('taxonomy_product')
            ->whereIn('taxonomy_id', $ownedSources)
            ->whereNull('deleted_at')
            ->get(['id', 'account_product_id']);

        $reassigned = 0;
        $deduped = 0;
        $targetSet = array_fill_keys($existingTargetApIds, true);

        foreach ($sourceLinks as $link) {
            $apId = (int) $link->account_product_id;
            if (isset($targetSet[$apId])) {
                DB::table('taxonomy_product')->where('id', $link->id)->update([
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ]);
                $deduped++;
            } else {
                DB::table('taxonomy_product')->where('id', $link->id)->update([
                    'taxonomy_id' => $targetId,
                    'updated_at' => now(),
                ]);
                $targetSet[$apId] = true;
                $reassigned++;
            }
        }

        // Soft-delete source taxonomies
        DB::table('taxonomies')
            ->whereIn('id', $ownedSources)
            ->update(['deleted_at' => now(), 'updated_at' => now()]);

        return [
            'action' => 'merge_duplicate_categories',
            'target_taxonomy_id' => $targetId,
            'affected_count' => count($ownedSources),
            'merged_source_ids' => $ownedSources,
            'reassigned_links' => $reassigned,
            'deduplicated_links' => $deduped,
        ];
    }
}

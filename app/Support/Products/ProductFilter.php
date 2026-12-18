<?php

namespace App\Support\Products;

use App\Models\Product;
use App\Models\ProductVariationAttribute;
use Illuminate\Database\Eloquent\Builder;

/**
 * Normalises and applies the hierarchical product filter used by list pages.
 *
 * A clause is a product plus zero or more TypeAttribute groups. Groups are
 * AND-ed together, attributes inside one group are OR-ed, and clauses are
 * OR-ed together.
 */
final class ProductFilter
{
    /**
     * Convert the Laravel query-string representation into a small canonical
     * structure. Invalid or incomplete groups are ignored; an invalid product
     * clause is never broadened into an unfiltered query.
     */
    public static function normalize(array $raw): array
    {
        $filters = [];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $productId = filter_var($item['product_id'] ?? $item['id'] ?? null, FILTER_VALIDATE_INT);
            if (! $productId || $productId < 1) {
                continue;
            }

            $groupsByType = [];
            foreach ((array) ($item['groups'] ?? []) as $group) {
                if (! is_array($group)) {
                    continue;
                }

                $typeAttributeId = filter_var(
                    $group['type_attribute_id'] ?? $group['id'] ?? null,
                    FILTER_VALIDATE_INT
                );
                $attributeIds = collect((array) ($group['attribute_ids'] ?? []))
                    ->map(fn ($id) => filter_var($id, FILTER_VALIDATE_INT))
                    ->filter(fn ($id) => $id && $id > 0)
                    ->unique()
                    ->values()
                    ->all();

                if (! $typeAttributeId || $typeAttributeId < 1 || empty($attributeIds)) {
                    continue;
                }

                $typeAttributeId = (int) $typeAttributeId;
                $groupsByType[$typeAttributeId] = array_values(array_unique(array_merge(
                    $groupsByType[$typeAttributeId] ?? [],
                    array_map('intval', $attributeIds)
                )));
            }

            $groups = [];
            foreach ($groupsByType as $typeAttributeId => $attributeIds) {
                sort($attributeIds, SORT_NUMERIC);
                $groups[] = [
                    'type_attribute_id' => (int) $typeAttributeId,
                    'attribute_ids' => $attributeIds,
                ];
            }

            usort($groups, fn (array $left, array $right) => $left['type_attribute_id'] <=> $right['type_attribute_id']);

            $filters[] = [
                'product_id' => (int) $productId,
                'groups' => $groups,
            ];
        }

        $unique = [];
        foreach ($filters as $filter) {
            $key = json_encode($filter);
            $unique[$key] = $filter;
        }

        return array_values($unique);
    }

    /** Extract and normalize product_filters from a request array. */
    public static function fromInput(array $input): array
    {
        return self::normalize((array) ($input['product_filters'] ?? []));
    }

    /** Whether the request contains at least one structured product clause. */
    public static function hasStructured(array $input): bool
    {
        return self::fromInput($input) !== [];
    }

    /**
     * Apply the filter to a parent model having a direct relation to PVAs,
     * such as Supplier::activePvas or Warehouse::activePvas.
     */
    public static function applyToPvaRelation(Builder $query, string $relation, array $filters): Builder
    {
        $filters = self::withoutUnrestrictedGroups($filters);
        if (empty($filters)) {
            return $query;
        }

        $query->where(function (Builder $parentQuery) use ($relation, $filters): void {
            foreach ($filters as $index => $filter) {
                $method = $index === 0 ? 'whereHas' : 'orWhereHas';
                $parentQuery->{$method}($relation, function (Builder $pvaQuery) use ($filter): void {
                    self::applyClauseToPva($pvaQuery, $filter);
                });
            }
        });

        return $query;
    }

    /**
     * Apply the filter to a parent model whose relation points to a line
     * model, which then belongs to a PVA (orders and movements).
     */
    public static function applyToLineRelation(
        Builder $query,
        string $lineRelation,
        string $pvaRelation,
        array $filters
    ): Builder {
        $filters = self::withoutUnrestrictedGroups($filters);
        if (empty($filters)) {
            return $query;
        }

        $query->where(function (Builder $parentQuery) use ($lineRelation, $pvaRelation, $filters): void {
            foreach ($filters as $index => $filter) {
                $method = $index === 0 ? 'whereHas' : 'orWhereHas';
                $parentQuery->{$method}($lineRelation, function (Builder $lineQuery) use ($pvaRelation, $filter): void {
                    $lineQuery->whereHas($pvaRelation, function (Builder $pvaQuery) use ($filter): void {
                        self::applyClauseToPva($pvaQuery, $filter);
                    });
                });
            }
        });

        return $query;
    }

    /**
     * Offers can be attached either to the whole product or to a specific
     * PVA. A product-level offer applies to every variation of that product.
     */
    public static function applyToOfferRelation(Builder $query, array $filters): Builder
    {
        $filters = self::withoutUnrestrictedGroups($filters);
        if (empty($filters)) {
            return $query;
        }

        $query->where(function (Builder $offerQuery) use ($filters): void {
            foreach ($filters as $index => $filter) {
                $method = $index === 0 ? 'where' : 'orWhere';
                $offerQuery->{$method}(function (Builder $clauseQuery) use ($filter): void {
                    $clauseQuery
                        ->whereHas('products', function (Builder $productQuery) use ($filter): void {
                            $productQuery
                                ->whereKey($filter['product_id'])
                                ->where('products.statut', Product::STATUS_ACTIVE);

                            if (! empty($filter['groups'])) {
                                $productQuery->whereHas('activePvas', function (Builder $pvaQuery) use ($filter): void {
                                    self::applyClauseToPva($pvaQuery, $filter);
                                });
                            }
                        })
                        ->orWhereHas('productVariationAttributes', function (Builder $pvaQuery) use ($filter): void {
                            self::applyClauseToPva($pvaQuery, $filter);
                        });
                });
            }
        });

        return $query;
    }

    /** Restrict the same variation IDs for movement rows, totals and stock. */
    public static function matchingVariationIds(array $filters): array
    {
        $filters = self::withoutUnrestrictedGroups($filters);
        if (! $filters) {
            return [];
        }

        return ProductVariationAttribute::query()
            ->where(function (Builder $query) use ($filters) {
                foreach ($filters as $filter) {
                    $query->orWhere(fn (Builder $variation) => self::applyClauseToPva($variation, $filter));
                }
            })->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Each distinct relation narrows the list. Any selected ID within a relation may match. */
    public static function applyListFilters(Builder $query, array $input, array $relations, bool $offers = false): void
    {
        foreach ($relations as $key => $relation) {
            $ids = array_filter((array) ($input[$key] ?? []), fn ($id) => filled($id) && is_scalar($id));
            if ($ids) {
                $query->whereHas($relation, fn (Builder $related) => $related->whereKey(array_map('intval', $ids)));
            }
        }

        $filters = self::fromInput($input);
        if (! $filters) {
            $filters = self::normalize(array_map(fn ($id) => ['product_id' => $id], (array) ($input['products'] ?? [])));
        }
        if ($offers) {
            self::applyToOfferRelation($query, $filters);
        } else {
            self::applyToPvaRelation($query, 'activePvas', $filters);
        }
    }

    /** Return parent IDs after applying a direct-PVA relation filter. */
    public static function matchingIds(Builder $query, string $relation, array $filters): array
    {
        self::applyToPvaRelation($query, $relation, $filters);

        $model = $query->getModel();
        $key = $model->qualifyColumn($model->getKeyName());

        return $query->pluck($key)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Build the Product → TypeAttribute → Attribute tree used by list filters.
     * ProductAccountScope keeps the result inside the current account.
     */
    public static function treeOptions(): array
    {
        $products = Product::query()
            ->where('products.statut', Product::STATUS_ACTIVE)
            ->with([
                'activePvas.variationAttribute.childVariationAttributes.attribute.typeAttribute',
            ])
            ->orderBy('products.title')
            ->orderBy('products.id')
            ->get(['products.id', 'products.title', 'products.reference']);

        return $products->map(function (Product $product): array {
            $attributes = $product->activePvas
                ->flatMap(fn ($pva) => $pva->variationAttribute?->childVariationAttributes ?? [])
                ->map(function ($child): ?array {
                    $attribute = $child->attribute;
                    $type = $attribute?->typeAttribute;

                    if (! $attribute || ! $type) {
                        return null;
                    }

                    return [
                        'type_id' => (int) $type->id,
                        'type_title' => (string) $type->title,
                        'id' => (int) $attribute->id,
                        'title' => (string) $attribute->title,
                        'code' => $attribute->code,
                    ];
                })
                ->filter()
                ->unique(fn (array $item): string => $item['type_id'] . ':' . $item['id'])
                ->values();

            $groups = $attributes
                ->groupBy('type_id')
                ->map(function ($items): array {
                    $first = $items->first();

                    return [
                        'id' => (int) $first['type_id'],
                        'title' => $first['type_title'],
                        'children' => $items
                            ->sortBy(fn (array $item) => [$item['title'], $item['id']])
                            ->map(fn (array $item) => [
                                'id' => $item['id'],
                                'title' => $item['title'],
                                'code' => $item['code'],
                            ])
                            ->values()
                            ->all(),
                    ];
                })
                ->sortBy(fn (array $group) => [$group['title'], $group['id']])
                ->values()
                ->all();

            return [
                'id' => (int) $product->id,
                'title' => (string) $product->title,
                'reference' => $product->reference,
                'children' => $groups,
            ];
        })->unique('id')->values()->all();
    }

    /** Apply one canonical clause to a ProductVariationAttribute query. */
    private static function applyClauseToPva(Builder $query, array $filter): void
    {
        $query
            ->where('product_id', $filter['product_id'])
            ->whereHas('product', function (Builder $productQuery) use ($filter): void {
                // ProductAccountScope prevents a crafted product_filters
                // request from crossing the active account boundary.
                $productQuery
                    ->whereKey($filter['product_id'])
                    ->where('products.statut', Product::STATUS_ACTIVE)
                    ->whereNull('products.deleted_at');
            });

        foreach ($filter['groups'] as $group) {
            $query->whereHas('variationAttribute.childVariationAttributes', function (Builder $childQuery) use ($group): void {
                $childQuery
                    ->whereIn('attribute_id', $group['attribute_ids'])
                    ->whereHas('attribute', function (Builder $attributeQuery) use ($group): void {
                        $attributeQuery->where('types_attribute_id', $group['type_attribute_id']);
                    });
            });
        }
    }

    /**
     * A complete TypeAttribute group does not constrain a product. The tree
     * already sends canonical groups, but applying this on the server also
     * keeps direct/legacy API callers consistent with the same rule.
     */
    private static function withoutUnrestrictedGroups(array $filters): array
    {
        $productIds = collect($filters)
            ->filter(fn (array $filter): bool => ! empty($filter['groups']))
            ->pluck('product_id')
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return $filters;
        }

        $available = [];
        Product::query()
            ->whereIn('products.id', $productIds->all())
            ->where('products.statut', Product::STATUS_ACTIVE)
            ->with(['activePvas.variationAttribute.childVariationAttributes.attribute.typeAttribute'])
            ->get(['products.id'])
            ->each(function (Product $product) use (&$available): void {
                foreach ($product->activePvas as $pva) {
                    foreach ($pva->variationAttribute?->childVariationAttributes ?? [] as $child) {
                        $attribute = $child->attribute;
                        $type = $attribute?->typeAttribute;
                        if ($attribute && $type) {
                            $available[(int) $product->id][(int) $type->id][(int) $attribute->id] = true;
                        }
                    }
                }
            });

        return array_map(function (array $filter) use ($available): array {
            $productAvailable = $available[$filter['product_id']] ?? [];
            $filter['groups'] = array_values(array_filter(
                $filter['groups'],
                function (array $group) use ($productAvailable): bool {
                    $availableIds = array_keys($productAvailable[$group['type_attribute_id']] ?? []);

                    // An unknown group remains restrictive and therefore
                    // correctly produces no matching PVA.
                    if ($availableIds === []) {
                        return true;
                    }

                    return count(array_diff($availableIds, $group['attribute_ids'])) > 0
                        || count(array_diff($group['attribute_ids'], $availableIds)) > 0;
                }
            ));

            return $filter;
        }, $filters);
    }
}

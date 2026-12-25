<?php

namespace App\Services;

use App\Models\BrandSource;
use App\Models\City;
use App\Models\Customer;
use App\Models\Offer;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use Illuminate\Support\Facades\DB;

class OfferEligibilityService
{
    /**
     * Offer types where a positive `price` acts as a minimum subtotal threshold.
     */
    private const SUBTOTAL_THRESHOLD_TYPES = [2, 3, 6, 7, 8];

    /**
     * Resolve active promotional offers eligible for the given order context.
     *
     * Note: offer_type_id = 1 ('DFP') stores base product prices, NOT promotions.
     *
     * @param  int  $accountId
     * @param  array{
     *     product_ids?: array<int>|string|null,
     *     city_id?: int|string|null,
     *     brand_source_id?: int|string|null,
     *     customer_id?: int|string|null,
     *     subtotal?: float|int|string|null
     * }  $context
     * @return array<int, array<string, mixed>>
     */
    public static function eligible(int $accountId, array $context = []): array
    {
        $productIds = self::normalizeIdList($context['product_ids'] ?? []);
        $cityId = self::normalizeNullableInt($context['city_id'] ?? null);
        $brandSourceId = self::normalizeNullableInt($context['brand_source_id'] ?? null);
        $customerId = self::normalizeNullableInt($context['customer_id'] ?? null);
        $hasSubtotal = array_key_exists('subtotal', $context) && $context['subtotal'] !== null && $context['subtotal'] !== '';
        $subtotal = $hasSubtotal ? (float) $context['subtotal'] : null;

        $city = $cityId ? City::with('region')->find($cityId) : null;
        $regionId = $city?->region_id ? (int) $city->region_id : null;
        $countryId = $city?->region?->country_id ? (int) $city->region->country_id : null;

        $brandSource = $brandSourceId
            ? BrandSource::where('account_id', $accountId)->find($brandSourceId)
            : null;
        $brandId = $brandSource?->brand_id ? (int) $brandSource->brand_id : null;
        $sourceId = $brandSource?->source_id ? (int) $brandSource->source_id : null;

        $customer = $customerId
            ? Customer::withoutGlobalScopes()->whereNull('deleted_at')->where('account_id', $accountId)->find($customerId)
            : null;
        $customerTypeId = $customer?->customer_type_id ? (int) $customer->customer_type_id : null;

        // Resolve taxonomy IDs for the given product IDs via account_product -> taxonomy_product.
        $productTaxonomyMap = [];
        if (!empty($productIds)) {
            $rows = DB::table('taxonomy_product')
                ->join('account_product', 'account_product.id', '=', 'taxonomy_product.account_product_id')
                ->where('account_product.account_id', $accountId)
                ->whereIn('account_product.product_id', $productIds)
                ->whereNull('taxonomy_product.deleted_at')
                ->select('account_product.product_id', 'taxonomy_product.taxonomy_id')
                ->get();

            foreach ($rows as $row) {
                $pid = (int) $row->product_id;
                $tid = (int) $row->taxonomy_id;
                $productTaxonomyMap[$pid][$tid] = true;
            }
        }

        $now = now();

        $offers = Offer::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('account_id', $accountId)
            ->where('statut', 1)
            ->where('offer_type_id', '!=', 1)
            ->where(function ($q) use ($now) {
                $q->whereNull('started')->orWhere('started', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('expired')->orWhere('expired', '>=', $now);
            })
            ->with([
                'offerType',
                'products',
                'productVariationAttributes',
                'taxonomies',
                'brands',
                'sources',
                'brandSources',
                'cities',
                'regions',
                'countries',
                'customers',
                'customerTypes',
                'offerable',
            ])
            ->orderByDesc('id')
            ->get();

        // Preload gift product titles in a single query.
        $giftProductIds = $offers->flatMap(function (Offer $offer) {
            return $offer->offerable
                ->filter(fn ($row) => (int) $row->gift === 1 && (int) ($row->statut ?? 1) === 1)
                ->map(fn ($row) => (int) ($row->product_id ?: $row->offerable_id));
        })->filter(fn ($id) => $id > 0)->unique()->values()->all();

        $giftProducts = !empty($giftProductIds)
            ? Product::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->whereIn('id', $giftProductIds)
                ->get(['id', 'title', 'reference'])
                ->keyBy('id')
            : collect();

        $eligible = [];

        foreach ($offers as $offer) {
            $activeOfferables = $offer->offerable->filter(fn ($row) => (int) ($row->statut ?? 1) === 1);
            $giftRows = $activeOfferables->filter(fn ($row) => (int) $row->gift === 1)->values();
            $giftPivotIds = $giftRows->pluck('id')->map(fn ($id) => (int) $id)->all();

            // 1. Subtotal threshold check (for discount offer types when price > 0 and subtotal provided).
            $offerTypeId = (int) $offer->offer_type_id;
            $threshold = (float) ($offer->price ?? 0);
            if ($hasSubtotal && $threshold > 0 && in_array($offerTypeId, self::SUBTOTAL_THRESHOLD_TYPES, true)) {
                if ($subtotal < $threshold) {
                    continue;
                }
            }

            $firstMatchedOfferableId = null;

            // 2. Product / PVA / Taxonomy dimension (empty = unrestricted).
            $nonGiftProducts = $offer->products->filter(
                fn ($p) => !in_array((int) $p->pivot->id, $giftPivotIds, true)
                    && (int) ($activeOfferables->firstWhere('id', $p->pivot->id)?->statut ?? 1) === 1
            );
            $pvas = $offer->productVariationAttributes->filter(
                fn ($pva) => (int) ($activeOfferables->firstWhere('id', $pva->pivot->id)?->statut ?? 1) === 1
            );
            $taxonomies = $offer->taxonomies->filter(
                fn ($t) => (int) ($activeOfferables->firstWhere('id', $t->pivot->id)?->statut ?? 1) === 1
            );

            $isProductConstrained = $nonGiftProducts->isNotEmpty() || $pvas->isNotEmpty() || $taxonomies->isNotEmpty();
            $matchedProductIds = [];

            if ($isProductConstrained) {
                if (empty($productIds)) {
                    continue;
                }

                $productIdLookup = array_flip($productIds);

                foreach ($nonGiftProducts as $product) {
                    $pid = (int) $product->id;
                    if (isset($productIdLookup[$pid])) {
                        $matchedProductIds[$pid] = $pid;
                        $firstMatchedOfferableId ??= (int) $product->pivot->id;
                    }
                }

                foreach ($pvas as $pva) {
                    $pid = (int) $pva->product_id;
                    if (isset($productIdLookup[$pid])) {
                        $matchedProductIds[$pid] = $pid;
                        $firstMatchedOfferableId ??= (int) $pva->pivot->id;
                    }
                }

                if ($taxonomies->isNotEmpty()) {
                    $offerTaxonomyLookup = array_flip($taxonomies->pluck('id')->map(fn ($id) => (int) $id)->all());
                    foreach ($productIds as $pid) {
                        $pTaxIds = array_keys($productTaxonomyMap[$pid] ?? []);
                        foreach ($pTaxIds as $tid) {
                            if (isset($offerTaxonomyLookup[$tid])) {
                                $matchedProductIds[$pid] = $pid;
                                if ($firstMatchedOfferableId === null) {
                                    $matchedTax = $taxonomies->firstWhere('id', $tid);
                                    $firstMatchedOfferableId = $matchedTax ? (int) $matchedTax->pivot->id : null;
                                }
                                break;
                            }
                        }
                    }
                }

                if (empty($matchedProductIds)) {
                    continue;
                }
            } else {
                $matchedProductIds = $productIds;
            }

            // 3. Location dimension: city / region / country (empty = unrestricted).
            $cities = $offer->cities->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);
            $regions = $offer->regions->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);
            $countries = $offer->countries->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);

            if ($cities->isNotEmpty() || $regions->isNotEmpty() || $countries->isNotEmpty()) {
                if (!$cityId || !$city) {
                    continue;
                }
                $cityMatch = $cities->firstWhere('id', $cityId);
                $regionMatch = $regionId ? $regions->firstWhere('id', $regionId) : null;
                $countryMatch = $countryId ? $countries->firstWhere('id', $countryId) : null;

                if (!$cityMatch && !$regionMatch && !$countryMatch) {
                    continue;
                }

                $firstMatchedOfferableId ??= (int) ($cityMatch?->pivot?->id ?? $regionMatch?->pivot?->id ?? $countryMatch?->pivot?->id);
            }

            // 4. Brand / Source dimension: brandSource / brand / source (empty = unrestricted).
            $brandSources = $offer->brandSources->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);
            $brands = $offer->brands->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);
            $sources = $offer->sources->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);

            if ($brandSources->isNotEmpty() || $brands->isNotEmpty() || $sources->isNotEmpty()) {
                if (!$brandSourceId || !$brandSource) {
                    continue;
                }
                $bsMatch = $brandSources->firstWhere('id', $brandSourceId);
                $brandMatch = $brandId ? $brands->firstWhere('id', $brandId) : null;
                $sourceMatch = $sourceId ? $sources->firstWhere('id', $sourceId) : null;

                if (!$bsMatch && !$brandMatch && !$sourceMatch) {
                    continue;
                }

                $firstMatchedOfferableId ??= (int) ($bsMatch?->pivot?->id ?? $brandMatch?->pivot?->id ?? $sourceMatch?->pivot?->id);
            }

            // 5. Customer dimension: customer / customerType (empty = unrestricted).
            $customers = $offer->customers->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);
            $customerTypes = $offer->customerTypes->filter(fn ($m) => (int) ($activeOfferables->firstWhere('id', $m->pivot->id)?->statut ?? 1) === 1);

            if ($customers->isNotEmpty() || $customerTypes->isNotEmpty()) {
                if (!$customerId || !$customer) {
                    continue;
                }
                $custMatch = $customers->firstWhere('id', $customerId);
                $custTypeMatch = $customerTypeId ? $customerTypes->firstWhere('id', $customerTypeId) : null;

                if (!$custMatch && !$custTypeMatch) {
                    continue;
                }

                $firstMatchedOfferableId ??= (int) ($custMatch?->pivot?->id ?? $custTypeMatch?->pivot?->id);
            }

            // Fallback offerable_id if offer is unrestricted on all dimensions.
            if ($firstMatchedOfferableId === null) {
                $fallbackOfferable = $activeOfferables->firstWhere('gift', 0) ?? $activeOfferables->first() ?? $offer->offerable->first();
                $firstMatchedOfferableId = $fallbackOfferable ? (int) $fallbackOfferable->id : null;
            }

            $discount = (float) ($offer->discount ?? 0);
            $discountMode = $offerTypeId === 3 ? 'percent' : 'fixed';
            $subtotalValue = $subtotal ?? 0.0;
            $computedDiscount = $discountMode === 'percent'
                ? round($subtotalValue * ($discount / 100), 2)
                : ($subtotalValue > 0 ? min($subtotalValue, $discount) : $discount);

            $shippingPrice = $offer->shipping_price !== null ? (float) $offer->shipping_price : null;
            $freeShipping = $offer->shipping_price !== null && (float) $offer->shipping_price === 0.0 && $offerTypeId !== 1;

            $gifts = $giftRows->map(function ($row) use ($giftProducts) {
                $giftProductId = (int) ($row->product_id ?: $row->offerable_id);
                $product = $giftProducts->get($giftProductId);

                return [
                    'offerable_id' => (int) $row->id,
                    'product_id' => $giftProductId,
                    'title' => $product?->title,
                    'reference' => $product?->reference,
                ];
            })->values()->all();

            $eligible[] = [
                'id' => (int) $offer->id,
                'code' => $offer->code,
                'title' => $offer->title,
                'offer_type_id' => $offerTypeId,
                'offer_type' => $offer->offerType ? [
                    'id' => (int) $offer->offerType->id,
                    'code' => $offer->offerType->code,
                    'title' => $offer->offerType->title,
                ] : null,
                'price' => (float) ($offer->price ?? 0),
                'discount' => $discount,
                'discount_mode' => $discountMode,
                'computed_discount' => $computedDiscount,
                'shipping_price' => $shippingPrice,
                'free_shipping' => $freeShipping,
                'offerable_id' => $firstMatchedOfferableId,
                'matched_product_ids' => array_values($matchedProductIds),
                'gifts' => $gifts,
            ];
        }

        return $eligible;
    }

    /**
     * @param  array<int|string>|string|null  $raw
     * @return array<int>
     */
    private static function normalizeIdList(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    private static function normalizeNullableInt(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}

<?php

namespace App\Services;

use App\Models\City;
use App\Models\CityAlias;

/**
 * Shared city name normalizer and alias resolver used by WooCommerce imports,
 * webhook processing, and city-alias management.
 */
class CityAliasResolver
{
    public static function normalize(string $raw): string
    {
        // Strip UTF-8 BOM
        $str = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;

        // Strip Arabic diacritics (tashkeel) and tatweel
        $str = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $str) ?? $str;

        // Normalize Arabic letter variants
        $str = strtr($str, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);

        // Strip Latin combining accents while keeping Arabic/Unicode letters intact
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($str, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $str = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $str;
            }
        }

        $str = strtr($str, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a', 'Å' => 'a',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u',
            'ç' => 'c', 'Ç' => 'c', 'ñ' => 'n', 'Ñ' => 'n', 'ÿ' => 'y', 'Ÿ' => 'y',
            'œ' => 'oe', 'Œ' => 'oe', 'æ' => 'ae', 'Æ' => 'ae',
        ]);

        $str = mb_strtolower($str, 'UTF-8');

        // Replace punctuation/symbols with spaces, keep Unicode letters/digits/whitespace
        $str = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $str) ?? $str;
        $str = preg_replace('/\s+/u', ' ', $str) ?? $str;

        return trim($str);
    }

    public static function resolve(string $raw, ?int $accountId = null): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        // 1-3: exact match on full normalized string (account alias -> global alias -> city title)
        $cities = null;
        $matched = self::resolveExactNormalized($raw, $accountId, $cities);
        if ($matched !== null) {
            return $matched;
        }

        // 4: split composite tokens e.g. "Taroudant - تارودانت" or "Assays ( agadir )"
        $parts = preg_split('/[\-\/\(\)]+/u', $raw) ?: [];
        if (count($parts) > 1) {
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '' || mb_strlen($part) < 2) {
                    continue;
                }

                $matched = self::resolveExactNormalized($part, $accountId, $cities);
                if ($matched !== null) {
                    return $matched;
                }
            }
        }

        // 5: legacy corrupted-accent regex match for DB titles like K??nitra, F??s
        $cleanInput = preg_replace('/[^a-z0-9]/', '', self::normalize($raw)) ?? '';
        if (strlen($cleanInput) >= 3) {
            $cities ??= City::all(['id', 'title']);
            foreach ($cities as $city) {
                $title = (string) $city->title;
                if (! str_contains($title, '?')) {
                    continue;
                }

                $cleanTitle = preg_replace('/[^a-z0-9\?]/', '', mb_strtolower($title, 'UTF-8')) ?? '';
                if ($cleanTitle === '') {
                    continue;
                }

                $regex = '/^' . preg_replace('/\?+/', '[a-z]*', $cleanTitle) . '$/i';
                if (@preg_match($regex, $cleanInput)) {
                    return (int) $city->id;
                }
            }
        }

        return null;
    }

    public static function resolveCity(string $raw, ?int $accountId = null): ?City
    {
        $cityId = self::resolve($raw, $accountId);

        return $cityId ? City::find($cityId) : null;
    }

    private static function resolveExactNormalized(string $raw, ?int $accountId, &$cities): ?int
    {
        $norm = self::normalize($raw);
        if ($norm === '') {
            return null;
        }

        // 1. Account-specific city alias
        if ($accountId !== null) {
            $cityId = CityAlias::where('account_id', $accountId)
                ->where('normalized_alias', $norm)
                ->value('city_id');
            if ($cityId !== null) {
                return (int) $cityId;
            }
        }

        // 2. Global city alias
        $cityId = CityAlias::whereNull('account_id')
            ->where('normalized_alias', $norm)
            ->value('city_id');
        if ($cityId !== null) {
            return (int) $cityId;
        }

        // 3. Direct normalized match against cities.title
        $cities ??= City::all(['id', 'title']);
        foreach ($cities as $city) {
            if (self::normalize((string) $city->title) === $norm) {
                return (int) $city->id;
            }
        }

        return null;
    }
}

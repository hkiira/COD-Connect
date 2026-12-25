<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('city_aliases')) {
            Schema::create('city_aliases', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('account_id')->nullable()->index('city_aliases_account_id_idx');
                $table->unsignedBigInteger('city_id')->index('city_aliases_city_id_idx');
                $table->string('alias', 150);
                $table->string('normalized_alias', 150)->index('city_aliases_normalized_alias_idx');
                $table->string('locale', 10)->nullable();
                $table->timestamps();

                $table->unique(['account_id', 'normalized_alias'], 'city_aliases_account_norm_unique');
            });
        }

        $this->seedMoroccanAliases();
    }

    public function down(): void
    {
        Schema::dropIfExists('city_aliases');
    }

    private function seedMoroccanAliases(): void
    {
        if (! Schema::hasTable('cities')) {
            return;
        }

        $cities = DB::table('cities')->whereNull('deleted_at')->get(['id', 'title']);
        if ($cities->isEmpty()) {
            return;
        }

        $cityByNorm = [];
        foreach ($cities as $city) {
            $norm = $this->normalize((string) $city->title);
            if ($norm !== '' && ! isset($cityByNorm[$norm])) {
                $cityByNorm[$norm] = (int) $city->id;
            }
        }

        // Canonical lookup keys => [aliases with locale]
        $catalog = [
            [
                'match' => ['casablanca', 'casa'],
                'aliases' => [
                    ['Casablanca', 'fr'],
                    ['Casa', 'darija'],
                    ['Dar El Beida', 'fr'],
                    ['الدار البيضاء', 'ar'],
                    ['دار البيضاء', 'ar'],
                    ['كازا', 'darija'],
                    ['كازابلانكا', 'darija'],
                ],
            ],
            [
                'match' => ['rabat'],
                'aliases' => [
                    ['Rabat', 'fr'],
                    ['الرباط', 'ar'],
                    ['رباط', 'ar'],
                ],
            ],
            [
                'match' => ['marrakech', 'marrakesh'],
                'aliases' => [
                    ['Marrakech', 'fr'],
                    ['Marrakesh', 'en'],
                    ['Kech', 'darija'],
                    ['مراكش', 'ar'],
                    ['كش', 'darija'],
                ],
            ],
            [
                'match' => ['tanger', 'tangier'],
                'aliases' => [
                    ['Tanger', 'fr'],
                    ['Tangier', 'en'],
                    ['طنجة', 'ar'],
                ],
            ],
            [
                'match' => ['fes', 'fez', 'f??s'],
                'aliases' => [
                    ['Fes', 'fr'],
                    ['Fès', 'fr'],
                    ['Fez', 'en'],
                    ['فاس', 'ar'],
                ],
            ],
            [
                'match' => ['agadir'],
                'aliases' => [
                    ['Agadir', 'fr'],
                    ['أكادير', 'ar'],
                    ['اكادير', 'ar'],
                    ['أگادير', 'ar'],
                ],
            ],
            [
                'match' => ['meknes'],
                'aliases' => [
                    ['Meknes', 'fr'],
                    ['Meknès', 'fr'],
                    ['مكناس', 'ar'],
                ],
            ],
            [
                'match' => ['oujda'],
                'aliases' => [
                    ['Oujda', 'fr'],
                    ['وجدة', 'ar'],
                ],
            ],
            [
                'match' => ['kenitra', 'k??nitra'],
                'aliases' => [
                    ['Kenitra', 'fr'],
                    ['Kénitra', 'fr'],
                    ['القنيطرة', 'ar'],
                    ['قنيطرة', 'ar'],
                ],
            ],
            [
                'match' => ['tetouan'],
                'aliases' => [
                    ['Tetouan', 'fr'],
                    ['Tétouan', 'fr'],
                    ['تطوان', 'ar'],
                ],
            ],
            [
                'match' => ['sale'],
                'aliases' => [
                    ['Sale', 'fr'],
                    ['Salé', 'fr'],
                    ['سلا', 'ar'],
                ],
            ],
            [
                'match' => ['mohammedia'],
                'aliases' => [
                    ['Mohammedia', 'fr'],
                    ['المحمدية', 'ar'],
                    ['محمدية', 'ar'],
                ],
            ],
        ];

        $now = now();

        foreach ($catalog as $entry) {
            $cityId = $this->findCityId($cities, $cityByNorm, $entry['match']);
            if (! $cityId) {
                continue;
            }

            foreach ($entry['aliases'] as [$alias, $locale]) {
                $norm = $this->normalize($alias);
                if ($norm === '') {
                    continue;
                }

                // MySQL allows multiple NULLs in UNIQUE(account_id, normalized_alias),
                // so guard every global seed insert explicitly.
                $exists = DB::table('city_aliases')
                    ->whereNull('account_id')
                    ->where('normalized_alias', $norm)
                    ->exists();

                if ($exists) {
                    continue;
                }

                DB::table('city_aliases')->insert([
                    'account_id' => null,
                    'city_id' => $cityId,
                    'alias' => $alias,
                    'normalized_alias' => $norm,
                    'locale' => $locale,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    private function findCityId($cities, array $cityByNorm, array $matchKeys): ?int
    {
        foreach ($matchKeys as $key) {
            $normKey = $this->normalize($key);
            if ($normKey !== '' && isset($cityByNorm[$normKey])) {
                return $cityByNorm[$normKey];
            }
        }

        // Fallback for legacy corrupted city titles in DB (e.g. K??nitra, F??s)
        foreach ($cities as $city) {
            $rawTitle = mb_strtolower(trim((string) $city->title), 'UTF-8');
            if (! str_contains($rawTitle, '?')) {
                continue;
            }

            $regex = '/^' . preg_replace('/\?+/', '[a-z]*', preg_replace('/[^a-z0-9\?]/', '', $rawTitle)) . '$/i';

            foreach ($matchKeys as $key) {
                $cleanKey = preg_replace('/[^a-z0-9]/', '', $this->normalize($key));
                if ($cleanKey !== '' && @preg_match($regex, $cleanKey)) {
                    return (int) $city->id;
                }
            }
        }

        return null;
    }

    private function normalize(string $raw): string
    {
        $str = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $str = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $str) ?? $str;
        $str = strtr($str, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);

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
        $str = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $str) ?? $str;
        $str = preg_replace('/\s+/u', ' ', $str) ?? $str;

        return trim($str);
    }
};

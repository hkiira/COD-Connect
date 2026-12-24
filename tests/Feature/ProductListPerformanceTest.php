<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ProductListPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';

    private int $accountId;
    private int $accountUserId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';

        $user = User::where('email', self::EMAIL)->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }

        $this->accountId = (int) $accountUser->account_id;
        $this->accountUserId = (int) $accountUser->id;
        Passport::actingAs($user, [], 'api');
    }

    public function test_index_paginates_in_sql_with_limit_and_offset(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page1 = $this->getJson('/api/products?pagination[per_page]=5&pagination[current_page]=0');
        $queries1 = DB::getQueryLog();
        DB::disableQueryLog();

        $page1->assertOk()->assertJsonPath('statut', 1);
        $data1 = $page1->json('data');
        $total = (int) $page1->json('meta.total');

        $this->assertLessThanOrEqual(5, count($data1));
        $this->assertSame(5, (int) $page1->json('meta.per_page'));
        $this->assertSame(1, (int) $page1->json('meta.current_page'));

        $hasSqlLimit = collect($queries1)->contains(function (array $q) {
            $sql = strtolower($q['query']);
            return str_contains($sql, 'from `products`') && str_contains($sql, 'limit 5');
        });
        $this->assertTrue($hasSqlLimit, 'Expected SQL LIMIT 5 on products query');

        if ($total > 5) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page2 = $this->getJson('/api/products?pagination[per_page]=5&pagination[current_page]=1');
            $queries2 = DB::getQueryLog();
            DB::disableQueryLog();

            $page2->assertOk()->assertJsonPath('statut', 1);
            $data2 = $page2->json('data');
            $this->assertSame(2, (int) $page2->json('meta.current_page'));

            $ids1 = array_column($data1, 'id');
            $ids2 = array_column($data2, 'id');
            $this->assertSame([], array_values(array_intersect($ids1, $ids2)));

            $hasSqlOffset = collect($queries2)->contains(function (array $q) {
                $sql = strtolower($q['query']);
                return str_contains($sql, 'from `products`') && str_contains($sql, 'limit 5 offset 5');
            });
            $this->assertTrue($hasSqlOffset, 'Expected SQL LIMIT 5 OFFSET 5 on page 2 query');
        }
    }

    public function test_combining_brands_and_warehouses_intersects_results(): void
    {
        $brandId = DB::table('brands')->where('account_id', $this->accountId)->whereNull('deleted_at')->value('id');
        $warehouseId = DB::table('warehouses')->where('account_id', $this->accountId)->whereNull('deleted_at')->value('id');

        if (! $brandId || ! $warehouseId) {
            $this->markTestSkipped('Account lacks brand or warehouse for combined filter test.');
        }

        $brandOnlyIds = $this->getJson('/api/products?' . http_build_query([
            'brands' => [$brandId],
            'pagination' => ['per_page' => 200, 'current_page' => 0],
        ]))->assertOk()->json('data.*.id');

        $warehouseOnlyIds = $this->getJson('/api/products?' . http_build_query([
            'warehouses' => [$warehouseId],
            'pagination' => ['per_page' => 200, 'current_page' => 0],
        ]))->assertOk()->json('data.*.id');

        $combinedIds = $this->getJson('/api/products?' . http_build_query([
            'brands' => [$brandId],
            'warehouses' => [$warehouseId],
            'pagination' => ['per_page' => 200, 'current_page' => 0],
        ]))->assertOk()->json('data.*.id');

        $expectedIntersection = array_values(array_intersect($brandOnlyIds, $warehouseOnlyIds));
        sort($expectedIntersection);
        $actual = array_values($combinedIds);
        sort($actual);

        $this->assertSame($expectedIntersection, $actual);
    }

    public function test_index_handles_null_price_and_null_principal_image(): void
    {
        $uniqueRef = 'NULL-GUARD-' . uniqid();
        $product = Product::create([
            'reference' => $uniqueRef,
            'code' => $uniqueRef,
            'title' => $uniqueRef,
            'statut' => 1,
            'account_user_id' => $this->accountUserId,
            'product_type_id' => DB::table('product_types')->value('id'),
        ]);

        $response = $this->getJson('/api/products?' . http_build_query([
            'search' => $uniqueRef,
            'pagination' => ['per_page' => 10, 'current_page' => 0],
        ]));

        $response->assertOk()->assertJsonPath('statut', 1);
        $row = collect($response->json('data'))->firstWhere('id', $product->id);

        $this->assertNotNull($row);
        $this->assertSame(0, $row['price']);
        $this->assertSame([], $row['image']);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AccountUser;
use App\Models\Role;
use App\Models\User;
use App\Services\AccessPermissionService;
use App\Support\AccountContext;
use App\Support\Orders\OrderListFilters;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class AccessControlPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private AccountUser $actor;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';

        $user = User::where('email', 'abder.elachqar@gmail.com')->first();
        $this->actor = ($user ? $user->accountUsers()->where('statut', 1)->first() : null)
            ?? AccountUser::with('user')->where('statut', 1)->whereHas('user')->firstOrFail();

        $manager = Role::firstOrCreate(
            ['name' => 'manager', 'guard_name' => 'api'],
            ['statut' => 1]
        );
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $manager->id,
            'model_type' => AccountUser::class,
            'model_id' => $this->actor->id,
        ], []);

        Passport::actingAs($this->actor->user, [], 'api');
        AccountContext::flush();
        AccessPermissionService::clearSchemaCache();
    }

    public function test_access_control_index_query_count_is_constant_with_more_users(): void
    {
        // Warm schema cache on first request.
        $this->getJson('/api/access-control')->assertOk()->assertJsonPath('statut', 1);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $beforeResp = $this->getJson('/api/access-control');
        $beforeQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $beforeResp->assertOk()->assertJsonPath('statut', 1);
        $beforeCount = count($beforeQueries);

        $infoSchemaQueries = array_filter($beforeQueries, fn (array $q) => str_contains(strtolower($q['query']), 'information_schema'));
        $this->assertCount(0, $infoSchemaQueries, 'Expected 0 information_schema queries after schema cache warmup.');

        // Add 5 new account users inside the rolled-back transaction.
        $suffix = uniqid();
        for ($i = 1; $i <= 5; $i++) {
            $newUser = User::create([
                'name' => "perf-ac-{$suffix}-{$i}",
                'firstname' => 'Perf',
                'lastname' => "User{$i}",
                'email' => "perf-ac-{$suffix}-{$i}@example.test",
                'password' => bcrypt('password123'),
                'statut' => 1,
            ]);
            AccountUser::create([
                'account_id' => $this->actor->account_id,
                'user_id' => $newUser->id,
                'statut' => 1,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $afterResp = $this->getJson('/api/access-control');
        $afterQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $afterResp->assertOk()->assertJsonPath('statut', 1);
        $afterCount = count($afterQueries);

        $this->assertSame(
            $beforeCount,
            $afterCount,
            "AccessControlController@index should stay O(1) as users grow: before={$beforeCount}, after={$afterCount}"
        );
        $this->assertLessThanOrEqual(
            40,
            $afterCount,
            "Expected batched AccessControlController@index <= 40 queries (including middleware + cache), got {$afterCount}"
        );
    }

    public function test_orders_counts_returns_waiting_reviews_and_avoids_schema_queries(): void
    {
        // Warm schema cache.
        $this->getJson('/api/orders/counts')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson('/api/orders/counts');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk()->assertJsonPath('statut', 1);
        $infoSchemaQueries = array_filter($queries, fn (array $q) => str_contains(strtolower($q['query']), 'information_schema'));
        $this->assertCount(0, $infoSchemaQueries, 'Expected 0 information_schema queries on warmed /api/orders/counts.');

        $expectedWaiting = OrderListFilters::query(['has_reviews' => false])
            ->where('order_status_id', 7)
            ->count();

        $this->assertSame($expectedWaiting, (int) $response->json('data.waiting_reviews'));
    }

    public function test_forget_request_cache_clears_cached_account_user(): void
    {
        $service = app(AccessPermissionService::class);
        $req = \Illuminate\Http\Request::create('/api/test', 'GET');
        app()->instance('request', $req);

        $first = getAccountUser();
        $this->assertNotNull($first);
        $originalVersion = (int) ($first->access_version ?? 1);

        DB::table('account_user')->where('id', $first->id)->increment('access_version');

        // Without forgetRequestCache(), cached instance keeps old version.
        $stillCached = getAccountUser();
        $this->assertSame($originalVersion, (int) ($stillCached->access_version ?? 1));

        // After forgetRequestCache(), getAccountUser() reads the bumped row.
        $service->forgetRequestCache($first);
        $fresh = getAccountUser();
        $this->assertSame($originalVersion + 1, (int) ($fresh->access_version ?? 1));
    }
}

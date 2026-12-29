<?php

namespace Tests\Feature;

use App\Models\AccountUser;
use App\Services\AccessPermissionService;
use App\Services\NavBadgeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NavBadgesTest extends TestCase
{
    private AccountUser $actor;
    private array $permissions = [];
    private string $scope = 'account';
    private NavBadgeService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->actor = (new AccountUser())->forceFill(['account_id' => 7, 'id' => 10]);
        $access = $this->partialMock(AccessPermissionService::class);
        $access->shouldReceive('canAny')->andReturnUsing(
            fn ($actor, $keys) => (bool) array_intersect($keys, $this->permissions)
        );
        $access->shouldReceive('scopeFor')->andReturnUsing(fn () => ['scope_type' => $this->scope]);
        $this->service = new NavBadgeService($access);
    }

    private function fixtures(): void
    {
        config(['database.connections.badges' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('badges');
        DB::unprepared('
            CREATE TABLE account_user (id, account_id, statut);
            INSERT INTO account_user VALUES (10,7,1),(11,7,1),(12,8,1);
            CREATE TABLE payments (id, account_user_id, payment_id, deleted_at, statut, payment_type, settlement_amount, event_type);
            INSERT INTO payments VALUES (1,10,NULL,NULL,1,NULL,NULL,NULL),(2,11,NULL,NULL,3,NULL,NULL,NULL),
                (3,12,NULL,NULL,1,NULL,NULL,NULL),(4,10,1,NULL,3,"settlement",2,NULL),
                (5,10,NULL,1,1,NULL,NULL,NULL),(6,10,NULL,NULL,1,NULL,NULL,NULL),(7,10,NULL,NULL,2,NULL,NULL,NULL),
                (8,10,6,NULL,1,"settlement",10,NULL),(9,10,1,NULL,1,NULL,NULL,NULL);
            CREATE TABLE paymentables (payment_id, commission);
            INSERT INTO paymentables VALUES (1,10),(2,5),(3,4),(4,7),(5,2),(6,10),(7,9),(9,20);
            CREATE TABLE transactions (transaction_type, transaction_id, statut, deleted_at, category, direction, amount);
            CREATE TABLE mouvements (account_id, deleted_at, mouvement_type_id, transfer_status);
            INSERT INTO mouvements VALUES (7,NULL,4,"in_transit"),(8,NULL,1,"in_transit"),(7,NULL,1,"received");
            CREATE TABLE products (id, statut, deleted_at, low_stock_threshold);
            INSERT INTO products VALUES (1,1,NULL,3),(2,1,NULL,5);
            CREATE TABLE account_product (product_id, account_id);
            INSERT INTO account_product VALUES (1,7),(2,8);
            CREATE TABLE product_variation_attribute (id, product_id, statut, deleted_at, low_stock_threshold);
            INSERT INTO product_variation_attribute VALUES (1,1,1,NULL,0),(2,1,1,NULL,2),(3,2,1,NULL,0),(4,1,0,NULL,0);
            CREATE TABLE warehouses (id, account_id, deleted_at, warehouse_nature_id);
            INSERT INTO warehouses VALUES (1,7,NULL,1),(2,7,NULL,2),(3,8,NULL,1);
            CREATE TABLE warehouse_pva (warehouse_id, product_variation_attribute_id, quantity, statut);
            INSERT INTO warehouse_pva VALUES (1,1,3,1),(2,1,90,1),(3,1,90,1),(1,2,10,1);
            CREATE TABLE orders (id, account_id, deleted_at, type, pickup_id, shipment_id, order_status_id);
            INSERT INTO orders VALUES (1,7,NULL,"sale",NULL,NULL,4),(2,7,NULL,"sale",1,NULL,5);
            CREATE TABLE order_pva (order_id, product_variation_attribute_id, deleted_at, order_status_id, quantity);
            INSERT INTO order_pva VALUES (1,2,NULL,NULL,8),(2,2,NULL,NULL,15);
        ');
    }

    public function test_endpoint_requires_workspace_access_and_returns_an_empty_object_without_domains(): void
    {
        $actor = AccountUser::with('user')->where('statut', 1)->whereHas('user')->firstOrFail();
        \Laravel\Passport\Passport::actingAs($actor->user, [], 'api');
        \App\Support\AccountContext::flush();
        $this->app['url']->forceRootUrl('http://localhost');
        $this->permissions = ['reports.view'];
        $this->getJson('/api/overviews/nav-badges')->assertForbidden();

        $this->permissions = ['workspace.view'];
        $response = $this->getJson('/api/overviews/nav-badges')->assertOk()->assertJsonPath('status', 'success');
        $this->assertEquals((object) [], json_decode($response->getContent())->data);
    }

    public function test_permissions_gate_each_domain_before_cache_lookup(): void
    {
        $this->assertSame([], $this->service->counts($this->actor));
        Cache::put('nav_badge:7:pending_confirmation', 12);
        foreach (['orders.view', 'orders.confirm'] as $permission) {
            $this->permissions = [$permission];
            $this->assertSame(['pending_confirmation' => 12], $this->service->counts($this->actor));
        }
    }

    public function test_payments_are_root_only_tenant_isolated_and_restricted_counts_never_share_cache(): void
    {
        $this->fixtures();
        $this->permissions = ['payments.view'];
        $this->assertSame(['pending_payments' => 2], $this->service->counts($this->actor));
        $this->scope = 'self';
        $this->assertSame(['pending_payments' => 1], $this->service->counts($this->actor));
        $this->scope = 'account';
        $this->assertSame(2, Cache::get('nav_badge:7:pending_payments'));
        $other = (new AccountUser())->forceFill(['account_id' => 8, 'id' => 12]);
        $this->assertSame(['pending_payments' => 1], $this->service->counts($other));
    }

    public function test_quarantine_and_picked_lines_are_excluded_and_forget_refreshes_atp(): void
    {
        $this->fixtures();
        $this->permissions = ['inventory.view'];
        $this->assertSame(['low_stock_alerts' => 2, 'in_transit_transfers' => 1], $this->service->counts($this->actor));
        DB::table('order_pva')->where('order_id', 1)->delete();
        $this->assertSame(2, $this->service->counts($this->actor)['low_stock_alerts']);
        NavBadgeService::forget(7, 'low_stock_alerts');
        $this->assertSame(1, $this->service->counts($this->actor)['low_stock_alerts']);
    }

    public function test_all_counters_run_against_the_application_schema(): void
    {
        $this->permissions = ['orders.confirm', 'inventory.view', 'payments.view'];
        $this->actor->account_id = 2147483647;
        $this->assertSame([
            'pending_confirmation' => 0,
            'low_stock_alerts' => 0,
            'in_transit_transfers' => 0,
            'pending_payments' => 0,
        ], $this->service->counts($this->actor));
    }
}

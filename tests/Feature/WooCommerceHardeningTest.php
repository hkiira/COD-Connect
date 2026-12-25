<?php

namespace Tests\Feature;

use App\Jobs\BatchImportWooCommerceOrdersJob;
use App\Jobs\RetryWooCommerceLogsJob;
use App\Models\City;
use App\Models\CityAlias;
use App\Models\Order;
use App\Models\User;
use App\Models\WooCommerce\OrderLink;
use App\Models\WooCommerce\OrderQuarantine;
use App\Models\WooCommerce\Store;
use App\Models\WooCommerce\SyncLog;
use App\Services\CityAliasResolver;
use App\Services\WooCommerce\OrderService;
use App\Services\WooCommerce\StatusPusher;
use App\Support\Orders\OrderPayment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * S-CW-1 & S-CW-5 hardening tests:
 * - CityAliasResolver FR/AR/Darija + global seed idempotency + CRUD protection
 * - Unmatched city quarantine (never FALLBACK_CITY_ID=4) + resolve with save_alias
 * - block_partial_item_imports default true + force_import override
 * - discount_total persistence + COD vs prepaid mapping + PDF ticket prepaid banner
 * - Per-order transaction isolation
 * - modified_after 5m overlap cursor pagination in wc:sync-stores
 * - Logs wc_id/date_from/date_to filters + retry-failed queue job
 * - Order list match_filter/date filters + meta.counts + import-batch queue job
 */
class WooCommerceHardeningTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';
    private const BASE = 'https://hardening.example.test/wp-json/wc/v3';

    private User $user;
    private int $accountId;
    private int $storeId;
    private Store $store;
    private int $pvaId;
    private int $brandSourceId;
    private int $cityId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost', 'cache.default' => 'array']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';

        $user = User::where('email', self::EMAIL)->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }
        $this->user = $user;
        $this->accountId = (int) $accountUser->account_id;

        $pva = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->where('au.account_id', $this->accountId)
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->select('pva.id', 'pva.product_id')
            ->first();

        $brandSource = DB::table('brand_source')->where('account_id', $this->accountId)->value('id');
        $city = DB::table('cities')->where('id', '!=', 4)->first() ?? DB::table('cities')->first();
        if (! $pva || ! $brandSource || ! $city) {
            $this->markTestSkipped('The account needs a product, a brand source, and a city.');
        }

        $this->pvaId = (int) $pva->id;
        $this->brandSourceId = (int) $brandSource;
        $this->cityId = (int) $city->id;

        Passport::actingAs($user, [], 'api');

        $response = $this->postJson('/api/wc/stores', [
            'name' => 'Hardening Shop',
            'base_url' => self::BASE,
            'consumer_key' => 'ck_hard',
            'consumer_secret' => 'cs_hard',
            'webhook_secret' => 'whsec_hard_secret',
            'default_brand_source_id' => $this->brandSourceId,
            'wc_status_after_import' => 'completed',
            'auto_import' => true,
            'import_statuses' => ['processing'],
        ])->assertStatus(201);

        $this->assertTrue((bool) $response->json('data.block_partial_item_imports'));
        $this->assertTrue((bool) $response->json('data.has_webhook_secret'));
        $this->assertArrayNotHasKey('webhook_secret', $response->json('data'));

        $this->storeId = (int) $response->json('data.id');
        $this->store = Store::withoutGlobalScopes()->findOrFail($this->storeId);
    }

    private function link(int $wcProduct = 500, int $wcVariation = 501): void
    {
        $this->postJson("/api/wc/stores/{$this->storeId}/links", [
            'wc_product_id' => $wcProduct,
            'wc_variation_id' => $wcVariation,
            'product_variation_attribute_id' => $this->pvaId,
        ])->assertOk();
    }

    private function wcOrder(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'status' => 'processing',
            'total' => '350',
            'discount_total' => '0',
            'currency' => 'MAD',
            'date_created' => '2026-10-11T12:00:00',
            'date_modified' => '2026-10-11T12:05:00',
            'shipping_total' => '30',
            'payment_method' => 'cod',
            'payment_method_title' => 'Cash on delivery',
            'customer_note' => 'Hardening test',
            'billing' => [
                'first_name' => 'Youssef',
                'last_name' => 'Test',
                'phone' => '06112233' . str_pad((string) ($id % 100), 2, '0', STR_PAD_LEFT),
                'address_1' => '12 Rue Liberté',
                'city' => (string) $this->cityId,
            ],
            'line_items' => [
                ['id' => 1, 'product_id' => 500, 'variation_id' => 501, 'name' => 'Jacket', 'sku' => 'JK-1', 'quantity' => 1, 'price' => '320'],
            ],
        ], $overrides);
    }

    public function test_city_alias_resolver_normalizes_fr_ar_darija_and_global_seed_is_idempotent(): void
    {
        $this->assertSame('fes', CityAliasResolver::normalize('Fès'));
        $this->assertSame('kenitra', CityAliasResolver::normalize('Kénitra'));
        $this->assertSame('الدار البيضاء', CityAliasResolver::normalize('الدار البيضاء'));
        $this->assertSame('اكادير', CityAliasResolver::normalize('أكادير'));
        $this->assertSame('طنجه', CityAliasResolver::normalize('طنجة'));

        // Global seed rows exist and running the migration's up() again does not duplicate any global row
        $beforeCount = CityAlias::whereNull('account_id')->count();
        $this->assertGreaterThan(0, $beforeCount);

        $migration = require database_path('migrations/2026_12_25_000003_create_city_aliases_table.php');
        $migration->up();

        $afterCount = CityAlias::whereNull('account_id')->count();
        $this->assertSame($beforeCount, $afterCount);

        // Global seeded Casablanca variants resolve to the same canonical city
        $casaId = CityAliasResolver::resolve('Casa');
        if ($casaId !== null) {
            $this->assertSame($casaId, CityAliasResolver::resolve('الدار البيضاء'));
            $this->assertSame($casaId, CityAliasResolver::resolve('كازا'));
            $this->assertSame($casaId, CityAliasResolver::resolve('Zone - كازا'));
        }

        // Account-specific alias CRUD + 403 protection on global aliases
        $globalRow = CityAlias::whereNull('account_id')->firstOrFail();
        $this->putJson("/api/city-aliases/{$globalRow->id}", ['alias' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/city-aliases/{$globalRow->id}")->assertStatus(403);

        $created = $this->postJson('/api/city-aliases', [
            'city_id' => $this->cityId,
            'alias' => 'MyCustomDarijaCity',
            'locale' => 'darija',
        ])->assertStatus(201)->json('data');

        $this->assertSame($this->cityId, CityAliasResolver::resolve('mycustomdarijacity', $this->accountId));
        $this->assertNull(CityAliasResolver::resolve('mycustomdarijacity', $this->accountId + 99999));

        $this->putJson("/api/city-aliases/{$created['id']}", ['alias' => 'RenamedDarijaCity'])->assertOk();
        $this->assertSame($this->cityId, CityAliasResolver::resolve('RenamedDarijaCity', $this->accountId));

        $this->deleteJson("/api/city-aliases/{$created['id']}")->assertOk();
        $this->assertNull(CityAliasResolver::resolve('RenamedDarijaCity', $this->accountId));
    }

    public function test_unmatched_city_quarantines_without_fallback_city_and_can_be_resolved_with_alias(): void
    {
        $this->link();

        $unknownCityOrder = $this->wcOrder(8101, [
            'billing' => [
                'first_name' => 'Salma',
                'last_name' => 'UnknownCity',
                'phone' => '0612000111',
                'address_1' => 'Quartier X',
                'city' => 'Atlantis Unknown Town 999',
            ],
        ]);

        Http::fake([
            self::BASE . '/orders/8101' => Http::sequence()
                ->push($unknownCityOrder)
                ->push($unknownCityOrder)
                ->push(['id' => 8101, 'status' => 'completed']),
        ]);

        $importRes = $this->postJson("/api/wc/stores/{$this->storeId}/orders/import", [
            'orders' => [['wc_order_id' => 8101]],
        ])->assertOk();

        $importRes->assertJsonPath('results.0.success', false)
            ->assertJsonPath('results.0.quarantined', true)
            ->assertJsonPath('results.0.reason', OrderQuarantine::REASON_NEEDS_CITY_MAPPING);

        // Must NOT create any order or silently use city_id=4
        $this->assertDatabaseMissing('woocommerce_order_links', [
            'store_id' => $this->storeId,
            'wc_order_id' => 8101,
        ]);

        $quarantine = OrderQuarantine::where('store_id', $this->storeId)
            ->where('wc_order_id', 8101)
            ->firstOrFail();
        $this->assertSame(OrderQuarantine::REASON_NEEDS_CITY_MAPPING, $quarantine->reason);
        $this->assertSame('Atlantis Unknown Town 999', $quarantine->raw_city);
        $this->assertNull($quarantine->resolved_at);

        // List quarantined orders endpoint
        $this->getJson("/api/wc/stores/{$this->storeId}/quarantined-orders")
            ->assertOk()
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('data.0.wc_order_id', 8101);

        // Resolve quarantined order + save alias
        $resolveRes = $this->postJson("/api/wc/stores/{$this->storeId}/quarantined-orders/{$quarantine->id}/resolve", [
            'city_id' => $this->cityId,
            'save_alias' => true,
        ])->assertOk();

        $resolveRes->assertJsonPath('statut', 1)
            ->assertJsonPath('result.success', true);

        $quarantine->refresh();
        $this->assertNotNull($quarantine->resolved_at);
        $this->assertSame($this->cityId, (int) $quarantine->resolved_city_id);

        // Alias was persisted and now resolves future orders
        $this->assertSame($this->cityId, CityAliasResolver::resolve('Atlantis Unknown Town 999', $this->accountId));
        $orderId = (int) $resolveRes->json('result.system_order_id');
        $this->assertSame($this->cityId, (int) Order::withoutGlobalScopes()->whereKey($orderId)->value('city_id'));
    }

    public function test_block_partial_item_imports_and_force_import_override(): void
    {
        $this->link(500, 501);

        $partialOrder = $this->wcOrder(8201, [
            'line_items' => [
                ['id' => 1, 'product_id' => 500, 'variation_id' => 501, 'name' => 'Linked Item', 'sku' => 'L-1', 'quantity' => 1, 'price' => '200'],
                ['id' => 2, 'product_id' => 999, 'variation_id' => 998, 'name' => 'Unlinked Item', 'sku' => 'U-2', 'quantity' => 1, 'price' => '150'],
            ],
        ]);

        Http::fake([
            self::BASE . '/orders/8201' => Http::sequence()
                ->push($partialOrder)
                ->push($partialOrder)
                ->push(['id' => 8201, 'status' => 'completed']),
        ]);

        // Blocked by default (block_partial_item_imports = true)
        $blocked = $this->postJson("/api/wc/stores/{$this->storeId}/orders/import", [
            'orders' => [['wc_order_id' => 8201]],
        ])->assertOk();

        $blocked->assertJsonPath('results.0.success', false)
            ->assertJsonPath('results.0.quarantined', true)
            ->assertJsonPath('results.0.reason', OrderQuarantine::REASON_PARTIAL_ITEMS);

        $this->assertDatabaseHas('woocommerce_order_quarantines', [
            'store_id' => $this->storeId,
            'wc_order_id' => 8201,
            'reason' => OrderQuarantine::REASON_PARTIAL_ITEMS,
        ]);

        // Explicit force_import = true imports the matched items
        $forced = $this->postJson("/api/wc/stores/{$this->storeId}/orders/import", [
            'orders' => [['wc_order_id' => 8201, 'force_import' => true]],
        ])->assertOk();

        $forced->assertJsonPath('results.0.success', true);
        $this->assertDatabaseHas('woocommerce_order_links', [
            'store_id' => $this->storeId,
            'wc_order_id' => 8201,
        ]);
    }

    public function test_discount_total_and_cod_vs_prepaid_mapping_and_pdf_ticket_banner(): void
    {
        // Unit check of OrderPayment::fromWooCommerce
        $codMap = OrderPayment::fromWooCommerce(['payment_method' => 'cod']);
        $this->assertSame(OrderPayment::TYPE_COD, $codMap['payment_type_id']);
        $this->assertSame(OrderPayment::METHOD_CASH, $codMap['payment_method_id']);
        $this->assertFalse($codMap['is_prepaid']);

        $cardMap = OrderPayment::fromWooCommerce(['payment_method' => 'stripe']);
        $this->assertSame(OrderPayment::TYPE_PREPAID, $cardMap['payment_type_id']);
        $this->assertSame(OrderPayment::METHOD_CARD, $cardMap['payment_method_id']);
        $this->assertTrue($cardMap['is_prepaid']);

        $bacsMap = OrderPayment::fromWooCommerce(['payment_method' => 'bacs']);
        $this->assertSame(OrderPayment::TYPE_PREPAID, $bacsMap['payment_type_id']);
        $this->assertSame(OrderPayment::METHOD_BANK_TRANSFER, $bacsMap['payment_method_id']);

        $chequeMap = OrderPayment::fromWooCommerce(['payment_method' => 'cheque']);
        $this->assertSame(OrderPayment::TYPE_PREPAID, $chequeMap['payment_type_id']);
        $this->assertSame(OrderPayment::METHOD_CHEQUE, $chequeMap['payment_method_id']);

        // End-to-end WooCommerce import persists discount_total and prepaid payment type/method
        $this->link();

        $prepaidOrder = $this->wcOrder(8301, [
            'discount_total' => '45.50',
            'payment_method' => 'cmi',
            'payment_method_title' => 'Carte Bancaire CMI',
        ]);
        $codOrder = $this->wcOrder(8302, [
            'discount_total' => '15.00',
            'payment_method' => 'cod',
            'payment_method_title' => 'Cash on delivery',
        ]);

        Http::fake([
            self::BASE . '/orders/8301' => Http::sequence()->push($prepaidOrder)->push(['id' => 8301, 'status' => 'completed']),
            self::BASE . '/orders/8302' => Http::sequence()->push($codOrder)->push(['id' => 8302, 'status' => 'completed']),
        ]);

        $res = $this->postJson("/api/wc/stores/{$this->storeId}/orders/import", [
            'orders' => [['wc_order_id' => 8301], ['wc_order_id' => 8302]],
        ])->assertOk();

        $prepaidId = (int) $res->json('results.0.system_order_id');
        $codId = (int) $res->json('results.1.system_order_id');

        $prepaidModel = Order::withoutGlobalScopes()->findOrFail($prepaidId);
        $codModel = Order::withoutGlobalScopes()->findOrFail($codId);

        $this->assertEquals(45.50, (float) $prepaidModel->discount);
        $this->assertSame(OrderPayment::TYPE_PREPAID, (int) $prepaidModel->payment_type_id);
        $this->assertSame(OrderPayment::METHOD_CARD, (int) $prepaidModel->payment_method_id);

        $this->assertEquals(15.00, (float) $codModel->discount);
        $this->assertSame(OrderPayment::TYPE_COD, (int) $codModel->payment_type_id);
        $this->assertSame(OrderPayment::METHOD_CASH, (int) $codModel->payment_method_id);

        // Render PDF tickets Blade view for both prepaid and COD orders
        $prepaidHtml = view('pdf.tickets', [
            'datas' => [[
                'code' => $prepaidModel->code,
                'customer' => 'Youssef Test',
                'address' => '12 Rue Liberté',
                'phones' => ['0611223301'],
                'products' => ['1 x Jacket'],
                'total' => '0 DH',
                'real_total' => '274.5 DH',
                'is_prepaid' => true,
                'payment_method_title' => 'Carte Bancaire',
                'discount' => 45.5,
                'qr_code' => 'dummy.png',
            ]],
        ])->render();

        $this->assertStringContainsString('PAYÉE — NE PAS ENCAISSER', $prepaidHtml);
        $this->assertStringContainsString('0 DH', $prepaidHtml);

        $codHtml = view('pdf.tickets', [
            'datas' => [[
                'code' => $codModel->code,
                'customer' => 'Youssef Test',
                'address' => '12 Rue Liberté',
                'phones' => ['0611223302'],
                'products' => ['1 x Jacket'],
                'total' => '305 DH',
                'real_total' => '305 DH',
                'is_prepaid' => false,
                'payment_method_title' => 'Espèces',
                'discount' => 15.0,
                'qr_code' => 'dummy.png',
            ]],
        ])->render();

        $this->assertStringNotContainsString('PAYÉE — NE PAS ENCAISSER', $codHtml);
        $this->assertStringContainsString('305 DH', $codHtml);
    }

    public function test_per_order_transaction_isolation_keeps_valid_sibling_when_another_fails(): void
    {
        $this->link();

        $goodOrder = $this->wcOrder(8401);
        $badCityOrder = $this->wcOrder(8402, [
            'billing' => [
                'first_name' => 'Bad',
                'last_name' => 'City',
                'phone' => '0611223344',
                'address_1' => 'Nowhere',
                'city' => 'NonExistentCityXYZ999',
            ],
        ]);

        Http::fake([
            self::BASE . '/orders/8401' => Http::sequence()->push($goodOrder)->push(['id' => 8401, 'status' => 'completed']),
            self::BASE . '/orders/8402' => Http::response($badCityOrder),
        ]);

        $res = $this->postJson("/api/wc/stores/{$this->storeId}/orders/import", [
            'orders' => [['wc_order_id' => 8401], ['wc_order_id' => 8402]],
        ])->assertOk();

        $res->assertJsonPath('results.0.success', true)
            ->assertJsonPath('results.1.success', false)
            ->assertJsonPath('results.1.quarantined', true);

        $this->assertDatabaseHas('woocommerce_order_links', ['store_id' => $this->storeId, 'wc_order_id' => 8401]);
        $this->assertDatabaseMissing('woocommerce_order_links', ['store_id' => $this->storeId, 'wc_order_id' => 8402]);
        $this->assertDatabaseHas('woocommerce_order_quarantines', ['store_id' => $this->storeId, 'wc_order_id' => 8402]);
    }

    public function test_sync_stores_uses_modified_after_cursor_pagination(): void
    {
        $this->link();

        $page1Order = $this->wcOrder(8501);
        $page2Order = $this->wcOrder(8502);

        $capturedListRequests = [];
        Http::fake(function (HttpClientRequest $request) use ($page1Order, $page2Order, &$capturedListRequests) {
            if (str_contains($request->url(), '/orders?')) {
                $capturedListRequests[] = $request->url();
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $page = (int) ($q['page'] ?? 1);
                if (! empty($q['modified_after'])) {
                    return Http::response([], 200, ['X-WP-Total' => '0', 'X-WP-TotalPages' => '1']);
                }

                return $page === 1
                    ? Http::response([$page1Order], 200, ['X-WP-Total' => '100', 'X-WP-TotalPages' => '2'])
                    : Http::response([$page2Order], 200, ['X-WP-Total' => '100', 'X-WP-TotalPages' => '2']);
            }
            if (str_ends_with($request->url(), '/orders/8501')) {
                return Http::response($request->method() === 'PUT' ? ['id' => 8501, 'status' => 'completed'] : $page1Order);
            }
            if (str_ends_with($request->url(), '/orders/8502')) {
                return Http::response($request->method() === 'PUT' ? ['id' => 8502, 'status' => 'completed'] : $page2Order);
            }

            return Http::response([], 200);
        });

        Artisan::call('wc:sync-stores', ['--store' => $this->storeId]);

        // Both pages imported
        $this->assertDatabaseHas('woocommerce_order_links', ['store_id' => $this->storeId, 'wc_order_id' => 8501]);
        $this->assertDatabaseHas('woocommerce_order_links', ['store_id' => $this->storeId, 'wc_order_id' => 8502]);

        // Cursor updated on store
        $this->store->refresh();
        $this->assertNotNull($this->store->last_sync_cursor);
        $this->assertGreaterThanOrEqual(2, count($capturedListRequests));
        $this->assertStringContainsString('orderby=modified', $capturedListRequests[0]);
        $this->assertStringContainsString('order=asc', $capturedListRequests[0]);

        // Second run passes modified_after cursor (with 5-minute overlap)
        Artisan::call('wc:sync-stores', ['--store' => $this->storeId]);
        $lastReq = end($capturedListRequests);
        $this->assertStringContainsString('modified_after=', (string) $lastReq);
    }

    public function test_logs_filters_and_retry_failed_job(): void
    {
        $this->link();
        Queue::fake();

        $oldLog = SyncLog::create([
            'store_id' => $this->storeId,
            'account_id' => $this->accountId,
            'direction' => 'import',
            'entity' => 'order',
            'status' => 'failed',
            'wc_id' => 8601,
            'message' => 'Old failed import',
        ]);
        DB::table('woocommerce_sync_logs')
            ->where('id', $oldLog->id)
            ->update(['created_at' => now()->subDays(10)]);

        $todayLog = SyncLog::create([
            'store_id' => $this->storeId,
            'account_id' => $this->accountId,
            'direction' => 'import',
            'entity' => 'order',
            'status' => 'failed',
            'wc_id' => 8602,
            'message' => 'Today failed import',
        ]);

        // Filter by wc_id
        $this->getJson("/api/wc/stores/{$this->storeId}/logs?wc_id=8602")
            ->assertOk()
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('data.0.wc_id', 8602);

        // Filter by date_from / date_to (scoped to direction=import so link() mapping log is excluded)
        $today = now()->toDateString();
        $this->getJson("/api/wc/stores/{$this->storeId}/logs?direction=import&date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('data.0.id', $todayLog->id);

        // Queue retry-failed with wc_id filter -> 202 + job dispatched
        $this->postJson("/api/wc/stores/{$this->storeId}/logs/retry-failed", [
            'direction' => 'import',
            'wc_id' => 8602,
        ])
            ->assertStatus(202)
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('queued_count', 1);

        Queue::assertPushedOn('woocommerce', RetryWooCommerceLogsJob::class, function (RetryWooCommerceLogsJob $job) {
            return $job->storeId === $this->storeId && (int) ($job->filters['wc_id'] ?? 0) === 8602;
        });

        // Execute RetryWooCommerceLogsJob synchronously to verify retry outcome
        $order8602 = $this->wcOrder(8602);
        Http::fake([
            self::BASE . '/orders/8602' => Http::sequence()->push($order8602)->push(['id' => 8602, 'status' => 'completed']),
        ]);

        (new RetryWooCommerceLogsJob(
            storeId: $this->storeId,
            filters: ['direction' => 'import', 'wc_id' => 8602],
        ))->handle(app(StatusPusher::class));

        $todayLog->refresh();
        $oldLog->refresh();
        $this->assertSame('skipped', $todayLog->status);
        $this->assertSame('failed', $oldLog->status);
        $this->assertDatabaseHas('woocommerce_order_links', ['store_id' => $this->storeId, 'wc_order_id' => 8602]);
    }

    public function test_order_list_match_filter_date_filters_and_import_batch_job(): void
    {
        $this->link();

        $readyOrder = $this->wcOrder(8701);
        $unmatchedOrder = $this->wcOrder(8702, [
            'line_items' => [
                ['id' => 2, 'product_id' => 999, 'variation_id' => 998, 'name' => 'Unknown', 'sku' => '', 'quantity' => 1, 'price' => '100'],
            ],
        ]);
        $unmappedCityOrder = $this->wcOrder(8703, [
            'billing' => [
                'first_name' => 'NoCity',
                'last_name' => 'User',
                'phone' => '0612340000',
                'address_1' => 'Street',
                'city' => 'UnknownMoonBase999',
            ],
        ]);

        Http::fake([
            self::BASE . '/orders?*' => Http::response(
                [$readyOrder, $unmatchedOrder, $unmappedCityOrder],
                200,
                ['X-WP-Total' => '3', 'X-WP-TotalPages' => '1']
            ),
        ]);

        $resReady = $this->getJson("/api/wc/stores/{$this->storeId}/orders?status=processing&match_filter=ready&date_from=2026-10-01&date_to=2026-10-31")
            ->assertOk();

        $resReady->assertJsonPath('meta.counts.all', 3)
            ->assertJsonPath('meta.counts.ready', 1)
            ->assertJsonPath('meta.counts.unmatched', 1)
            ->assertJsonPath('meta.counts.needs_city_mapping', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.wc_order_id', 8701);

        $this->getJson("/api/wc/stores/{$this->storeId}/orders?status=processing&match_filter=needs_city_mapping")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.wc_order_id', 8703);

        // import-batch queues BatchImportWooCommerceOrdersJob (202)
        Queue::fake();

        $this->postJson("/api/wc/stores/{$this->storeId}/orders/import-batch", [
            'orders' => [['wc_order_id' => 8701]],
        ])
            ->assertStatus(202)
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('count', 1);

        Queue::assertPushedOn('woocommerce', BatchImportWooCommerceOrdersJob::class, function (BatchImportWooCommerceOrdersJob $job) {
            return $job->storeId === $this->storeId && count($job->orders) === 1;
        });

        // Execute BatchImportWooCommerceOrdersJob directly -> imports order & records summary log
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            self::BASE . '/orders/8701' => Http::sequence()->push($readyOrder)->push(['id' => 8701, 'status' => 'completed']),
        ]);

        (new BatchImportWooCommerceOrdersJob(
            storeId: $this->storeId,
            orders: [['wc_order_id' => 8701]],
        ))->handle();

        $this->assertDatabaseHas('woocommerce_order_links', ['store_id' => $this->storeId, 'wc_order_id' => 8701]);
        $this->assertDatabaseHas('woocommerce_sync_logs', [
            'store_id' => $this->storeId,
            'direction' => 'import',
            'status' => 'success',
        ]);
    }
}

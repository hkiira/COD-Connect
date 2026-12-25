<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ReviewController;
use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\City;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Phone;
use App\Models\Review;
use App\Models\ReviewAnswer;
use App\Models\ReviewQuestion;
use App\Models\Role;
use App\Models\Source;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomerIdentityService;
use App\Services\OrderDuplicateService;
use App\Support\AccountContext;
use App\Support\Orders\OrderListFilters;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class SalesQuickWinsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';
        AccountContext::flush();
    }

    protected function tearDown(): void
    {
        AccountContext::flush();
        parent::tearDown();
    }

    /**
     * Create an isolated tenant (Account + User + AccountUser + basic lookups) inside the transaction.
     *
     * @return array{account: Account, user: User, accountUser: AccountUser, brandSourceId: int, cityId: int, paymentTypeId: int, paymentMethodId: int, warehouseId: int}
     */
    private function createTenant(string $label = 'A'): array
    {
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'Test',
            'lastname' => $label,
            'name' => 'Test ' . $label,
            'email' => "sqw-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $account = Account::create([
            'title' => 'SQW Account ' . $suffix,
            'name' => 'SQW Account ' . $suffix,
        ]);

        $accountUser = AccountUser::create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        $managerRole = Role::firstOrCreate(
            ['name' => 'manager', 'guard_name' => 'api'],
            ['statut' => 1]
        );
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $managerRole->id,
            'model_type' => AccountUser::class,
            'model_id' => $accountUser->id,
        ], []);

        $brand = Brand::create([
            'title' => 'Brand ' . $suffix,
            'email' => "brand-{$suffix}@example.test",
            'account_id' => $account->id,
        ]);

        $source = Source::create([
            'title' => 'Source ' . $suffix,
            'account_id' => $account->id,
        ]);

        $brandSource = BrandSource::create([
            'brand_id' => $brand->id,
            'source_id' => $source->id,
            'account_id' => $account->id,
        ]);

        $warehouseId = DB::table('warehouses')->value('id');
        if (! $warehouseId) {
            $warehouseId = DB::table('warehouses')->insertGetId([
                'code' => 'WH-' . substr(uniqid(), -6),
                'title' => 'Warehouse ' . $suffix,
                'account_id' => $account->id,
                'warehouse_type_id' => DB::table('warehouse_types')->value('id') ?? 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $paymentTypeId = (int) (PaymentType::value('id') ?? PaymentType::create(['title' => 'COD'])->id);
        $paymentMethodId = (int) (PaymentMethod::value('id') ?? PaymentMethod::create(['title' => 'Cash'])->id);
        $cityId = (int) (City::value('id') ?? City::create(['title' => 'Casablanca'])->id);

        return [
            'account' => $account,
            'user' => $user,
            'accountUser' => $accountUser,
            'brandSourceId' => (int) $brandSource->id,
            'cityId' => $cityId,
            'paymentTypeId' => $paymentTypeId,
            'paymentMethodId' => $paymentMethodId,
            'warehouseId' => (int) $warehouseId,
        ];
    }

    private function actAsTenant(array $tenant): void
    {
        AccountContext::flush();
        Passport::actingAs($tenant['user'], [], 'api');
        $this->actingAs($tenant['user'], 'api');
    }

    private function makeOrder(array $tenant, Customer $customer, array $overrides = []): Order
    {
        return AccountContext::run($tenant['account']->id, function () use ($tenant, $customer, $overrides) {
            return Order::create(array_merge([
                'code' => 'SQW-' . strtoupper(uniqid()),
                'customer_id' => $customer->id,
                'brand_source_id' => $tenant['brandSourceId'],
                'order_status_id' => OrderStatus::PENDING,
                'account_id' => $tenant['account']->id,
                'payment_type_id' => $tenant['paymentTypeId'],
                'warehouse_id' => $tenant['warehouseId'],
                'payment_method_id' => $tenant['paymentMethodId'],
                'city_id' => $tenant['cityId'],
                'type' => 'sale',
                'discount' => 0,
            ], $overrides));
        });
    }

    private function addLine(Order $order, int $accountUserId, int $pvaId, float $price, int $qty, int $statusId): OrderPva
    {
        return OrderPva::create([
            'order_id' => $order->id,
            'account_user_id' => $accountUserId,
            'product_variation_attribute_id' => $pvaId,
            'price' => $price,
            'realprice' => $price,
            'initial_price' => $price,
            'quantity' => $qty,
            'order_status_id' => $statusId,
        ]);
    }

    private function anyPvaId(): int
    {
        $pvaId = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->value('pva.id');

        if (! $pvaId) {
            $this->markTestSkipped('Database needs at least one product_variation_attribute row.');
        }

        return (int) $pvaId;
    }

    public function test_sqw1_sales_overview_revenue_discount_conversion_and_status_fields(): void
    {
        Cache::flush();
        $tenant = $this->createTenant('SQW1');
        $this->actAsTenant($tenant);

        $pvaId = $this->anyPvaId();
        $productId = DB::table('product_variation_attribute')->where('id', $pvaId)->value('product_id');
        DB::table('account_product')->insertOrIgnore([
            'account_id' => $tenant['account']->id,
            'product_id' => $productId,
        ]);
        $auId = (int) $tenant['accountUser']->id;
        $customer = Customer::create(['name' => 'Overview Client', 'account_id' => $tenant['account']->id]);
        $now = now()->startOfMinute();

        // 1. DELIVERED sale order with discount=50, two active lines (400 + 100) and two cancelled/OOS lines (2, 3)
        // Net order revenue = GREATEST(0, (400 + 100) - 50) = 450 (discount deducted ONCE, lines 2 & 3 excluded)
        $orderDelivered = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'discount' => 50,
            'created_at' => $now,
        ]);
        $this->addLine($orderDelivered, $auId, $pvaId, 200, 2, OrderStatus::DELIVERED);
        $this->addLine($orderDelivered, $auId, $pvaId, 100, 1, OrderStatus::DELIVERED);
        $this->addLine($orderDelivered, $auId, $pvaId, 999, 1, OrderStatus::ABANDONED);
        $this->addLine($orderDelivered, $auId, $pvaId, 888, 1, OrderStatus::OUT_OF_STOCK);

        // Add review to delivered order so reviewed_shipped_ratio = 1 / 2 = 50%
        $starQId = DB::table('review_questions')->insertGetId([
            'account_id' => $tenant['account']->id,
            'text' => 'SQW1 Star',
            'type' => 'stars',
            'is_active' => 1,
            'is_required' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $review = Review::create(['order_id' => $orderDelivered->id, 'user_id' => $tenant['user']->id]);
        ReviewAnswer::create(['review_id' => $review->id, 'review_question_id' => $starQId, 'answer_value' => '5']);

        // 2. PAID sale order (revenue = 150, unreviewed -> shipped eligible [7, 10] count = 2)
        $orderPaid = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::PAID,
            'discount' => 0,
            'created_at' => $now,
        ]);
        $this->addLine($orderPaid, $auId, $pvaId, 150, 1, OrderStatus::PAID);

        // 3. IN_DELIVERY sale order (revenue = 300, confirmed+decided, NOT in reviewed_shipped_ratio [7, 10])
        $orderInDelivery = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::IN_DELIVERY,
            'created_at' => $now,
        ]);
        $this->addLine($orderInDelivery, $auId, $pvaId, 300, 1, OrderStatus::IN_DELIVERY);

        // 4. CANCELLED sale order (excluded from revenue & eligible_orders; counted in decided, not confirmed)
        $orderCancelled = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::CANCELLED,
            'created_at' => $now,
        ]);
        $this->addLine($orderCancelled, $auId, $pvaId, 500, 1, OrderStatus::CANCELLED);

        // 5. RETURNED sale order (excluded from revenue & eligible_orders; counted in confirmed, decided, returned)
        $orderReturned = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::RETURNED,
            'created_at' => $now,
        ]);
        $this->addLine($orderReturned, $auId, $pvaId, 400, 1, OrderStatus::RETURNED);

        // 6. PENDING sale order (eligible for revenue = 100; excluded from decided)
        $orderPending = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::PENDING,
            'created_at' => $now,
        ]);
        $this->addLine($orderPending, $auId, $pvaId, 100, 1, OrderStatus::PENDING);

        // 7. RETURN-type order (type = 'return') with DELIVERED status — MUST be excluded from revenue, conversion & reviewed ratio
        $orderTypeReturn = $this->makeOrder($tenant, $customer, [
            'type' => 'return',
            'order_status_id' => OrderStatus::DELIVERED,
            'created_at' => $now,
        ]);
        $this->addLine($orderTypeReturn, $auId, $pvaId, 777, 1, OrderStatus::DELIVERED);

        $date = $now->toDateString();
        $response = $this->getJson("/api/overviews/sales?start_date={$date}&end_date={$date}")
            ->assertOk();

        $summary = $response->json('data.summary');
        // Eligible revenue orders: delivered(450) + paid(150) + in_delivery(300) + pending(100) = 1000 across 4 eligible orders -> AOV 250
        $this->assertEquals(1000.0, (float) $summary['total_revenue']['value']);
        $this->assertEquals(250.0, (float) $summary['avg_order_value']['value']);

        // Conversion rate over sale orders: confirmed = 4 (7,10,6,11), decided = 5 (7,10,6,8,11) => 80.0%
        // Delivery rate: delivered = 2 (7,10), returned = 1 (11) => 66.7%
        $this->assertEquals(80.0, (float) $summary['conversion_rate']['value']);
        $this->assertSame(4, (int) $summary['conversion_rate']['confirmed_count']);
        $this->assertSame(5, (int) $summary['conversion_rate']['decided_count']);
        $this->assertEquals(66.7, (float) $summary['conversion_rate']['delivery_rate']);

        // Reviewed shipped ratio restricted to sale orders in [7, 10]: 1 reviewed / 2 shipped = 50.0%
        $this->assertEquals(50.0, (float) $summary['reviewed_shipped_ratio']['value']);

        // status_id present in orders_by_status and recent_orders
        $ordersByStatus = $response->json('data.orders_by_status');
        $this->assertNotEmpty($ordersByStatus);
        foreach ($ordersByStatus as $row) {
            $this->assertArrayHasKey('status_id', $row);
            $this->assertIsInt($row['status_id']);
        }

        $recentOrders = $response->json('data.recent_orders');
        $this->assertNotEmpty($recentOrders);
        foreach ($recentOrders as $row) {
            $this->assertArrayHasKey('status_id', $row);
            $this->assertIsInt($row['status_id']);
        }

        // top_selling_products includes revenue
        $topProducts = $response->json('data.top_selling_products');
        $this->assertNotEmpty($topProducts);
        $this->assertArrayHasKey('revenue', $topProducts[0]);
        $this->assertEquals(1050.0, (float) $topProducts[0]['revenue']); // gross line total before order-level discount
    }

    public function test_sqw2_agent_stats_returns_out_of_stock_and_splits_in_trouble_from_returned(): void
    {
        $tenant = $this->createTenant('SQW2');
        $this->actAsTenant($tenant);

        $auId = (int) $tenant['accountUser']->id;
        $customer = Customer::create(['name' => 'Stats Client', 'account_id' => $tenant['account']->id]);
        $now = now()->startOfMinute();

        // Create active comments with explicit NULL postponed on OOS to verify COALESCE(c.postponed, 0) = 0
        $confirmedCommentId = DB::table('comments')->insertGetId([
            'title' => 'SQW2 Confirmed',
            'statut' => 1,
            'postponed' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $oosCommentId = DB::table('comments')->insertGetId([
            'title' => 'SQW2 OOS',
            'statut' => 1,
            'postponed' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $postponedOosCommentId = DB::table('comments')->insertGetId([
            'title' => 'SQW2 Postponed',
            'statut' => 1,
            'postponed' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $orderDelivered = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED, 'created_at' => $now]);
        $orderReturned = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::RETURNED, 'created_at' => $now]);
        $orderInTrouble = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::IN_TROUBLE, 'created_at' => $now]);
        $orderOos = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::OUT_OF_STOCK, 'created_at' => $now]);
        $orderPostponed = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::OUT_OF_STOCK, 'created_at' => $now]);

        foreach ([$orderDelivered, $orderReturned, $orderInTrouble] as $ord) {
            DB::table('order_comment')->insert([
                'order_id' => $ord->id,
                'comment_id' => $confirmedCommentId,
                'account_user_id' => $auId,
                'order_status_id' => OrderStatus::CONFIRMED,
                'type' => 'comment',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('order_comment')->insert([
            'order_id' => $orderOos->id,
            'comment_id' => $oosCommentId,
            'account_user_id' => $auId,
            'order_status_id' => OrderStatus::OUT_OF_STOCK,
            'type' => 'comment',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Postponed comment on OOS status must NOT be counted as out_of_stock
        DB::table('order_comment')->insert([
            'order_id' => $orderPostponed->id,
            'comment_id' => $postponedOosCommentId,
            'account_user_id' => $auId,
            'order_status_id' => OrderStatus::OUT_OF_STOCK,
            'type' => 'comment',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $date = $now->toDateString();
        $res = $this->getJson("/api/orders/agents/stats?start_date={$date}&end_date={$date}")
            ->assertOk();

        $agentRow = collect($res->json('data.agents'))->firstWhere('agent.id', $auId);
        $this->assertNotNull($agentRow);
        $this->assertSame(1, $agentRow['out_of_stock']);
        $this->assertSame(1, $agentRow['delivered']);
        $this->assertSame(1, $agentRow['returned']);
        $this->assertSame(1, $agentRow['in_trouble']);
        // delivery_rate excludes in_trouble: 1 / (1 + 1) * 100 = 50.0 (not 33.3)
        $this->assertEquals(50.0, (float) $agentRow['delivery_rate']);

        $totals = $res->json('data.totals');
        $this->assertSame(1, $totals['out_of_stock']);
        $this->assertSame(1, $totals['in_trouble']);
        $this->assertEquals(50.0, (float) $totals['delivery_rate']);
    }

    public function test_sqw4_woocommerce_import_defaults_status_to_processing_when_unset(): void
    {
        $user = User::where('email', 'abder.elachqar@gmail.com')->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available for WooCommerce store test.');
        }

        $accountId = (int) $accountUser->account_id;
        $pva = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->where('au.account_id', $accountId)
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->select('pva.id')
            ->first();
        $brandSourceId = DB::table('brand_source')->where('account_id', $accountId)->value('id');
        $cityId = DB::table('cities')->value('id');

        if (! $pva || ! $brandSourceId || ! $cityId) {
            $this->markTestSkipped('Account needs a product variation, brand source, and city.');
        }

        AccountContext::flush();
        Passport::actingAs($user, [], 'api');

        $baseUrl = 'https://sqw4-default.example.test/wp-json/wc/v3';
        $storeId = (int) $this->postJson('/api/wc/stores', [
            'name' => 'SQW4 Default Shop',
            'base_url' => $baseUrl,
            'consumer_key' => 'ck_sqw4',
            'consumer_secret' => 'cs_sqw4',
            'default_brand_source_id' => $brandSourceId,
        ])->assertStatus(201)->json('data.id');

        // Explicitly set wc_status_after_import to empty string to exercise the OrderService::import fallback
        DB::table('woocommerce_stores')->where('id', $storeId)->update(['wc_status_after_import' => '']);

        $this->postJson("/api/wc/stores/{$storeId}/links", [
            'wc_product_id' => 8801,
            'wc_variation_id' => 8802,
            'product_variation_attribute_id' => (int) $pva->id,
        ])->assertOk();

        Http::fake([
            $baseUrl . '/orders/99401' => Http::sequence()
                ->push([
                    'id' => 99401,
                    'status' => 'on-hold',
                    'total' => '250',
                    'currency' => 'MAD',
                    'date_created' => '2026-12-25T10:00:00',
                    'shipping_total' => '30',
                    'customer_note' => 'SQW4 fallback test',
                    'billing' => [
                        'first_name' => 'SQW4',
                        'last_name' => 'Buyer',
                        'phone' => '0600099401',
                        'address_1' => 'Rue Test',
                        'city' => (string) $cityId,
                    ],
                    'line_items' => [[
                        'id' => 1,
                        'product_id' => 8801,
                        'variation_id' => 8802,
                        'name' => 'Item',
                        'sku' => '',
                        'quantity' => 1,
                        'price' => '220',
                    ]],
                ])
                ->push(['id' => 99401, 'status' => 'processing']),
        ]);

        $this->postJson("/api/wc/stores/{$storeId}/orders/import", [
            'orders' => [['wc_order_id' => 99401]],
        ])->assertOk()->assertJsonPath('results.0.success', true);

        Http::assertSent(fn ($req) => $req->method() === 'PUT'
            && str_ends_with($req->url(), '/orders/99401')
            && ($req['status'] ?? null) === 'processing');

        $this->assertDatabaseHas('woocommerce_order_links', [
            'store_id' => $storeId,
            'wc_order_id' => 99401,
            'last_pushed_status' => 'processing',
        ]);
    }

    public function test_sqw5_duplicate_service_ranking_protection_and_command_tenant_isolation(): void
    {
        $tenantA = $this->createTenant('SQW5A');
        $tenantB = $this->createTenant('SQW5B');
        $pvaId = $this->anyPvaId();

        $customerA = Customer::create(['name' => 'Dup Client A', 'account_id' => $tenantA['account']->id]);
        $baseTime = now()->subMinutes(10);

        // Cluster for ranking & protection:
        // PENDING created earliest, CANCELLED next, IN_TROUBLE created last — IN_TROUBLE must win priority!
        $pendingOrder = $this->makeOrder($tenantA, $customerA, [
            'order_status_id' => OrderStatus::PENDING,
            'created_at' => $baseTime,
        ]);
        $cancelledOrder = $this->makeOrder($tenantA, $customerA, [
            'order_status_id' => OrderStatus::CANCELLED,
            'created_at' => $baseTime->copy()->addMinute(),
        ]);
        $inTroubleOrder = $this->makeOrder($tenantA, $customerA, [
            'order_status_id' => OrderStatus::IN_TROUBLE,
            'created_at' => $baseTime->copy()->addMinutes(2),
        ]);

        $service = new OrderDuplicateService();
        $result = AccountContext::run($tenantA['account']->id, fn () => $service->getDuplicates($tenantA['account']->id, ['window_hours' => 48]));
        $group = collect($result['groups'])->firstWhere('customer_id', $customerA->id);

        $this->assertNotNull($group);
        $this->assertSame($inTroubleOrder->id, $group['recommended_keep_id']);
        $inTroubleRow = collect($group['orders'])->firstWhere('id', $inTroubleOrder->id);
        $this->assertSame('error', $inTroubleRow['status_color']);
        $this->assertFalse($inTroubleRow['can_delete']);

        // Settled statuses (PAID, DELIVERED, RETURNED) and pickup/shipment-linked PENDING must be blocked from deletion
        $paidOrder = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::PAID, 'created_at' => $baseTime->copy()->addMinutes(3)]);
        $deliveredOrder = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::DELIVERED, 'created_at' => $baseTime->copy()->addMinutes(4)]);
        $returnedOrder = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::RETURNED, 'created_at' => $baseTime->copy()->addMinutes(5)]);

        $existingPickupId = DB::table('pickups')->value('id');
        $existingShipmentId = DB::table('shipments')->value('id');
        $linkedIds = [];
        if ($existingPickupId) {
            $pickupLinked = $this->makeOrder($tenantA, $customerA, [
                'order_status_id' => OrderStatus::PENDING,
                'pickup_id' => $existingPickupId,
                'created_at' => $baseTime->copy()->addMinutes(6),
            ]);
            $linkedIds[] = $pickupLinked->id;
        }
        if ($existingShipmentId) {
            $shipmentLinked = $this->makeOrder($tenantA, $customerA, [
                'order_status_id' => OrderStatus::CANCELLED,
                'shipment_id' => $existingShipmentId,
                'created_at' => $baseTime->copy()->addMinutes(7),
            ]);
            $linkedIds[] = $shipmentLinked->id;
        }

        $protectedIds = array_merge([$paidOrder->id, $deliveredOrder->id, $returnedOrder->id], $linkedIds);
        $deleteBlocked = AccountContext::run($tenantA['account']->id, fn () => $service->bulkDelete($tenantA['account']->id, $protectedIds));
        $this->assertSame(0, $deleteBlocked['deleted_count']);
        $this->assertSame(count($protectedIds), $deleteBlocked['failed_count']);

        // Unlinked CANCELLED order is deletable
        $deleteAllowed = AccountContext::run($tenantA['account']->id, fn () => $service->bulkDelete($tenantA['account']->id, [$cancelledOrder->id]));
        $this->assertSame(1, $deleteAllowed['deleted_count']);
        $this->assertSoftDeleted('orders', ['id' => $cancelledOrder->id]);

        // Artisan command: orders:identify-duplicates --account=... isolates tenants and respects pickup_id guard
        $sharedPhone = '0600887766';
        $phoneModelA = Phone::create(['title' => $sharedPhone, 'account_id' => $tenantA['account']->id]);
        $phoneModelB = Phone::create(['title' => $sharedPhone, 'account_id' => $tenantB['account']->id]);
        $cmdTime = now()->subMinute();

        $custCmdA = Customer::create(['name' => 'Cmd A', 'account_id' => $tenantA['account']->id]);
        $custCmdB = Customer::create(['name' => 'Cmd B', 'account_id' => $tenantB['account']->id]);

        $a1 = $this->makeOrder($tenantA, $custCmdA, ['order_status_id' => OrderStatus::PENDING, 'created_at' => $cmdTime]);
        $a2 = $this->makeOrder($tenantA, $custCmdA, ['order_status_id' => OrderStatus::PENDING, 'created_at' => $cmdTime->copy()->addSeconds(30)]);
        $b1 = $this->makeOrder($tenantB, $custCmdB, ['order_status_id' => OrderStatus::PENDING, 'created_at' => $cmdTime]);
        $b2 = $this->makeOrder($tenantB, $custCmdB, ['order_status_id' => OrderStatus::PENDING, 'created_at' => $cmdTime->copy()->addSeconds(30)]);

        foreach ([$a1, $a2] as $ord) {
            $ord->phones()->attach($phoneModelA->id);
            $this->addLine($ord, (int) $tenantA['accountUser']->id, $pvaId, 100, 1, OrderStatus::PENDING);
        }
        foreach ([$b1, $b2] as $ord) {
            $ord->phones()->attach($phoneModelB->id);
            $this->addLine($ord, (int) $tenantB['accountUser']->id, $pvaId, 100, 1, OrderStatus::PENDING);
        }

        $a3Pickup = null;
        if ($existingPickupId) {
            $a3Pickup = $this->makeOrder($tenantA, $custCmdA, [
                'order_status_id' => OrderStatus::PENDING,
                'pickup_id' => $existingPickupId,
                'created_at' => $cmdTime->copy()->addSeconds(45),
            ]);
            $a3Pickup->phones()->attach($phoneModelA->id);
            $this->addLine($a3Pickup, (int) $tenantA['accountUser']->id, $pvaId, 100, 1, OrderStatus::PENDING);
        }

        $this->artisan('orders:identify-duplicates', [
            '--minutes' => 5,
            '--account' => $tenantA['account']->id,
            '--remove' => true,
            '--no-interaction' => true,
        ])->assertExitCode(0);

        // Tenant A's unlinked duplicate ($a2) deleted; original ($a1) and pickup-linked ($a3Pickup) kept
        $this->assertDatabaseHas('orders', ['id' => $a1->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('orders', ['id' => $a2->id]);
        if ($a3Pickup) {
            $this->assertDatabaseHas('orders', ['id' => $a3Pickup->id, 'deleted_at' => null]);
        }

        // Tenant B's orders completely untouched because --account scoped to Tenant A
        $this->assertDatabaseHas('orders', ['id' => $b1->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('orders', ['id' => $b2->id, 'deleted_at' => null]);
    }

    public function test_sqw6_customer_metrics_cancelled_return_rate_and_vip_risk_gate(): void
    {
        $tenant = $this->createTenant('SQW6');
        $this->actAsTenant($tenant);

        $pvaId = $this->anyPvaId();
        $productId = DB::table('product_variation_attribute')->where('id', $pvaId)->value('product_id');
        DB::table('account_product')->insertOrIgnore([
            'account_id' => $tenant['account']->id,
            'product_id' => $productId,
        ]);
        $auId = (int) $tenant['accountUser']->id;

        // Customer 1: High-value (3 delivered = 3000 LTV) but risky (2 returned => delivery_rate 0.60 < 0.70), + 1 pending + 2 cancelled
        $riskyCustomer = Customer::create(['name' => 'Risky Whale', 'account_id' => $tenant['account']->id]);
        for ($i = 0; $i < 3; $i++) {
            $o = $this->makeOrder($tenant, $riskyCustomer, ['order_status_id' => OrderStatus::DELIVERED]);
            $this->addLine($o, $auId, $pvaId, 1000, 1, OrderStatus::DELIVERED);
        }
        for ($i = 0; $i < 2; $i++) {
            $o = $this->makeOrder($tenant, $riskyCustomer, ['order_status_id' => OrderStatus::RETURNED]);
            $this->addLine($o, $auId, $pvaId, 500, 1, OrderStatus::RETURNED);
        }
        $oPend = $this->makeOrder($tenant, $riskyCustomer, ['order_status_id' => OrderStatus::PENDING]);
        $this->addLine($oPend, $auId, $pvaId, 200, 1, OrderStatus::PENDING);
        for ($i = 0; $i < 2; $i++) {
            $oCanc = $this->makeOrder($tenant, $riskyCustomer, ['order_status_id' => OrderStatus::CANCELLED]);
            $this->addLine($oCanc, $auId, $pvaId, 200, 1, OrderStatus::CANCELLED);
        }

        // Customer 2: Reliable VIP (3 delivered = 3000 LTV, 1 returned => delivery_rate 0.75 >= 0.70, 1 cancelled)
        $vipCustomer = Customer::create(['name' => 'Reliable VIP', 'account_id' => $tenant['account']->id]);
        for ($i = 0; $i < 3; $i++) {
            $o = $this->makeOrder($tenant, $vipCustomer, ['order_status_id' => OrderStatus::DELIVERED]);
            $this->addLine($o, $auId, $pvaId, 1000, 1, OrderStatus::DELIVERED);
        }
        $oRet = $this->makeOrder($tenant, $vipCustomer, ['order_status_id' => OrderStatus::RETURNED]);
        $this->addLine($oRet, $auId, $pvaId, 500, 1, OrderStatus::RETURNED);
        $oCanc2 = $this->makeOrder($tenant, $vipCustomer, ['order_status_id' => OrderStatus::CANCELLED]);
        $this->addLine($oCanc2, $auId, $pvaId, 200, 1, OrderStatus::CANCELLED);

        $metrics = CustomerIdentityService::batchCustomerMetrics([$riskyCustomer->id, $vipCustomer->id]);

        $risky = $metrics[$riskyCustomer->id];
        $this->assertSame(3, $risky['delivered_count']);
        $this->assertSame(2, $risky['returned_count']);
        $this->assertSame(1, $risky['pending_count']);
        $this->assertSame(2, $risky['cancelled_count']);
        $this->assertEquals(0.6, $risky['delivery_rate']);
        // return_rate = 2 / (3 + 2) * 100 = 40.0 (aligned to delivered + returned, not total_orders=8)
        $this->assertEquals(40.0, $risky['return_rate']);
        $this->assertSame('Regular', $risky['tier']);
        $this->assertTrue($risky['is_high_value_risky']);

        $vip = $metrics[$vipCustomer->id];
        $this->assertSame(0, $vip['pending_count']);
        $this->assertSame(1, $vip['cancelled_count']);
        $this->assertEquals(0.75, $vip['delivery_rate']);
        $this->assertEquals(25.0, $vip['return_rate']);
        $this->assertSame('VIP', $vip['tier']);
        $this->assertFalse($vip['is_high_value_risky']);

        // Verify payload forwarding on CustomerController::show
        $showRes = $this->getJson("/api/customers/{$riskyCustomer->id}")->assertOk();
        $this->assertSame(2, $showRes->json('data.cancelled_count'));
        $this->assertTrue($showRes->json('data.is_high_value_risky'));
        $this->assertSame('Regular', $showRes->json('data.tier'));
    }

    public function test_sqw8_review_ownership_tenant_scoping_optional_questions_and_rating_filters(): void
    {
        $tenantA = $this->createTenant('SQW8A');
        $tenantB = $this->createTenant('SQW8B');

        $customerA = Customer::create(['name' => 'Review Client A', 'account_id' => $tenantA['account']->id]);
        $customerB = Customer::create(['name' => 'Review Client B', 'account_id' => $tenantB['account']->id]);

        $orderA = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::DELIVERED]);
        $orderB = $this->makeOrder($tenantB, $customerB, ['order_status_id' => OrderStatus::DELIVERED]);

        // Legacy active question with zero answers and account_id = NULL (Adjustment #1: must remain visible)
        $legacyQId = DB::table('review_questions')->insertGetId([
            'account_id' => null,
            'text' => 'SQW8 Legacy Star Question',
            'type' => 'stars',
            'is_active' => 1,
            'is_required' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Account A optional text question
        $optQAId = DB::table('review_questions')->insertGetId([
            'account_id' => $tenantA['account']->id,
            'text' => 'SQW8 Optional Note A',
            'type' => 'text',
            'is_active' => 1,
            'is_required' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Account B custom question (must NEVER leak to Account A)
        $customQBId = DB::table('review_questions')->insertGetId([
            'account_id' => $tenantB['account']->id,
            'text' => 'SQW8 Private Question B',
            'type' => 'stars',
            'is_active' => 1,
            'is_required' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actAsTenant($tenantA);

        // 1. Foreign-account order rejected with 403 by ReviewController ownership guard
        $controller = new ReviewController();
        $foreignIndexResp = $controller->index($orderB);
        $this->assertSame(403, $foreignIndexResp->getStatusCode());

        $foreignStoreResp = $controller->store(Request::create("/api/orders/{$orderB->id}/reviews", 'POST', ['answers' => []]), $orderB);
        $this->assertSame(403, $foreignStoreResp->getStatusCode());

        // At HTTP layer, foreign order is also blocked (403 or 404 via AccountScope)
        $httpForeign = $this->getJson("/api/orders/{$orderB->id}/reviews/questions");
        $this->assertContains($httpForeign->status(), [403, 404]);

        // 2. ReviewController::index scopes to Account A + legacy NULL, excluding Account B
        $questionsRes = $this->getJson("/api/orders/{$orderA->id}/reviews/questions")->assertOk();
        $returnedIds = collect($questionsRes->json('data'))->pluck('id')->all();
        $this->assertContains($legacyQId, $returnedIds);
        $this->assertContains($optQAId, $returnedIds);
        $this->assertNotContains($customQBId, $returnedIds);

        // ReviewQuestionController CRUD isolation
        $this->getJson('/api/review-questions')->assertOk();
        $qListIds = collect($this->getJson('/api/review-questions')->json('data'))->pluck('id')->all();
        $this->assertContains($legacyQId, $qListIds);
        $this->assertContains($optQAId, $qListIds);
        $this->assertNotContains($customQBId, $qListIds);

        $this->getJson("/api/review-questions/{$customQBId}")->assertStatus(404);
        $this->getJson("/api/review-questions/{$legacyQId}")->assertOk()->assertJsonPath('data.id', $legacyQId);
        $this->getJson("/api/review-questions/{$optQAId}")->assertOk()->assertJsonPath('data.id', $optQAId);
        $this->putJson("/api/review-questions/{$optQAId}", [
            'text' => 'SQW8 Optional Note A Updated', 'type' => 'text', 'is_active' => true, 'is_required' => false,
        ])->assertOk()->assertJsonPath('data.is_required', false);
        $this->putJson("/api/review-questions/{$customQBId}", [
            'text' => 'Hijack', 'type' => 'stars', 'is_active' => true,
        ])->assertStatus(403);
        $this->deleteJson("/api/review-questions/{$customQBId}")->assertStatus(403);
        $this->deleteJson("/api/review-questions/{$legacyQId}")->assertStatus(403);

        // 3. ReviewController::store honors is_required = false (optional question omitted) and ignores foreign question IDs
        // Build answers for all active required questions visible to Account A (in case DB already has other legacy NULL active required questions)
        $requiredAnswers = [];
        foreach ($questionsRes->json('data') as $q) {
            if (($q['is_required'] ?? true) === true) {
                $requiredAnswers[$q['id']] = $q['type'] === 'stars' ? '5' : 'ok';
            }
        }
        // Explicitly omit $optQAId (optional) and try injecting $customQBId (foreign)
        $requiredAnswers[$customQBId] = '1';

        $storeRes = $this->postJson("/api/orders/{$orderA->id}/reviews", [
            'answers' => $requiredAnswers,
        ])->assertStatus(201);

        $reviewId = $storeRes->json('review_id');
        $this->assertDatabaseHas('review_answers', [
            'review_id' => $reviewId,
            'review_question_id' => $legacyQId,
            'answer_value' => '5',
        ]);
        $this->assertDatabaseMissing('review_answers', [
            'review_id' => $reviewId,
            'review_question_id' => $optQAId,
        ]);
        $this->assertDatabaseMissing('review_answers', [
            'review_id' => $reviewId,
            'review_question_id' => $customQBId,
        ]);

        // 4. OrderListFilters rating & max_rating filter reviewed orders accurately
        $orderLow = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::DELIVERED]);
        $reviewLow = Review::create(['order_id' => $orderLow->id, 'user_id' => $tenantA['user']->id]);
        ReviewAnswer::create(['review_id' => $reviewLow->id, 'review_question_id' => $legacyQId, 'answer_value' => '2']);

        $orderMid = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::DELIVERED]);
        $reviewMid = Review::create(['order_id' => $orderMid->id, 'user_id' => $tenantA['user']->id]);
        ReviewAnswer::create(['review_id' => $reviewMid->id, 'review_question_id' => $legacyQId, 'answer_value' => '3']);

        $orderUnreviewed = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::DELIVERED]);

        $rating5Ids = OrderListFilters::query(['rating' => 5])->pluck('id')->all();
        $this->assertContains($orderA->id, $rating5Ids);
        $this->assertNotContains($orderLow->id, $rating5Ids);
        $this->assertNotContains($orderMid->id, $rating5Ids);
        $this->assertNotContains($orderUnreviewed->id, $rating5Ids);

        $maxRating2Ids = OrderListFilters::query(['max_rating' => 2])->pluck('id')->all();
        $this->assertContains($orderLow->id, $maxRating2Ids);
        $this->assertNotContains($orderA->id, $maxRating2Ids);
        $this->assertNotContains($orderMid->id, $maxRating2Ids);
        $this->assertNotContains($orderUnreviewed->id, $maxRating2Ids);
    }
}

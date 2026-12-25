<?php

namespace Tests\Feature;

use App\Jobs\SyncOrderConfirmationJob;
use App\Models\Account;
use App\Models\AccountCarrier;
use App\Models\AccountCarrierCity;
use App\Models\AccountUser;
use App\Models\AfraCity;
use App\Models\AfraCityChange;
use App\Models\AfraOrderOperation;
use App\Models\AfraStatusMapping;
use App\Models\AfraSyncRun;
use App\Models\City;
use App\Models\Comment;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\OrderSyncSetting;
use App\Models\Permission;
use App\Models\Pickup;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Services\AfraOperationsService;
use App\Services\AfraShippingClient;
use App\Services\AfraShippingService;
use App\Services\StockMovementService;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * End-to-end verification for Logistics Batch 2 (L-CW-3 through L-CW-7):
 * - L-CW-3: Afra sync scope (IN_TROUBLE + direct-sent CONFIRMED/IN_PREPARATION,
 *           no bare shipping_code match, terminal 7/10/11 guard, AfraOperationsService scope,
 *           failed auto-sync queue endpoints & bulk retry dispatch to order-sync).
 * - L-CW-4: Pickup lookup-order, preflight validation (city/contact/net stock),
 *           strict PATCH status transitions (0->1, 1->2, reject invalid with 422, 404 ownership).
 * - L-CW-5: Status-filtered shipment candidates (type 1 & type 2 + include_in_delivery),
 *           edit() preserving attached orders, generic lookup-return, PDF upload/download
 *           with ownership & validation, ReturnController PDF account scoping & null-safety.
 * - L-CW-6: Paginated unlimited logistics exceptions, UTF-8 BOM streaming CSV with formula-injection
 *           escaping, billing order breakdown & dispute CSV, carrier tariff upsert + RBAC + cache bust.
 * - L-CW-7: Afra status mapping failure_category & attempt_count persistence & sync recording,
 *           overview SQL-only afra_alerts counts.
 */
class LogisticsBatch2Test extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';

    private User $user;
    private AccountUser $accountUser;
    private int $accountId;
    private int $warehouseId;
    private int $carrierId;
    private int $afraCarrierId;
    private int $brandSourceId;
    private int $cityId;
    private int $pvaId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'http://localhost',
            'services.afra.base_url' => 'https://afradelivery.com/api/seller',
            'services.afra.ca_bundle' => null,
            'services.afra.token_ttl' => 3000,
        ]);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';
        AccountContext::flush();

        $user = User::where('email', self::EMAIL)->first();
        if (!$user || !($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }

        $this->user = $user;
        $this->accountUser = $accountUser;
        $this->accountId = (int) $accountUser->account_id;
        $this->afraCarrierId = AfraShippingClient::carrierId();

        $warehouse = DB::table('warehouses')
            ->where('account_id', $this->accountId)
            ->where('warehouse_type_id', 1)
            ->whereNull('deleted_at')
            ->value('id')
            ?? DB::table('warehouses')
                ->where('account_id', $this->accountId)
                ->whereNull('deleted_at')
                ->value('id');

        if (!$warehouse) {
            $warehouse = Warehouse::create([
                'code' => 'WH-LB2-' . uniqid(),
                'title' => 'Test Main Warehouse LB2',
                'statut' => 1,
                'warehouse_type_id' => 1,
                'account_id' => $this->accountId,
            ])->id;
        }

        $carrier = DB::table('carriers')
            ->where('id', '!=', $this->afraCarrierId)
            ->whereNull('deleted_at')
            ->value('id')
            ?? DB::table('carriers')->whereNull('deleted_at')->value('id');

        $brandSource = DB::table('brand_source as bs')
            ->join('sources as s', 's.id', '=', 'bs.source_id')
            ->where('bs.account_id', $this->accountId)
            ->value('bs.id');

        $city = DB::table('cities')->whereNull('deleted_at')->value('id');

        $pva = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->where('au.account_id', $this->accountId)
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->select('pva.id')
            ->first();

        if (!$warehouse || !$carrier || !$brandSource || !$city || !$pva) {
            $this->markTestSkipped('Missing fixture data for LogisticsBatch2Test.');
        }

        $this->warehouseId = (int) $warehouse;
        $this->carrierId = (int) $carrier;
        $this->brandSourceId = (int) $brandSource;
        $this->cityId = (int) $city;
        $this->pvaId = (int) $pva->id;

        Passport::actingAs($this->user, [], 'api');
    }

    private function createTestOrder(
        array $overrides = [],
        int $qty = 2,
        float $price = 100.0,
        bool $withPhone = true,
        bool $withAddress = true,
        ?string $customerName = null
    ): Order {
        $cityId = (int) ($overrides['city_id'] ?? $this->cityId);

        $customer = Customer::create([
            'account_id' => (int) ($overrides['account_id'] ?? $this->accountId),
            'name' => $customerName ?? ('LB2 Customer ' . uniqid()),
            'customer_type_id' => 1,
            'is_blacklisted' => false,
        ]);

        if ($withPhone) {
            $phoneId = DB::table('phones')->insertGetId([
                'account_id' => $customer->account_id,
                'title' => '0612345678',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('phoneables')->insert([
                'phone_id' => $phoneId,
                'phoneable_id' => $customer->id,
                'phoneable_type' => Customer::class,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($withAddress) {
            $addressId = DB::table('addresses')->insertGetId([
                'account_id' => $customer->account_id,
                'city_id' => $cityId,
                'title' => '12 Rue Verification',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('addressables')->insert([
                'address_id' => $addressId,
                'addressable_id' => $customer->id,
                'addressable_type' => Customer::class,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $order = Order::create(array_merge([
            'code' => 'LB2-' . strtoupper(substr(uniqid(), -6)),
            'account_id' => $this->accountId,
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouseId,
            'brand_source_id' => $this->brandSourceId,
            'city_id' => $cityId,
            'payment_type_id' => 1,
            'payment_method_id' => 1,
            'order_status_id' => OrderStatus::CONFIRMED,
            'type' => 'sale',
            'discount' => 0,
            'carrier_price' => 30,
            'real_carrier_price' => 25,
            'shipping_code' => null,
        ], $overrides));

        OrderPva::create([
            'order_id' => $order->id,
            'product_variation_attribute_id' => $this->pvaId,
            'quantity' => $qty,
            'damaged_quantity' => 0,
            'price' => $price,
            'realprice' => $price,
            'order_status_id' => (int) $order->order_status_id,
            'account_user_id' => $this->accountUser->id,
        ]);

        return $order->fresh();
    }

    private function ensureAfraReady(): void
    {
        Cache::forget("afra.token.{$this->accountId}");
        Cache::forget('afra_get-available-status');
        Cache::forget('afra_get-cities');

        AccountCarrier::updateOrCreate(
            ['account_id' => $this->accountId, 'carrier_id' => $this->afraCarrierId],
            [
                'username' => 'afra-lb2@example.com',
                'password' => Crypt::encryptString('secret-pass'),
                'statut' => 1,
                'deleted_at' => null,
            ]
        );

        DB::table('default_carriers')->updateOrInsert(
            ['carrier_id' => $this->afraCarrierId, 'city_id' => $this->cityId],
            [
                'city_id_carrier' => 101,
                'price' => 35,
                'return' => 15,
                'statut' => 1,
                'deleted_at' => null,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    private function createForeignAccountUser(): AccountUser
    {
        $foreignAccount = Account::create([
            'name' => 'Foreign Account ' . uniqid(),
            'code' => 'FA-' . strtoupper(substr(uniqid(), -5)),
            'statut' => 1,
        ]);

        $foreignUser = User::create([
            'name' => 'foreign-' . uniqid(),
            'firstname' => 'Foreign',
            'lastname' => 'Owner',
            'email' => 'foreign-' . uniqid() . '@example.test',
            'password' => bcrypt('password123'),
            'statut' => 1,
        ]);

        return AccountUser::create([
            'account_id' => $foreignAccount->id,
            'user_id' => $foreignUser->id,
            'statut' => 1,
        ]);
    }

    private function ensureCommentForStatus(int $targetStatusId, string $title): Comment
    {
        $parent = Comment::whereNull('comment_id')
            ->where('current_statut', $targetStatusId)
            ->where('statut', '!=', 0)
            ->whereNull('deleted_at')
            ->first();

        if (!$parent) {
            $parent = Comment::create([
                'title' => 'Parent ' . $title,
                'statut' => 1,
                'current_statut' => $targetStatusId,
                'comment_id' => null,
            ]);
        }

        return Comment::create([
            'account_id' => $this->accountId,
            'comment_id' => $parent->id,
            'title' => $title,
            'statut' => 1,
            'new_statut' => $targetStatusId,
        ]);
    }

    // ------------------------------------------------------------------
    // L-CW-3: Afra Sync Scope & Failed Auto-Sync Queue
    // ------------------------------------------------------------------

    public function test_lcw3_afra_sync_scope_updates_in_trouble_and_direct_sent_skips_manual_and_terminal(): void
    {
        $this->ensureAfraReady();

        $deliveredComment = $this->ensureCommentForStatus(OrderStatus::DELIVERED, 'LB2 Livré');
        $troubleComment = $this->ensureCommentForStatus(OrderStatus::IN_TROUBLE, 'LB2 Injoignable 2 fois');

        AfraStatusMapping::updateOrCreate(
            ['account_id' => $this->accountId, 'afra_status_id' => 901],
            ['comment_id' => $deliveredComment->id, 'is_return' => false, 'failure_category' => null, 'attempt_count' => null]
        );
        AfraStatusMapping::updateOrCreate(
            ['account_id' => $this->accountId, 'afra_status_id' => 902],
            ['comment_id' => $troubleComment->id, 'is_return' => false, 'failure_category' => 'unreachable', 'attempt_count' => 2]
        );

        $afraPickup = Pickup::create([
            'code' => 'PK-AFRA-LB2-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->afraCarrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        // 1. IN_TROUBLE (9) order in Afra pickup -> should update to DELIVERED (7)
        $troubleOrder = $this->createTestOrder([
            'pickup_id' => $afraPickup->id,
            'order_status_id' => OrderStatus::IN_TROUBLE,
            'shipping_code' => 'AFRA-TRB-' . uniqid(),
        ]);

        // 2. Direct-sent CONFIRMED (4) order (no pickup_id, has afraOperation) -> should update
        $directConfirmed = $this->createTestOrder([
            'pickup_id' => null,
            'order_status_id' => OrderStatus::CONFIRMED,
            'shipping_code' => 'AFRA-DC4-' . uniqid(),
        ]);
        AfraOrderOperation::create(['order_id' => $directConfirmed->id, 'create_state' => 'sent']);

        // 3. Direct-sent IN_PREPARATION (5) order (no pickup_id, has afraOperation) -> should update
        $directPrep = $this->createTestOrder([
            'pickup_id' => null,
            'order_status_id' => OrderStatus::IN_PREPARATION,
            'shipping_code' => 'AFRA-DP5-' . uniqid(),
        ]);
        AfraOrderOperation::create(['order_id' => $directPrep->id, 'create_state' => 'sent']);

        // 4. Non-Afra manual order with bare shipping_code (no pickup, no afraOperation) -> MUST NOT BE TOUCHED
        $manualBareOrder = $this->createTestOrder([
            'pickup_id' => null,
            'order_status_id' => OrderStatus::CONFIRMED,
            'shipping_code' => 'MANUAL-BARE-' . uniqid(),
        ]);

        // 5. Terminal orders (7, 10, 11) in Afra pickup -> MUST NEVER BE OVERWRITTEN
        $terminalDelivered = $this->createTestOrder([
            'pickup_id' => $afraPickup->id,
            'order_status_id' => OrderStatus::DELIVERED,
            'shipping_code' => 'AFRA-TERM7-' . uniqid(),
        ]);
        $terminalPaid = $this->createTestOrder([
            'pickup_id' => $afraPickup->id,
            'order_status_id' => OrderStatus::PAID,
            'shipping_code' => 'AFRA-TERM10-' . uniqid(),
        ]);
        $terminalReturned = $this->createTestOrder([
            'pickup_id' => $afraPickup->id,
            'order_status_id' => OrderStatus::RETURNED,
            'shipping_code' => 'AFRA-TERM11-' . uniqid(),
        ]);

        Http::fake(function ($request) use (
            $troubleOrder,
            $directConfirmed,
            $directPrep,
            $manualBareOrder,
            $terminalDelivered,
            $terminalPaid,
            $terminalReturned
        ) {
            if (str_ends_with($request->url(), '/login')) {
                return Http::response(['access_token' => 'afra-lb2-token']);
            }
            if (str_contains($request->url(), 'get-available-status')) {
                return Http::response([
                    ['id' => 901, 'fr_name' => 'Livré'],
                    ['id' => 902, 'fr_name' => 'Injoignable 2 fois'],
                ]);
            }
            if (str_contains($request->url(), 'get-orders')) {
                return Http::response([
                    'orders' => [
                        ['number' => $troubleOrder->shipping_code, 'status' => 'Livré', 'client' => 'A'],
                        ['number' => $directConfirmed->shipping_code, 'status' => 'Injoignable 2 fois', 'client' => 'B'],
                        ['number' => $directPrep->shipping_code, 'status' => 'Livré', 'client' => 'C'],
                        ['number' => $manualBareOrder->shipping_code, 'status' => 'Livré', 'client' => 'D'],
                        ['number' => $terminalDelivered->shipping_code, 'status' => 'Injoignable 2 fois', 'client' => 'E'],
                        ['number' => $terminalPaid->shipping_code, 'status' => 'Injoignable 2 fois', 'client' => 'F'],
                        ['number' => $terminalReturned->shipping_code, 'status' => 'Injoignable 2 fois', 'client' => 'G'],
                    ],
                    'pagination' => ['last_page' => 1],
                ]);
            }

            return Http::response([]);
        });

        $run = AfraSyncRun::create([
            'account_id' => $this->accountId,
            'account_user_id' => $this->accountUser->id,
            'kind' => 'statuses',
            'status' => 'running',
        ]);

        app(AfraShippingService::class)->syncStatuses($run);

        $this->assertSame(OrderStatus::DELIVERED, (int) $troubleOrder->fresh()->order_status_id);
        $this->assertSame(OrderStatus::IN_TROUBLE, (int) $directConfirmed->fresh()->order_status_id);
        $this->assertSame(OrderStatus::DELIVERED, (int) $directPrep->fresh()->order_status_id);

        // Manual order with bare shipping_code untouched
        $this->assertSame(OrderStatus::CONFIRMED, (int) $manualBareOrder->fresh()->order_status_id);
        $this->assertNull(AfraOrderOperation::where('order_id', $manualBareOrder->id)->first());

        // Terminal orders untouched
        $this->assertSame(OrderStatus::DELIVERED, (int) $terminalDelivered->fresh()->order_status_id);
        $this->assertSame(OrderStatus::PAID, (int) $terminalPaid->fresh()->order_status_id);
        $this->assertSame(OrderStatus::RETURNED, (int) $terminalReturned->fresh()->order_status_id);

        // AfraOperationsService::afraOrders() includes direct-sent Afra orders
        $lookupDirect = app(AfraOperationsService::class)->lookupReturn($this->accountId, $directConfirmed->shipping_code);
        $this->assertTrue($lookupDirect['found']);
        $this->assertSame((int) $directConfirmed->id, (int) $lookupDirect['order']['id']);

        // And excludes manual bare-code orders
        $lookupManual = app(AfraOperationsService::class)->lookupReturn($this->accountId, $manualBareOrder->shipping_code);
        $this->assertFalse($lookupManual['found']);
    }

    public function test_lcw3_failed_auto_sync_queue_list_single_retry_and_bulk_retry_dispatch(): void
    {
        $this->ensureAfraReady();

        $searchTag = 'FAILTAG' . strtoupper(substr(uniqid(), -4));
        $failedOrder1 = $this->createTestOrder([
            'code' => 'ORD-' . $searchTag . '-1',
            'order_status_id' => OrderStatus::CONFIRMED,
            'shipping_code' => null,
        ]);
        $failedOrder2 = $this->createTestOrder([
            'code' => 'ORD-' . $searchTag . '-2',
            'order_status_id' => OrderStatus::CONFIRMED,
            'shipping_code' => null,
        ]);
        $alreadyCoded = $this->createTestOrder([
            'code' => 'ORD-' . $searchTag . '-3',
            'order_status_id' => OrderStatus::CONFIRMED,
            'shipping_code' => 'AFRA-ALREADY-1',
        ]);

        AfraOrderOperation::create([
            'order_id' => $failedOrder1->id,
            'create_state' => 'failed',
            'last_error' => 'Timeout upstream ' . $searchTag,
        ]);
        AfraOrderOperation::create([
            'order_id' => $failedOrder2->id,
            'create_state' => 'uncertain',
            'last_error' => 'Connection reset ' . $searchTag,
        ]);
        AfraOrderOperation::create([
            'order_id' => $alreadyCoded->id,
            'create_state' => 'failed',
            'last_error' => 'Stale error ' . $searchTag,
        ]);

        // GET api/order-sync-settings/failures
        $listRes = $this->getJson('/api/order-sync-settings/failures?search=' . $searchTag . '&per_page=10')
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.pagination.total', 2);

        $returnedIds = collect($listRes->json('data.items'))->pluck('order_id')->all();
        $this->assertContains((int) $failedOrder1->id, $returnedIds);
        $this->assertContains((int) $failedOrder2->id, $returnedIds);
        $this->assertNotContains((int) $alreadyCoded->id, $returnedIds);

        // POST api/order-sync-settings/failures/{orderId}/retry
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/login')) {
                return Http::response(['access_token' => 'afra-retry-token']);
            }
            if (str_ends_with($request->url(), '/create-order')) {
                return Http::response([
                    'status' => 'success',
                    'order_number' => 'AFRA-RETRIED-100',
                ]);
            }

            return Http::response(['orders' => [], 'pagination' => ['last_page' => 1]]);
        });

        $this->postJson("/api/order-sync-settings/failures/{$failedOrder1->id}/retry")
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.success', true)
            ->assertJsonPath('data.shipping_code', 'AFRA-RETRIED-100');

        $this->assertSame('AFRA-RETRIED-100', $failedOrder1->fresh()->shipping_code);
        $setting = OrderSyncSetting::where('account_id', $this->accountId)->first();
        $this->assertSame('success', $setting->last_status);

        // POST api/order-sync-settings/failures/retry-bulk dispatches onto order-sync queue
        Queue::fake();

        $bulkRes = $this->postJson('/api/order-sync-settings/failures/retry-bulk', [
            'order_ids' => [$failedOrder2->id, $alreadyCoded->id],
        ])
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.queued', 1)
            ->assertJsonPath('data.skipped', 1);

        Queue::assertPushedOn('order-sync', SyncOrderConfirmationJob::class, function (SyncOrderConfirmationJob $job) use ($failedOrder2) {
            return (int) $job->orderId === (int) $failedOrder2->id
                && (int) $job->accountId === $this->accountId;
        });
    }

    // ------------------------------------------------------------------
    // L-CW-4: Pickup Lookup, Preflight & Status Transitions
    // ------------------------------------------------------------------

    public function test_lcw4_pickup_lookup_preflight_and_status_transitions(): void
    {
        $this->ensureAfraReady();

        $unmappedCity = City::create(['title' => 'Unmapped City ' . uniqid(), 'statut' => 1]);
        $normalWarehouseId = app(StockMovementService::class)
            ->resolveOperationalWarehouseId($this->warehouseId, $this->accountId, 1);

        WarehousePva::updateOrCreate(
            ['warehouse_id' => $normalWarehouseId, 'product_variation_attribute_id' => $this->pvaId],
            ['quantity' => 1]
        );

        // Order with unmapped Afra city, missing phone & address, and qty=5 (> stock=1)
        $badOrder = $this->createTestOrder([
            'order_status_id' => OrderStatus::CONFIRMED,
            'city_id' => $unmappedCity->id,
            'pickup_id' => null,
        ], qty: 5, withPhone: false, withAddress: false);

        // 1. GET api/pickups/lookup-order returns found=true + all 4 warnings
        $lookup = $this->getJson('/api/pickups/lookup-order?' . http_build_query([
            'code' => $badOrder->code,
            'warehouse_id' => $this->warehouseId,
            'carrier_id' => $this->afraCarrierId,
        ]))
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.found', true);

        $warnings = $lookup->json('data.warnings');
        $this->assertContains('missing_phone', $warnings);
        $this->assertContains('missing_address', $warnings);
        $this->assertContains('unmapped_city', $warnings);
        $this->assertContains('out_of_stock', $warnings);

        // 2. POST api/pickups/preflight flags unmapped Afra city, incomplete contact, and OOS
        $preflight = $this->postJson('/api/pickups/preflight', [
            'carrier_id' => $this->afraCarrierId,
            'warehouse_id' => $this->warehouseId,
            'order_ids' => [$badOrder->id],
        ])
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.ok', false)
            ->assertJsonPath('data.is_afra', true)
            ->assertJsonPath('data.summary.unmapped_city_count', 1)
            ->assertJsonPath('data.summary.incomplete_contact_count', 1)
            ->assertJsonPath('data.summary.out_of_stock_count', 1);

        $this->assertSame((int) $badOrder->id, (int) $preflight->json('data.issues.unmapped_cities.0.order_id'));
        $this->assertEqualsCanonicalizing(['phone', 'address'], $preflight->json('data.issues.incomplete_contacts.0.missing'));
        $this->assertSame(4, (int) $preflight->json('data.issues.out_of_stock.0.deficit'));

        // 3. PATCH api/pickups/{id}/status: strict 0->1 and 1->2, reject invalid with 422, enforce ownership 404
        $pickup = Pickup::create([
            'code' => 'PK-ST-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 0,
        ]);

        // Reject 0 -> 2
        $this->patchJson("/api/pickups/{$pickup->id}/status", ['statut' => 2])
            ->assertStatus(422);

        // Allow 0 -> 1
        $this->patchJson("/api/pickups/{$pickup->id}/status", ['statut' => 1])
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.statut', 1);

        // Reject 1 -> 0
        $this->patchJson("/api/pickups/{$pickup->id}/status", ['statut' => 0])
            ->assertStatus(422);

        // Allow 1 -> 2
        $this->patchJson("/api/pickups/{$pickup->id}/status", ['statut' => 2])
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.statut', 2);

        // Reject 2 -> 1
        $this->patchJson("/api/pickups/{$pickup->id}/status", ['statut' => 1])
            ->assertStatus(422);

        // Foreign pickup returns 404
        $foreignAccountUser = $this->createForeignAccountUser();
        $foreignPickup = Pickup::create([
            'code' => 'PK-FOR-' . uniqid(),
            'account_user_id' => $foreignAccountUser->id,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 0,
        ]);

        $this->patchJson("/api/pickups/{$foreignPickup->id}/status", ['statut' => 1])
            ->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // L-CW-5: Shipments Candidate Filtering, Lookup Return, PDF Upload & Return Scoping
    // ------------------------------------------------------------------

    public function test_lcw5_shipment_candidates_edit_attached_lookup_return_document_and_return_pdf_scoping(): void
    {
        Storage::fake('public');

        $pickup = Pickup::create([
            'code' => 'PK-SHP-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        $ordInDelivery = $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::IN_DELIVERY]);
        $ordDelivered = $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::DELIVERED]);
        $ordInTrouble = $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::IN_TROUBLE]);
        $ordReturned = $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::RETURNED]);
        $ordPaid = $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::PAID]);

        $ids = implode(',', [$ordInDelivery->id, $ordDelivered->id, $ordInTrouble->id, $ordReturned->id, $ordPaid->id]);

        // 1. GET api/shipments/create type=1 -> only DELIVERED (7)
        $type1Res = $this->getJson('/api/shipments/create?' . http_build_query([
            'orders' => ['inactive' => [
                'carrier' => $this->carrierId,
                'shipment_type_id' => 1,
                'order_ids' => $ids,
                'pagination' => ['per_page' => 20, 'current_page' => 0],
            ]],
        ]))->assertOk();

        $type1Ids = collect($type1Res->json('data.orders.inactive.data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$ordDelivered->id], $type1Ids);

        // 2. GET api/shipments/create type=2 default -> [9, 11]
        $type2DefaultRes = $this->getJson('/api/shipments/create?' . http_build_query([
            'orders' => ['inactive' => [
                'carrier' => $this->carrierId,
                'shipment_type_id' => 2,
                'order_ids' => $ids,
                'pagination' => ['per_page' => 20, 'current_page' => 0],
            ]],
        ]))->assertOk();

        $type2DefaultIds = collect($type2DefaultRes->json('data.orders.inactive.data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$ordInTrouble->id, $ordReturned->id], $type2DefaultIds);

        // 3. GET api/shipments/create type=2 with include_in_delivery=1 -> [6, 9, 11]
        $type2IncRes = $this->getJson('/api/shipments/create?' . http_build_query([
            'orders' => ['inactive' => [
                'carrier' => $this->carrierId,
                'shipment_type_id' => 2,
                'include_in_delivery' => 1,
                'order_ids' => $ids,
                'pagination' => ['per_page' => 20, 'current_page' => 0],
            ]],
        ]))->assertOk();

        $type2IncIds = collect($type2IncRes->json('data.orders.inactive.data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$ordInDelivery->id, $ordInTrouble->id, $ordReturned->id], $type2IncIds);

        // 4. GET api/shipments/{id}/edit ALWAYS keeps already-attached orders visible regardless of status
        $parentShipment = Shipment::create([
            'code' => 'FR-LB2-' . uniqid(),
            'title' => 'Return Slip Test',
            'warehouse_id' => $this->warehouseId,
            'carrier_id' => $this->carrierId,
            'statut' => 1,
            'account_user_id' => $this->accountUser->id,
            'shipment_type_id' => 2,
        ]);
        $childShipment = Shipment::create([
            'code' => $parentShipment->code . 'FR',
            'warehouse_id' => $this->warehouseId,
            'carrier_id' => $this->carrierId,
            'statut' => 1,
            'account_user_id' => $this->accountUser->id,
            'shipment_type_id' => 2,
            'shipment_id' => $parentShipment->id,
            'is_return' => 1,
        ]);
        // Attach an order whose status is DELIVERED (7) — outside type=2 candidate filter — to verify edit keeps it visible
        $attachedOrder = $this->createTestOrder([
            'pickup_id' => $pickup->id,
            'order_status_id' => OrderStatus::DELIVERED,
            'shipment_id' => $childShipment->id,
        ]);

        $editRes = $this->getJson("/api/shipments/{$parentShipment->id}/edit?" . http_build_query([
            'shipmentInfo' => 1,
            'orders' => [
                'active' => ['pagination' => ['per_page' => 20, 'current_page' => 0]],
                'inactive' => [
                    'carrier' => $this->carrierId,
                    'order_ids' => $ids,
                    'pagination' => ['per_page' => 20, 'current_page' => 0],
                ],
            ],
        ]))->assertOk();

        $infoOrderIds = collect($editRes->json('data.shipmentInfo.data.orders'))->pluck('id')->all();
        $activeOrderIds = collect($editRes->json('data.orders.active.data'))->pluck('id')->all();
        $inactiveOrderIds = collect($editRes->json('data.orders.inactive.data'))->pluck('id')->all();

        $this->assertContains($attachedOrder->id, $infoOrderIds);
        $this->assertContains($attachedOrder->id, $activeOrderIds);
        $this->assertEqualsCanonicalizing([$ordInTrouble->id, $ordReturned->id], $inactiveOrderIds);

        // 5. GET api/shipments/lookup-return: warns on IN_DELIVERY (6), rejects settled (7/10/attached)
        $lookupInDelivery = $this->getJson('/api/shipments/lookup-return?' . http_build_query([
            'carrier_id' => $this->carrierId,
            'code' => $ordInDelivery->code,
        ]))
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.is_in_delivery', true);
        $this->assertNotEmpty($lookupInDelivery->json('data.warning'));

        $this->getJson('/api/shipments/lookup-return?' . http_build_query([
            'carrier_id' => $this->carrierId,
            'code' => $ordPaid->code,
        ]))
            ->assertOk()
            ->assertJsonPath('data.found', false);

        $this->getJson('/api/shipments/lookup-return?' . http_build_query([
            'carrier_id' => $this->carrierId,
            'code' => $ordDelivered->code,
        ]))
            ->assertOk()
            ->assertJsonPath('data.found', false);

        // 6. POST api/shipments/{id}/document: validation (non-PDF / >10MB), upload & GET stream, ownership 404
        $badFile = UploadedFile::fake()->create('notes.txt', 10, 'text/plain');
        $this->post("/api/shipments/{$parentShipment->id}/document", ['file' => $badFile], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $oversizedPdf = UploadedFile::fake()->create('huge.pdf', 11000, 'application/pdf');
        $this->post("/api/shipments/{$parentShipment->id}/document", ['file' => $oversizedPdf], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $validPdf = UploadedFile::fake()->createWithContent('slip.pdf', "%PDF-1.4\n%Test PDF content\n");
        $uploadRes = $this->post("/api/shipments/{$parentShipment->id}/document", ['file' => $validPdf], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.has_document', true);

        $storedPath = $uploadRes->json('data.document_path');
        Storage::disk('public')->assertExists($storedPath);

        $downloadRes = $this->get("/api/shipments/{$parentShipment->id}/document")
            ->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $downloadRes->headers->get('Content-Type'));

        // Foreign shipment: document upload/download + ReturnController generatePdf & inventoryPdf all return 404
        $foreignAccountUser = $this->createForeignAccountUser();
        $foreignShipment = Shipment::create([
            'code' => 'FR-FOR-' . uniqid(),
            'title' => 'Foreign Return Slip',
            'warehouse_id' => $this->warehouseId,
            'carrier_id' => $this->carrierId,
            'statut' => 1,
            'account_user_id' => $foreignAccountUser->id,
            'shipment_type_id' => 2,
        ]);

        $this->post("/api/shipments/{$foreignShipment->id}/document", ['file' => $validPdf], ['Accept' => 'application/json'])
            ->assertStatus(404);
        $this->get("/api/shipments/{$foreignShipment->id}/document")
            ->assertStatus(404);
        $this->getJson("/api/returns/print/{$foreignShipment->id}")
            ->assertStatus(404);
        $this->getJson("/api/returns/inventory/{$foreignShipment->id}")
            ->assertStatus(404);

        // Own shipment with no movement/inventory snapshot returns clean 404 instead of 500
        $this->getJson("/api/returns/inventory/{$parentShipment->id}")
            ->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // L-CW-6: Paginated Exceptions, CSV Formula-Injection Escaping, Billing & Tariffs
    // ------------------------------------------------------------------

    public function test_lcw6_exceptions_pagination_csv_escaping_billing_orders_dispute_export_and_tariff_upsert(): void
    {
        $uniquePrefix = 'LB2EXC' . strtoupper(substr(uniqid(), -4));
        $pickup = Pickup::create([
            'code' => 'PK-' . $uniquePrefix,
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        // Create 12 stuck orders (per_page minimum is 10 -> yields 2 pages)
        $stuckIds = [];
        for ($i = 1; $i <= 12; $i++) {
            $customerName = match ($i) {
                1 => '=CMD|"/C calc"!A0',
                2 => '+SUM(A1:A2)',
                3 => '-2+3',
                4 => '@HYPERLINK("http://evil")',
                default => "Safe Customer {$uniquePrefix} #{$i}",
            };
            $ord = $this->createTestOrder([
                'code' => sprintf('%s-%02d', $uniquePrefix, $i),
                'pickup_id' => $pickup->id,
                'order_status_id' => OrderStatus::IN_DELIVERY,
                'shipping_code' => 'TRK-' . $uniquePrefix . '-' . $i,
                'real_carrier_price' => 20 + $i,
                'created_at' => now()->subDays(10 + $i),
                'updated_at' => now()->subDays(10 + $i),
            ], qty: 1, price: 100 * $i, customerName: $customerName);
            $stuckIds[] = $ord->id;
        }

        // 1. Paginated exceptions with search, sort_by=amount, per_page=10 (page 1 & page 2)
        $page1 = $this->getJson('/api/overviews/logistics/exceptions?' . http_build_query([
            'tab' => 'stuck',
            'stuck_days' => 5,
            'search' => $uniquePrefix,
            'sort_by' => 'amount',
            'sort_dir' => 'desc',
            'per_page' => 10,
            'page' => 1,
        ]))
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 12)
            ->assertJsonPath('data.pagination.per_page', 10)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.current_page', 1);

        $this->assertCount(10, $page1->json('data.stuck.rows'));
        $this->assertSame(1200, (int) $page1->json('data.stuck.rows.0.amount'));

        $page2 = $this->getJson('/api/overviews/logistics/exceptions?' . http_build_query([
            'tab' => 'stuck',
            'stuck_days' => 5,
            'search' => $uniquePrefix,
            'sort_by' => 'amount',
            'sort_dir' => 'desc',
            'per_page' => 10,
            'page' => 2,
        ]))->assertOk();
        $this->assertCount(2, $page2->json('data.stuck.rows'));

        // 2. Streaming CSV export with UTF-8 BOM + formula-injection escaping (=, +, -, @) + format=inquiry
        $exportRes = $this->get('/api/overviews/logistics/exceptions/export?' . http_build_query([
            'tab' => 'stuck',
            'stuck_days' => 5,
            'search' => $uniquePrefix,
            'format' => 'inquiry',
        ]))->assertOk();

        $csv = $exportRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Phone,Address', $csv);
        $this->assertStringContainsString("'=CMD|", $csv);
        $this->assertStringContainsString("'+SUM(A1:A2)", $csv);
        $this->assertStringContainsString("'-2+3", $csv);
        $this->assertStringContainsString("'@HYPERLINK", $csv);

        // 3. Billing orders breakdown & dispute CSV export + Tariff upsert & cache bust
        $billingCity = City::create(['title' => '=EvilCity ' . uniqid(), 'statut' => 1]);
        AccountCarrier::updateOrCreate(
            ['account_id' => $this->accountId, 'carrier_id' => $this->carrierId],
            ['statut' => 1, 'deleted_at' => null]
        );
        // Ensure no tariff exists for billingCity initially -> status = no_tariff
        DB::table('default_carriers')
            ->where('carrier_id', $this->carrierId)
            ->where('city_id', $billingCity->id)
            ->delete();

        $billedOrder = $this->createTestOrder([
            'code' => 'BILL-' . $uniquePrefix,
            'shipping_code' => 'TRK-BILL-' . $uniquePrefix,
            'pickup_id' => $pickup->id,
            'city_id' => $billingCity->id,
            'order_status_id' => OrderStatus::DELIVERED,
            'real_carrier_price' => 45.0,
            'created_at' => now(),
        ]);

        $today = now()->toDateString();

        // Start from a clean cache version so prior test runs cannot serve stale cached billing data
        Cache::increment("overview_logistics_ver_{$this->accountId}");

        // Warm logistics billing cache (shows no_tariff for billingCity)
        $beforeBilling = $this->getJson('/api/overviews/logistics/billing?' . http_build_query([
            'start_date' => $today,
            'end_date' => $today,
            'carrier_id' => $this->carrierId,
        ]))->assertOk();

        $noTariffRow = collect($beforeBilling->json('data.rows'))
            ->first(fn ($r) => (int) $r['city_id'] === (int) $billingCity->id);
        $this->assertNotNull($noTariffRow);
        $this->assertSame('no_tariff', $noTariffRow['status']);

        // GET api/overviews/logistics/billing/orders
        $billingOrdersRes = $this->getJson('/api/overviews/logistics/billing/orders?' . http_build_query([
            'start_date' => $today,
            'end_date' => $today,
            'carrier_id' => $this->carrierId,
            'city_id' => $billingCity->id,
            'status' => 'no_tariff',
        ]))->assertOk();

        $this->assertSame(1, $billingOrdersRes->json('data.pagination.total'));
        $this->assertSame($billedOrder->shipping_code, $billingOrdersRes->json('data.items.0.shipping_code'));

        // GET api/overviews/logistics/billing/dispute-export (UTF-8 BOM + escaping + tracking code)
        $disputeRes = $this->get('/api/overviews/logistics/billing/dispute-export?' . http_build_query([
            'start_date' => $today,
            'end_date' => $today,
            'carrier_id' => $this->carrierId,
            'city_id' => $billingCity->id,
        ]))->assertOk();

        $disputeCsv = $disputeRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $disputeCsv);
        $this->assertStringContainsString($billedOrder->shipping_code, $disputeCsv);
        $this->assertStringContainsString("'=EvilCity", $disputeCsv);

        // PUT api/carriers/{id}/tariffs upserts AccountCarrierCity and busts billing cache
        $this->putJson("/api/carriers/{$this->carrierId}/tariffs", [
            'city_id' => $billingCity->id,
            'price' => 45,
            'return' => 20,
            'delivery_time' => 24,
        ])
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.city_id', $billingCity->id);

        $accountCarrier = AccountCarrier::where([
            'account_id' => $this->accountId,
            'carrier_id' => $this->carrierId,
            'statut' => 1,
        ])->first();
        $this->assertDatabaseHas('account_carrier_city', [
            'account_carrier_id' => $accountCarrier->id,
            'city_id' => $billingCity->id,
            'price' => 45,
            'return' => 20,
            'statut' => 1,
        ]);

        // Re-querying billing overview immediately reflects the new tariff (cache busted -> no longer no_tariff!)
        $afterBilling = $this->getJson('/api/overviews/logistics/billing?' . http_build_query([
            'start_date' => $today,
            'end_date' => $today,
            'carrier_id' => $this->carrierId,
        ]))->assertOk();

        $afterRow = collect($afterBilling->json('data.rows'))
            ->first(fn ($r) => (int) $r['city_id'] === (int) $billingCity->id);
        $this->assertNull($afterRow);

        // Non-existent / inactive carrier returns 404
        $this->putJson('/api/carriers/999999/tariffs', [
            'city_id' => $billingCity->id,
            'price' => 30,
            'return' => 10,
        ])->assertStatus(404);

        // RBAC: reports.view-only user receives 403 on PUT api/carriers/{id}/tariffs
        $reportsOnlyUser = User::create([
            'name' => 'reports-only-' . uniqid(),
            'firstname' => 'Reports',
            'lastname' => 'Viewer',
            'email' => 'reports-only-' . uniqid() . '@example.test',
            'password' => bcrypt('password123'),
            'statut' => 1,
        ]);
        $reportsOnlyAccountUser = AccountUser::create([
            'account_id' => $this->accountId,
            'user_id' => $reportsOnlyUser->id,
            'statut' => 1,
        ]);
        $reportsPerm = Permission::where('name', 'reports.view')->where('guard_name', 'api')->firstOrFail();
        DB::table('model_has_permissions')->insert([
            'permission_id' => $reportsPerm->id,
            'model_type' => AccountUser::class,
            'model_id' => $reportsOnlyAccountUser->id,
        ]);

        AccountContext::flush();
        Passport::actingAs($reportsOnlyUser, [], 'api');

        $this->putJson("/api/carriers/{$this->carrierId}/tariffs", [
            'city_id' => $billingCity->id,
            'price' => 50,
            'return' => 25,
        ])->assertStatus(403);

        // Restore main user context
        AccountContext::flush();
        Passport::actingAs($this->user, [], 'api');
    }

    // ------------------------------------------------------------------
    // L-CW-7: Afra Failure Category, Attempt Count & Overview Alerts
    // ------------------------------------------------------------------

    public function test_lcw7_afra_status_failure_category_attempt_count_and_overview_alerts(): void
    {
        $this->ensureAfraReady();

        $fakeOrders = [];
        $fakeStatuses = [
            ['id' => 950, 'fr_name' => 'Client injoignable 3eme tentative'],
            ['id' => 951, 'fr_name' => 'Pas de réponse 2 fois'],
        ];

        Http::fake(function ($request) use (&$fakeOrders, &$fakeStatuses) {
            if (str_ends_with($request->url(), '/login')) {
                return Http::response(['access_token' => 'afra-lcw7-token']);
            }
            if (str_contains($request->url(), 'get-available-status')) {
                return Http::response($fakeStatuses);
            }
            if (str_contains($request->url(), 'get-orders')) {
                return Http::response([
                    'orders' => $fakeOrders,
                    'pagination' => ['last_page' => 1],
                ]);
            }

            return Http::response([]);
        });

        // 1. PUT api/afra-shipping/statuses persists failure_category & attempt_count even without comment_id
        $this->putJson('/api/afra-shipping/statuses', [
            'afra_status_id' => 950,
            'failure_category' => 'unreachable',
            'attempt_count' => 3,
        ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('afra_status_mappings', [
            'account_id' => $this->accountId,
            'afra_status_id' => 950,
            'failure_category' => 'unreachable',
            'attempt_count' => 3,
        ]);

        // GET api/afra-shipping/statuses exposes failure_categories, suggestions, and persisted mapping
        $statusesRes = $this->getJson('/api/afra-shipping/statuses')->assertOk();
        $this->assertContains('unreachable', $statusesRes->json('failure_categories'));
        $s950 = collect($statusesRes->json('statuses'))->firstWhere('id', 950);
        $this->assertSame('unreachable', $s950['suggested_category']);
        $this->assertSame(3, $s950['suggested_attempts']);

        $m950 = collect($statusesRes->json('mappings'))->firstWhere('afra_status_id', 950);
        $this->assertSame('unreachable', $m950['failure_category']);
        $this->assertSame(3, $m950['attempt_count']);

        // 2. syncStatuses() records failure_category & attempt_count on AfraOrderOperation
        $afraPickup = Pickup::create([
            'code' => 'PK-LCW7-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->afraCarrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);
        $orderMapped = $this->createTestOrder([
            'pickup_id' => $afraPickup->id,
            'order_status_id' => OrderStatus::IN_DELIVERY,
            'shipping_code' => 'AFRA-LCW7-A-' . uniqid(),
        ]);
        $orderInferred = $this->createTestOrder([
            'pickup_id' => $afraPickup->id,
            'order_status_id' => OrderStatus::IN_DELIVERY,
            'shipping_code' => 'AFRA-LCW7-B-' . uniqid(),
        ]);

        $fakeOrders = [
            ['number' => $orderMapped->shipping_code, 'status' => 'Client injoignable 3eme tentative', 'client' => 'X'],
            ['number' => $orderInferred->shipping_code, 'status' => 'Pas de réponse 2 fois', 'client' => 'Y'],
        ];

        $run = AfraSyncRun::create([
            'account_id' => $this->accountId,
            'account_user_id' => $this->accountUser->id,
            'kind' => 'statuses',
            'status' => 'running',
        ]);
        app(AfraShippingService::class)->syncStatuses($run);

        $opMapped = AfraOrderOperation::where('order_id', $orderMapped->id)->first();
        $this->assertSame('unreachable', $opMapped->failure_category);
        $this->assertSame(3, (int) $opMapped->attempt_count);

        $opInferred = AfraOrderOperation::where('order_id', $orderInferred->id)->first();
        $this->assertSame('no_answer', $opInferred->failure_category);
        $this->assertSame(2, (int) $opInferred->attempt_count);

        // 3. GET api/overviews/logistics returns SQL-only afra_alerts counts
        $fakeAfraCityId = 987654;
        AfraCity::updateOrCreate(
            ['id' => $fakeAfraCityId],
            ['name' => 'Unmapped Afra City', 'delivery_price' => 35, 'removed_at' => null]
        );
        AfraCityChange::create([
            'afra_city_id' => $fakeAfraCityId,
            'type' => AfraCityChange::ADDED,
            'old_value' => null,
            'new_value' => 'Unmapped Afra City',
            'resolved_at' => null,
        ]);

        // Bust cache version so logistics overview recalculates fresh
        Cache::increment("overview_logistics_ver_{$this->accountId}");

        $overviewRes = $this->getJson('/api/overviews/logistics')->assertOk();
        $alerts = $overviewRes->json('data.afra_alerts');

        $this->assertIsArray($alerts);
        $this->assertSame($this->afraCarrierId, (int) $alerts['carrier_id']);
        $this->assertTrue((bool) $alerts['configured']);
        $this->assertGreaterThanOrEqual(2, (int) $alerts['unmapped_statuses']);
        $this->assertGreaterThanOrEqual(1, (int) $alerts['unmapped_cities']);
        $this->assertGreaterThanOrEqual(1, (int) $alerts['open_city_changes']);
        $this->assertSame(
            (int) $alerts['unmapped_statuses'] + (int) $alerts['unmapped_cities'] + (int) $alerts['open_city_changes'],
            (int) $alerts['total']
        );
    }
}

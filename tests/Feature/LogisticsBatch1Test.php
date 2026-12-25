<?php

namespace Tests\Feature;

use App\Jobs\SyncOrderConfirmationJob;
use App\Models\AccountCarrier;
use App\Models\AccountUser;
use App\Models\AfraOrderOperation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\OrderSyncSetting;
use App\Models\Pickup;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Notifications\AppAlert;
use App\Services\AfraShippingClient;
use App\Services\BackInStockTriggerService;
use App\Services\OrderConfirmationSyncService;
use App\Services\StockMovementService;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * End-to-end verification for Logistics Batch 1 (Parts A & B):
 * - Part A: Legacy carrier route removal & Afra-only confirmation sync support.
 * - L-QW-1: OrderConfirmationSyncService Afra client resolution, shipping_code idempotency,
 *           SyncOrderConfirmationJob retry/backoff & failed() tracking + AppAlert.
 * - L-QW-3: PickupController::index() & show() analytics accuracy.
 * - L-QW-4: Return shipment store/update & ReturnController::store() usable vs damaged split
 *           (Normal rayon nature=1 vs Quarantine rayon nature=2) and BackInStockTriggerService gating.
 * - L-QW-5: Pickup PDF & tickets null-safety, QR temp file cleanup, Afra XLSX export with carrier_price.
 * - L-QW-6: PickupController::show() eager-loaded orders[].shipment fields.
 */
class LogisticsBatch1Test extends TestCase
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
                'code' => 'WH-TST-' . uniqid(),
                'title' => 'Test Main Warehouse',
                'statut' => 1,
                'warehouse_type_id' => 1,
                'account_id' => $this->accountId,
            ])->id;
        }

        $carrier = DB::table('carriers')
            ->where('account_id', $this->accountId)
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
            $this->markTestSkipped(sprintf(
                'Missing fixture data: warehouse=%s carrier=%s brandSource=%s city=%s pva=%s',
                var_export($warehouse, true),
                var_export($carrier, true),
                var_export($brandSource, true),
                var_export($city, true),
                var_export($pva?->id, true)
            ));
        }

        $this->warehouseId = (int) $warehouse;
        $this->carrierId = (int) $carrier;
        $this->brandSourceId = (int) $brandSource;
        $this->cityId = (int) $city;
        $this->pvaId = (int) $pva->id;

        Passport::actingAs($this->user, [], 'api');
    }

    /** Flush in-memory Laravel DB::afterCommit callbacks while keeping DatabaseTransactions rollback active. */
    private function flushAfterCommitCallbacks(): void
    {
        if (app()->bound('db.transactions')) {
            app('db.transactions')->commit(DB::getDefaultConnection(), 1, 0);
        }
    }

    private function createTestOrder(array $overrides = [], int $qty = 2, float $price = 100.0, bool $withAddressAndPhone = true): Order
    {
        $customer = Customer::create([
            'account_id' => $this->accountId,
            'name' => 'Logistics Test ' . uniqid(),
            'customer_type_id' => 1,
            'is_blacklisted' => false,
        ]);

        if ($withAddressAndPhone) {
            $phoneId = DB::table('phones')->insertGetId([
                'account_id' => $this->accountId,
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

            $addressId = DB::table('addresses')->insertGetId([
                'account_id' => $this->accountId,
                'city_id' => $overrides['city_id'] ?? $this->cityId,
                'title' => '12 Rue Test',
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
            'code' => 'LB1-' . strtoupper(substr(uniqid(), -6)),
            'account_id' => $this->accountId,
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouseId,
            'brand_source_id' => $this->brandSourceId,
            'city_id' => $this->cityId,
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

        AccountCarrier::updateOrCreate(
            ['account_id' => $this->accountId, 'carrier_id' => $this->afraCarrierId],
            [
                'username' => 'afra-test@example.com',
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
                'return' => 0,
                'statut' => 1,
                'deleted_at' => null,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    // ------------------------------------------------------------------
    // Part A: Legacy Carrier Decommission
    // ------------------------------------------------------------------

    public function test_part_a_legacy_routes_return_404_and_only_afra_is_supported(): void
    {
        $this->getJson('/api/synchronisation/orders/1')->assertStatus(404);
        $this->postJson('/api/asap/webhook')->assertStatus(404);
        $this->getJson('/api/asap/orders')->assertStatus(404);
        $this->postJson('/api/cathedis/sync')->assertStatus(404);
        $this->getJson('/api/speedaf/orders')->assertStatus(404);
        $this->getJson('/api/speedafw/orders')->assertStatus(404);
        $this->getJson('/api/scrap/orders')->assertStatus(404);

        $this->assertSame(
            [$this->afraCarrierId],
            OrderConfirmationSyncService::supportedCarrierIds()
        );
    }

    // ------------------------------------------------------------------
    // L-QW-1: OrderConfirmationSyncService & SyncOrderConfirmationJob
    // ------------------------------------------------------------------

    public function test_lqw1_synchronize_order_and_pickup_use_afra_client_and_enforce_idempotency(): void
    {
        $this->ensureAfraReady();

        OrderSyncSetting::updateOrCreate(
            ['account_id' => $this->accountId],
            [
                'enabled' => true,
                'carrier_id' => $this->afraCarrierId,
                'last_run_at' => null,
                'last_status' => null,
                'last_error' => null,
                'last_order_id' => null,
            ]
        );

        $createCalls = 0;
        Http::fake(function ($request) use (&$createCalls) {
            if (str_ends_with($request->url(), '/login')) {
                return Http::response(['access_token' => 'afra-test-token']);
            }
            if (str_ends_with($request->url(), '/create-order')) {
                $createCalls++;
                return Http::response([
                    'status' => 'success',
                    'message' => 'ok',
                    'order_number' => 'AFRA-NUM-' . $createCalls,
                ]);
            }
            return Http::response(['orders' => [], 'pagination' => ['last_page' => 1]]);
        });

        $service = app(OrderConfirmationSyncService::class);

        // 1. Direct confirmed order sync
        $directOrder = $this->createTestOrder([
            'order_status_id' => OrderStatus::CONFIRMED,
            'pickup_id' => null,
            'shipping_code' => null,
        ]);

        $service->synchronizeOrder($this->accountId, $directOrder->id, $this->accountUser->id);

        $this->assertSame('AFRA-NUM-1', $directOrder->fresh()->shipping_code);
        $this->assertSame(1, $createCalls);

        $settings = OrderSyncSetting::where('account_id', $this->accountId)->first();
        $this->assertSame('success', $settings->last_status);
        $this->assertNull($settings->last_error);
        $this->assertSame((int) $directOrder->id, (int) $settings->last_order_id);
        $this->assertNotNull($settings->last_run_at);

        // 2. Idempotency: calling synchronizeOrder again on already-coded order sends nothing
        $service->synchronizeOrder($this->accountId, $directOrder->id, $this->accountUser->id);
        $this->assertSame(1, $createCalls);

        // 3. Pickup sync: skips already-coded order and sends only the unsynced one
        $pickup = Pickup::create([
            'code' => 'PK-SYNC-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->afraCarrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        $alreadySynced = $this->createTestOrder([
            'order_status_id' => OrderStatus::IN_DELIVERY,
            'pickup_id' => $pickup->id,
            'shipping_code' => 'EXISTING-AFRA-CODE',
        ]);
        $needsSync = $this->createTestOrder([
            'order_status_id' => OrderStatus::IN_DELIVERY,
            'pickup_id' => $pickup->id,
            'shipping_code' => null,
        ]);

        $service->synchronizePickup($this->accountId, $pickup->id, $this->accountUser->id);

        $this->assertSame('EXISTING-AFRA-CODE', $alreadySynced->fresh()->shipping_code);
        $this->assertSame('AFRA-NUM-2', $needsSync->fresh()->shipping_code);
        $this->assertSame(2, $createCalls);
    }

    public function test_lqw1_sync_job_retries_backoff_and_failed_handler_records_error_and_sends_alert(): void
    {
        Notification::fake();

        $order = $this->createTestOrder([
            'order_status_id' => OrderStatus::CONFIRMED,
            'shipping_code' => null,
        ]);

        $job = new SyncOrderConfirmationJob(
            $this->accountId,
            null,
            $this->accountUser->id,
            $order->id
        );

        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff());

        $job->failed(new \RuntimeException('Afra upstream HTTP 503 timeout'));

        $setting = OrderSyncSetting::where('account_id', $this->accountId)->first();
        $this->assertNotNull($setting);
        $this->assertSame('failed', $setting->last_status);
        $this->assertSame('Afra upstream HTTP 503 timeout', $setting->last_error);
        $this->assertSame((int) $order->id, (int) $setting->last_order_id);
        $this->assertNotNull($setting->last_failed_at);
        $this->assertNotNull($setting->last_run_at);

        $operation = AfraOrderOperation::where('order_id', $order->id)->first();
        $this->assertNotNull($operation);
        $this->assertSame('failed', $operation->create_state);
        $this->assertSame('Afra upstream HTTP 503 timeout', $operation->last_error);

        Notification::assertSentTo(
            $this->accountUser,
            AppAlert::class,
            function (AppAlert $notification) use ($order) {
                $payload = $notification->toArray($this->accountUser);
                return str_contains($payload['message'] ?? '', 'Afra upstream HTTP 503 timeout')
                    && ($payload['link'] ?? null) === "/dashboard/order/{$order->id}";
            }
        );
    }

    // ------------------------------------------------------------------
    // L-QW-3 & L-QW-6: Pickup Analytics & orders[].shipment
    // ------------------------------------------------------------------

    public function test_lqw3_and_lqw6_pickup_index_and_show_analytics_and_order_shipment(): void
    {
        $pickupCode = 'PK-ANL-' . strtoupper(substr(uniqid(), -6));
        $pickup = Pickup::create([
            'code' => $pickupCode,
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        // Create parent + child return shipment to verify orders[].shipment on show()
        $parentShipment = Shipment::create([
            'code' => 'SHP-P-' . strtoupper(substr(uniqid(), -5)),
            'title' => 'Parent Return Slip',
            'shipment_type_id' => 2,
            'warehouse_id' => $this->warehouseId,
            'carrier_id' => $this->carrierId,
            'statut' => 1,
            'account_user_id' => $this->accountUser->id,
        ]);
        $childShipment = Shipment::create([
            'code' => $parentShipment->code . 'R',
            'shipment_type_id' => 2,
            'warehouse_id' => $this->warehouseId,
            'carrier_id' => $this->carrierId,
            'statut' => 1,
            'account_user_id' => $this->accountUser->id,
            'shipment_id' => $parentShipment->id,
            'is_return' => 1,
        ]);

        // 2 in_progress (5, 6), 2 delivered (7, 10), 3 returned_or_issue (8, 9, 11) => total 7, closed 5
        $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::IN_PREPARATION]);
        $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::IN_DELIVERY]);
        $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::DELIVERED]);
        $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::PAID]);
        $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::CANCELLED]);
        $this->createTestOrder(['pickup_id' => $pickup->id, 'order_status_id' => OrderStatus::IN_TROUBLE]);
        $returnedOrder = $this->createTestOrder([
            'pickup_id' => $pickup->id,
            'order_status_id' => OrderStatus::RETURNED,
            'shipment_id' => $childShipment->id,
        ]);

        // 1. Check PickupController::show()
        $showRes = $this->getJson("/api/pickups/{$pickup->id}")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $showAnalytics = $showRes->json('data.analytics');
        $this->assertSame(2, $showAnalytics['in_progress']);
        $this->assertSame(2, $showAnalytics['delivered']);
        $this->assertSame(3, $showAnalytics['returned_or_issue']);
        $this->assertSame(7, $showAnalytics['total']);
        $this->assertSame(5, $showAnalytics['closed']);
        $this->assertEquals(40.0, $showAnalytics['delivery_rate']);
        $this->assertEquals(71.4, $showAnalytics['progress_pct']);

        // L-QW-6: orders[].shipment includes id, code, shipment_id, shipment_type_id
        $returnedOrderJson = collect($showRes->json('data.orders'))->firstWhere('id', $returnedOrder->id);
        $this->assertNotNull($returnedOrderJson);
        $this->assertSame($childShipment->id, $returnedOrderJson['shipment']['id']);
        $this->assertSame($childShipment->code, $returnedOrderJson['shipment']['code']);
        $this->assertSame($parentShipment->id, $returnedOrderJson['shipment']['shipment_id']);
        $this->assertSame(2, (int) $returnedOrderJson['shipment']['shipment_type_id']);

        // 2. Check PickupController::index()
        $indexRes = $this->getJson("/api/pickups?search={$pickupCode}")
            ->assertOk();

        $indexRow = collect($indexRes->json('data'))->firstWhere('id', $pickup->id);
        $this->assertNotNull($indexRow, 'Created pickup should be returned by GET /api/pickups');
        $indexAnalytics = $indexRow['analytics'];
        $this->assertSame(2, $indexAnalytics['in_progress']);
        $this->assertSame(2, $indexAnalytics['delivered']);
        $this->assertSame(3, $indexAnalytics['returned_or_issue']);
        $this->assertEquals(40.0, $indexAnalytics['delivery_rate']);
        $this->assertEquals(71.4, $indexAnalytics['progress_pct']);
    }

    // ------------------------------------------------------------------
    // L-QW-4: Damaged Return Routing & BackInStockTriggerService Gating
    // ------------------------------------------------------------------

    public function test_lqw4_return_shipment_store_and_update_split_stock_and_gate_back_in_stock(): void
    {
        $stockService = app(StockMovementService::class);
        $normalRayonId = $stockService->resolveOperationalWarehouseId($this->warehouseId, $this->accountId, 1);
        $damagedRayonId = $stockService->resolveOperationalWarehouseId($this->warehouseId, $this->accountId, 2);

        $this->assertNotSame($normalRayonId, $damagedRayonId);
        $this->assertSame(1, (int) Warehouse::find($normalRayonId)->warehouse_nature_id);
        $this->assertSame(2, (int) Warehouse::find($damagedRayonId)->warehouse_nature_id);

        $beforeNormal = (float) (WarehousePva::where([
            'warehouse_id' => $normalRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity') ?? 0);

        $beforeDamaged = (float) (WarehousePva::where([
            'warehouse_id' => $damagedRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity') ?? 0);

        // Bind a spy for BackInStockTriggerService to verify exact calls
        $triggerCalls = [];
        $mockTrigger = \Mockery::mock(BackInStockTriggerService::class);
        $mockTrigger->shouldReceive('handleStockEntered')
            ->andReturnUsing(function (int $accountId, array $pvaIds, ?int $warehouseId) use (&$triggerCalls) {
                $triggerCalls[] = [
                    'account_id' => $accountId,
                    'pva_ids' => $pvaIds,
                    'warehouse_id' => $warehouseId,
                ];
                return 0;
            });
        $this->app->instance(BackInStockTriggerService::class, $mockTrigger);

        $pickup = Pickup::create([
            'code' => 'PK-RET-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        $order = $this->createTestOrder([
            'pickup_id' => $pickup->id,
            'order_status_id' => OrderStatus::IN_TROUBLE,
        ], 5, 100.0);

        // 1. POST /api/shipments (shipment_type_id = 2): 5 returned -> 3 usable + 2 damaged
        $storeRes = $this->postJson('/api/shipments', [[
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'shipment_type_id' => 2,
            'title' => 'Return Batch Test',
            'comment' => 'Mixed usable and damaged',
            'statut' => 1,
            'orders' => [[
                'id' => $order->id,
                'products' => [[
                    'id' => $this->pvaId,
                    'damaged_quantity' => 2,
                ]],
            ]],
        ]])->assertOk()->assertJsonPath('statut', 1);

        $this->flushAfterCommitCallbacks();

        $shipmentId = (int) $storeRes->json('data.0.id');
        $child = Shipment::where('shipment_id', $shipmentId)->first();
        $this->assertNotNull($child);
        $this->assertNotNull($child->mouvement_id);
        $this->assertNotNull($child->damaged_mouvement_id);

        $orderPva = OrderPva::where('order_id', $order->id)->first();
        $this->assertEquals(2.0, (float) $orderPva->damaged_quantity);

        $afterStoreNormal = (float) WarehousePva::where([
            'warehouse_id' => $normalRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity');
        $afterStoreDamaged = (float) WarehousePva::where([
            'warehouse_id' => $damagedRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity');

        $this->assertEquals($beforeNormal + 3.0, $afterStoreNormal);
        $this->assertEquals($beforeDamaged + 2.0, $afterStoreDamaged);

        // BackInStockTriggerService fired ONCE for usable stock in Normal rayon (never quarantine)
        $this->assertCount(1, $triggerCalls);
        $this->assertSame($this->accountId, $triggerCalls[0]['account_id']);
        $this->assertSame([$this->pvaId], $triggerCalls[0]['pva_ids']);
        $this->assertSame($normalRayonId, $triggerCalls[0]['warehouse_id']);

        // 2. PUT /api/shipments/{id}: update so ALL 5 units are damaged (usable = 0)
        $triggerCalls = [];

        $this->putJson("/api/shipments/{$shipmentId}", [[
            'id' => $shipmentId,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'title' => 'Return Batch All Damaged',
            'comment' => 'All damaged',
            'statut' => 1,
            'ordersToUpdate' => [[
                'id' => $order->id,
                'products' => [[
                    'id' => $this->pvaId,
                    'damaged_quantity' => 5,
                ]],
            ]],
        ]])->assertOk()->assertJsonPath('statut', 1);

        $this->flushAfterCommitCallbacks();

        $this->assertEquals(5.0, (float) $orderPva->fresh()->damaged_quantity);

        $afterUpdateNormal = (float) WarehousePva::where([
            'warehouse_id' => $normalRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity');
        $afterUpdateDamaged = (float) WarehousePva::where([
            'warehouse_id' => $damagedRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity');

        $this->assertEquals($beforeNormal, $afterUpdateNormal);
        $this->assertEquals($beforeDamaged + 5.0, $afterUpdateDamaged);

        // CRITICAL: BackInStockTriggerService MUST NOT fire when all returned units are damaged
        $this->assertCount(0, $triggerCalls);
    }

    public function test_lqw4_return_controller_store_routes_usable_to_normal_and_damaged_to_quarantine(): void
    {
        $stockService = app(StockMovementService::class);
        $normalRayonId = $stockService->resolveOperationalWarehouseId($this->warehouseId, $this->accountId, 1);
        $damagedRayonId = $stockService->resolveOperationalWarehouseId($this->warehouseId, $this->accountId, 2);

        $beforeNormal = (float) (WarehousePva::where([
            'warehouse_id' => $normalRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity') ?? 0);

        $beforeDamaged = (float) (WarehousePva::where([
            'warehouse_id' => $damagedRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity') ?? 0);

        $this->postJson('/api/returns', [[
            'to_warehouse' => $this->warehouseId,
            'description' => 'Direct return with damaged unit',
            'statut' => 1,
            'productVariationAttributes' => [[
                'id' => $this->pvaId,
                'quantity' => 4,
                'damaged_quantity' => 1,
                'price' => 120,
            ]],
        ]])->assertOk()->assertJsonPath('statut', 1);

        $afterNormal = (float) WarehousePva::where([
            'warehouse_id' => $normalRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity');

        $afterDamaged = (float) WarehousePva::where([
            'warehouse_id' => $damagedRayonId,
            'product_variation_attribute_id' => $this->pvaId,
        ])->value('quantity');

        $this->assertEquals($beforeNormal + 3.0, $afterNormal);
        $this->assertEquals($beforeDamaged + 1.0, $afterDamaged);
    }

    // ------------------------------------------------------------------
    // L-QW-5: Pickup PDF/Tickets Null-Safety, QR Cleanup & Afra Export
    // ------------------------------------------------------------------

    public function test_lqw5_pickup_pdf_and_tickets_handle_missing_fields_and_cleanup_qr_pngs(): void
    {
        $pickup = Pickup::create([
            'code' => 'PK-PDF-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->carrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        // Order intentionally missing address, phone, and city_id
        $this->createTestOrder([
            'pickup_id' => $pickup->id,
            'order_status_id' => OrderStatus::IN_DELIVERY,
            'city_id' => null,
        ], 1, 150.0, false);

        // 1. PickupController::generatePdf()
        $pdfRes = $this->getJson("/api/pickups/print/{$pickup->id}")
            ->assertOk()
            ->assertJsonPath('statut', 1);
        $decodedPdf = base64_decode((string) $pdfRes->json('data'), true);
        $this->assertNotFalse($decodedPdf);
        $this->assertStringStartsWith('%PDF', $decodedPdf);

        // 2. PickupController::generateTickets()
        $ticketsRes = $this->getJson("/api/pickups/tickets/{$pickup->id}")
            ->assertOk()
            ->assertJsonPath('statut', 1);
        $decodedTickets = base64_decode((string) $ticketsRes->json('data'), true);
        $this->assertNotFalse($decodedTickets);
        $this->assertStringStartsWith('%PDF', $decodedTickets);

        // public/qrcodes directory exists and zero temp QR PNGs remain for this pickup
        $qrDir = public_path('qrcodes');
        $this->assertDirectoryExists($qrDir);
        $leftover = glob($qrDir . DIRECTORY_SEPARATOR . "ticket_{$pickup->id}_*.png") ?: [];
        $this->assertSame([], $leftover, 'Temporary ticket QR PNGs must be unlinked in finally block');
    }

    public function test_lqw5_afra_export_pickup_orders_uses_carrier_price_and_returns_xlsx(): void
    {
        $pickup = Pickup::create([
            'code' => 'PK-EXP-' . uniqid(),
            'account_user_id' => $this->accountUser->id,
            'carrier_id' => $this->afraCarrierId,
            'warehouse_id' => $this->warehouseId,
            'statut' => 1,
        ]);

        // 2 * 100 - 10 (discount) + 35 (carrier_price) = 225 (distinct from real_carrier_price = 19)
        $order = $this->createTestOrder([
            'pickup_id' => $pickup->id,
            'order_status_id' => OrderStatus::IN_DELIVERY,
            'discount' => 10,
            'carrier_price' => 35,
            'real_carrier_price' => 19,
        ], 2, 100.0);

        $response = $this->post("/api/afra/export/{$pickup->id}");
        $response->assertOk();

        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertStringContainsString('orders_export.xlsx', $disposition);

        $file = $response->getFile();
        $this->assertNotNull($file);
        $this->assertFileExists($file->getPathname());

        $spreadsheet = IOFactory::load($file->getPathname());
        $sheet = $spreadsheet->getActiveSheet()->toArray();
        $this->assertSame('ref_commande', $sheet[0][0]);
        $this->assertSame('prix_unitaire', $sheet[0][7]);
        $this->assertSame($order->code, $sheet[1][0]);
        $this->assertEquals(225, $sheet[1][7]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\City;
use App\Models\Customer;
use App\Models\CycleCountLine;
use App\Models\CycleCountSession;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\MouvementType;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Product;
use App\Models\Role;
use App\Models\Source;
use App\Models\Supplier;
use App\Models\SupplierPva;
use App\Models\User;
use App\Models\WarehousePva;
use App\Services\BackInStockTriggerService;
use App\Services\StockAvailabilityService;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Mockery;
use Tests\TestCase;

class CatalogBatch4Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';
        AccountContext::flush();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        AccountContext::flush();
        parent::tearDown();
    }

    private function flushAfterCommitCallbacks(): void
    {
        if (app()->bound('db.transactions')) {
            app('db.transactions')->commit(DB::getDefaultConnection(), 1, 0);
        }
    }

    private function createTenant(string $label = 'A', string $roleName = 'admin'): array
    {
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'Catalog4',
            'lastname' => $label,
            'name' => 'Catalog4 ' . $label,
            'email' => "cb4-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $account = Account::create([
            'title' => 'CB4 Account ' . $suffix,
            'name' => 'CB4 Account ' . $suffix,
        ]);

        $accountUser = AccountUser::create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        $role = Role::firstOrCreate(
            ['name' => $roleName, 'guard_name' => 'api'],
            ['statut' => 1]
        );
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $role->id,
            'model_type' => AccountUser::class,
            'model_id' => $accountUser->id,
        ], []);

        $brand = Brand::create([
            'title' => 'Brand ' . $suffix,
            'email' => "brand-{$suffix}@example.test",
            'account_id' => $account->id,
            'statut' => 1,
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

        $whA = $this->createWarehouseHierarchy((int) $account->id, 'Main ' . $suffix);
        $whB = $this->createWarehouseHierarchy((int) $account->id, 'Branch ' . $suffix);

        $supplier = Supplier::create([
            'code' => 'SUP-' . substr(uniqid(), -6),
            'title' => 'Supplier ' . $suffix,
            'account_id' => $account->id,
            'statut' => 1,
        ]);

        $paymentTypeId = (int) (PaymentType::value('id') ?? PaymentType::create(['title' => 'COD'])->id);
        $paymentMethodId = (int) (PaymentMethod::value('id') ?? PaymentMethod::create(['title' => 'Cash'])->id);
        $cityId = (int) (City::value('id') ?? City::create(['title' => 'Casablanca'])->id);

        return [
            'account' => $account,
            'user' => $user,
            'accountUser' => $accountUser,
            'brand' => $brand,
            'brandSourceId' => (int) $brandSource->id,
            'whA' => $whA,
            'whB' => $whB,
            'supplier' => $supplier,
            'paymentTypeId' => $paymentTypeId,
            'paymentMethodId' => $paymentMethodId,
            'cityId' => $cityId,
        ];
    }

    private function addUserToTenant(array $tenant, string $roleName, string $label = 'Viewer'): array
    {
        $suffix = $label . '-' . uniqid();
        $user = User::create([
            'firstname' => 'Catalog4',
            'lastname' => $label,
            'name' => 'Catalog4 ' . $label,
            'email' => "cb4-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $accountUser = AccountUser::create([
            'account_id' => $tenant['account']->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        $role = Role::firstOrCreate(
            ['name' => $roleName, 'guard_name' => 'api'],
            ['statut' => 1]
        );
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $role->id,
            'model_type' => AccountUser::class,
            'model_id' => $accountUser->id,
        ], []);

        return [
            'account' => $tenant['account'],
            'user' => $user,
            'accountUser' => $accountUser,
        ];
    }

    private function actAsTenant(array $tenant): void
    {
        AccountContext::flush();
        Passport::actingAs($tenant['user'], [], 'api');
        $this->actingAs($tenant['user'], 'api');
    }

    private function createWarehouseHierarchy(int $accountId, string $label): array
    {
        $tag = strtoupper(substr(uniqid(), -5));

        $rootId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'WH-' . $tag,
            'title' => 'Root ' . $label,
            'account_id' => $accountId,
            'warehouse_id' => null,
            'warehouse_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $partitionId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'PT-' . $tag,
            'title' => 'Partition ' . $label,
            'account_id' => $accountId,
            'warehouse_id' => $rootId,
            'warehouse_type_id' => 2,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sellableRayonId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'RY-' . $tag,
            'title' => 'Rayon Normale ' . $label,
            'account_id' => $accountId,
            'warehouse_id' => $partitionId,
            'warehouse_type_id' => 3,
            'warehouse_nature_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $quarantineRayonId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'RQ-' . $tag,
            'title' => 'Rayon Quarantaine ' . $label,
            'account_id' => $accountId,
            'warehouse_id' => $partitionId,
            'warehouse_type_id' => 3,
            'warehouse_nature_id' => 2,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'root_id' => $rootId,
            'partition_id' => $partitionId,
            'sellable_id' => $sellableRayonId,
            'quarantine_id' => $quarantineRayonId,
        ];
    }

    private function createProductWithPvas(
        array $tenant,
        array $productOverrides = [],
        int $variationCount = 1,
        array $pvaOverrides = []
    ): array {
        $suffix = substr(uniqid(), -6);
        $productId = (int) DB::table('products')->insertGetId(array_merge([
            'code' => 'PRD-' . $suffix,
            'reference' => 'REF-' . $suffix,
            'title' => 'Product ' . $suffix,
            'statut' => Product::STATUS_ACTIVE,
            'product_type_id' => 1,
            'account_user_id' => $tenant['accountUser']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ], $productOverrides));

        $accountProductId = (int) DB::table('account_product')->insertGetId([
            'account_id' => $tenant['account']->id,
            'product_id' => $productId,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $baseVaId = DB::table('variation_attributes')->value('id');
        if (! $baseVaId) {
            $baseVaId = DB::table('variation_attributes')->insertGetId([
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $pvaIds = [];
        for ($i = 0; $i < $variationCount; $i++) {
            $pvaIds[] = (int) DB::table('product_variation_attribute')->insertGetId(array_merge([
                'account_id' => $tenant['account']->id,
                'code' => 'PVA-' . $suffix . '-' . $i,
                'barcode' => 'BC-' . $suffix . '-' . $i,
                'product_id' => $productId,
                'variation_attribute_id' => $baseVaId,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ], $pvaOverrides));
        }

        return [
            'product_id' => $productId,
            'account_product_id' => $accountProductId,
            'pva_ids' => $pvaIds,
            'pva_id' => $pvaIds[0],
        ];
    }

    private function seedStock(int $warehouseId, int $pvaId, float $quantity): void
    {
        DB::table('warehouse_pva')->updateOrInsert(
            [
                'warehouse_id' => $warehouseId,
                'product_variation_attribute_id' => $pvaId,
            ],
            [
                'quantity' => $quantity,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    private function stockQty(int $warehouseId, int $pvaId): float
    {
        return (float) (WarehousePva::where([
            'warehouse_id' => $warehouseId,
            'product_variation_attribute_id' => $pvaId,
        ])->value('quantity') ?? 0.0);
    }

    private function createTaxonomy(array $tenant, string $title): int
    {
        $typeTaxId = (int) (DB::table('type_taxonomies')->value('id') ?? 1);

        return (int) DB::table('taxonomies')->insertGetId([
            'code' => 'TAX-' . substr(uniqid(), -6),
            'title' => $title,
            'account_user_id' => $tenant['accountUser']->id,
            'type_taxonomy_id' => $typeTaxId,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // =========================================================================
    // C-CW-3: Lifecycle, Root-to-Rayon Resolution, ATP/Incoming, Zero-Usable,
    //         Quarantine Split, Shortage Audit, Idempotency & Cross-Tenant
    // =========================================================================

    public function test_ccw3_transfer_lifecycle_atp_incoming_zero_usable_and_cross_tenant(): void
    {
        $tenantA = $this->createTenant('TrfA');
        $tenantB = $this->createTenant('TrfB');
        $this->actAsTenant($tenantA);

        $whA = $tenantA['whA'];
        $whB = $tenantA['whB'];

        $prod1 = $this->createProductWithPvas($tenantA, ['title' => 'Transfer Shirt', 'cost_price' => 45.0]);
        $prod2 = $this->createProductWithPvas($tenantA, ['title' => 'Fragile Mug', 'cost_price' => 30.0]);
        $pva1 = $prod1['pva_id'];
        $pva2 = $prod2['pva_id'];

        $prodForeign = $this->createProductWithPvas($tenantB, ['title' => 'Foreign Item']);

        // Seed sellable stock in source warehouse A normal rayon
        $this->seedStock($whA['sellable_id'], $pva1, 20);
        $this->seedStock($whA['sellable_id'], $pva2, 10);
        // Seed quarantine stock in source A (must NOT be counted in sellable on_hand/ATP)
        $this->seedStock($whA['quarantine_id'], $pva1, 99);

        // Create an unpicked confirmed sale order reserving 4 units of pva1 in root warehouse A
        $customer = Customer::create([
            'account_id' => $tenantA['account']->id,
            'name' => 'Reserve Customer',
            'customer_type_id' => 1,
        ]);
        $order = Order::withoutEvents(fn () => Order::create([
            'code' => 'ORD-RSV-' . uniqid(),
            'account_id' => $tenantA['account']->id,
            'customer_id' => $customer->id,
            'brand_source_id' => $tenantA['brandSourceId'],
            'warehouse_id' => $whA['root_id'],
            'order_status_id' => 4,
            'payment_type_id' => $tenantA['paymentTypeId'],
            'payment_method_id' => $tenantA['paymentMethodId'],
            'city_id' => $tenantA['cityId'],
            'type' => 'sale',
            'discount' => 0,
        ]));
        OrderPva::withoutEvents(fn () => OrderPva::create([
            'order_id' => $order->id,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 4,
            'price' => 100,
            'account_user_id' => $tenantA['accountUser']->id,
        ]));

        // 1. Same-warehouse rejection (root vs root, and root vs its own sellable rayon)
        $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whA['root_id'],
            'lines' => [['pva_id' => $pva1, 'quantity' => 2]],
        ])->assertStatus(422)->assertJsonPath('code', 'SAME_WAREHOUSE');

        $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whA['sellable_id'],
            'lines' => [['pva_id' => $pva1, 'quantity' => 2]],
        ])->assertStatus(422)->assertJsonPath('code', 'SAME_WAREHOUSE');

        // Reject foreign warehouse & foreign PVA
        $this->postJson('/api/transfers', [
            'from_warehouse_id' => $tenantB['whA']['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'lines' => [['pva_id' => $pva1, 'quantity' => 2]],
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_WAREHOUSE');

        $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'lines' => [['pva_id' => $prodForeign['pva_id'], 'quantity' => 2]],
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_PVA');

        // 2. source-stock reports sellable on_hand=20 (excludes 99 quarantine), reserved=4, ATP=16
        $ssRes = $this->getJson("/api/transfers/source-stock?from_warehouse_id={$whA['root_id']}&to_warehouse_id={$whB['root_id']}")
            ->assertOk()
            ->assertJsonPath('statut', 1);
        $ssRow1 = collect($ssRes->json('data'))->firstWhere('pva_id', $pva1);
        $this->assertNotNull($ssRow1);
        $this->assertEquals(20.0, (float) $ssRow1['source_on_hand']);
        $this->assertEquals(4.0, (float) $ssRow1['source_reserved']);
        $this->assertEquals(16.0, (float) $ssRow1['source_atp']);
        $this->assertEquals(0.0, (float) $ssRow1['dest_incoming']);

        // 3. Create DRAFT transfer using root warehouse IDs -> resolves to normal rayons (nature=1)
        $createRes = $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'description' => 'Initial draft transfer',
            'lines' => [
                ['pva_id' => $pva1, 'quantity' => 6],
                ['pva_id' => $pva2, 'quantity' => 5],
            ],
        ])->assertStatus(201)->assertJsonPath('statut', 1);

        $transferId = (int) $createRes->json('data.id');
        $this->assertSame('draft', $createRes->json('data.transfer_status'));
        $this->assertSame($whA['sellable_id'], (int) $createRes->json('data.from_warehouse.id'));
        $this->assertSame($whB['sellable_id'], (int) $createRes->json('data.to_warehouse.id'));
        $this->assertFalse((bool) $createRes->json('data.source_stock_applied'));
        $this->assertFalse((bool) $createRes->json('data.destination_stock_applied'));

        // Stock untouched in draft
        $this->assertEquals(20.0, $this->stockQty($whA['sellable_id'], $pva1));
        $this->assertEquals(0.0, $this->stockQty($whB['sellable_id'], $pva1));

        // Update draft lines & description
        $this->putJson("/api/transfers/{$transferId}", [
            'description' => 'Updated draft transfer',
            'lines' => [
                ['pva_id' => $pva1, 'quantity' => 8],
                ['pva_id' => $pva2, 'quantity' => 5],
            ],
        ])->assertOk()->assertJsonPath('data.total_quantity', 13);

        // 4. Dispatch transfer (draft -> in_transit)
        $dispatchRes = $this->postJson("/api/transfers/{$transferId}/dispatch")
            ->assertOk()
            ->assertJsonPath('data.transfer_status', 'in_transit')
            ->assertJsonPath('data.source_stock_applied', true)
            ->assertJsonPath('data.destination_stock_applied', false);

        $this->assertEquals(12.0, $this->stockQty($whA['sellable_id'], $pva1));
        $this->assertEquals(5.0, $this->stockQty($whA['sellable_id'], $pva2));
        $this->assertEquals(0.0, $this->stockQty($whB['sellable_id'], $pva1));

        // Double-dispatch rejected (409)
        $this->postJson("/api/transfers/{$transferId}/dispatch")
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_TRANSFER_STATE');

        // Updating or deleting in_transit rejected (422)
        $this->putJson("/api/transfers/{$transferId}", ['description' => 'Nope'])->assertStatus(422);
        $this->deleteJson("/api/transfers/{$transferId}")->assertStatus(422)->assertJsonPath('code', 'CANNOT_DELETE_ACTIVE_TRANSFER');

        // 5. StockAvailabilityService includes in_transit transfer in destination incoming (root-normalized & account-scoped)
        $availService = app(StockAvailabilityService::class);
        $destAvail = $availService->forPvas([$pva1, $pva2], (int) $tenantA['account']->id, $whB['root_id']);
        $this->assertEquals(8.0, (float) $destAvail[$pva1]['incoming']);
        $this->assertEquals(5.0, (float) $destAvail[$pva2]['incoming']);

        // source-stock reflects dest_incoming = 8 for pva1
        $ssAfterDispatch = $this->getJson("/api/transfers/source-stock?from_warehouse_id={$whA['root_id']}&to_warehouse_id={$whB['root_id']}")
            ->assertOk();
        $ssRow1After = collect($ssAfterDispatch->json('data'))->firstWhere('pva_id', $pva1);
        $this->assertEquals(8.0, (float) $ssRow1After['dest_incoming']);

        // Foreign tenant B sees 0 incoming for pva1 (account-scoped!)
        $foreignAvail = $availService->forPvas([$pva1], (int) $tenantB['account']->id, null);
        $this->assertEquals(0.0, (float) $foreignAvail[$pva1]['incoming']);

        // Cross-tenant isolation on all transfer endpoints
        $this->actAsTenant($tenantB);
        $this->getJson("/api/transfers/{$transferId}")->assertStatus(404);
        $this->putJson("/api/transfers/{$transferId}", ['description' => 'Hack'])->assertStatus(404);
        $this->postJson("/api/transfers/{$transferId}/dispatch")->assertStatus(404);
        $this->postJson("/api/transfers/{$transferId}/receive")->assertStatus(404);
        $this->postJson("/api/transfers/{$transferId}/cancel")->assertStatus(404);
        $this->deleteJson("/api/transfers/{$transferId}")->assertStatus(404);
        $this->getJson("/api/transfers/{$transferId}/print")->assertStatus(404);
        $this->getJson("/api/transfers/{$transferId}/inventory-pdf")->assertStatus(404);
        $this->getJson("/api/transfers/source-stock?from_warehouse_id={$whA['root_id']}")->assertStatus(422);
        $this->actAsTenant($tenantA);

        // 6. Receive transfer:
        //    - pva1: dispatched 8 -> received 6 usable, 1 damaged, 1 transit shortage
        //    - pva2: dispatched 5 -> received 0 usable, 3 damaged, 2 transit shortage (ZERO-USABLE SAFEGUARD!)
        $bisCalls = [];
        $bisMock = Mockery::mock(BackInStockTriggerService::class);
        $bisMock->shouldReceive('handleStockEntered')
            ->andReturnUsing(function (int $accountId, array $pvaIds, ?int $warehouseId) use (&$bisCalls) {
                $bisCalls[] = compact('accountId', 'pvaIds', 'warehouseId');
                return 0;
            });
        $this->app->instance(BackInStockTriggerService::class, $bisMock);

        $receiveRes = $this->postJson("/api/transfers/{$transferId}/receive", [
            'lines' => [
                ['pva_id' => $pva1, 'received_quantity' => 6, 'damaged_quantity' => 1, 'discrepancy_reason' => '1 torn box, 1 missing'],
                ['pva_id' => $pva2, 'received_quantity' => 0, 'damaged_quantity' => 3, 'discrepancy_reason' => '3 smashed, 2 lost'],
            ],
        ])->assertOk()->assertJsonPath('data.transfer_status', 'received');
        $this->flushAfterCommitCallbacks();

        // Destination normal rayon gets ONLY usable pva1=6; pva2=0 (no normal-rayon row created or incremented!)
        $this->assertEquals(6.0, $this->stockQty($whB['sellable_id'], $pva1));
        $this->assertEquals(0.0, $this->stockQty($whB['sellable_id'], $pva2));
        $this->assertFalse(
            WarehousePva::where(['warehouse_id' => $whB['sellable_id'], 'product_variation_attribute_id' => $pva2])->exists(),
            'Zero-usable line must skip normal-rayon mouve()'
        );

        // Destination quarantine rayon (nature=2) gets damaged pva1=1 and pva2=3
        $this->assertEquals(1.0, $this->stockQty($whB['quarantine_id'], $pva1));
        $this->assertEquals(3.0, $this->stockQty($whB['quarantine_id'], $pva2));
        $this->assertNotNull($receiveRes->json('data.discrepancy_mouvement_id'));

        // BackInStockTriggerService fired ONLY for usable pva1 (NEVER for zero-usable pva2!)
        $this->assertCount(1, $bisCalls);
        $this->assertSame([$pva1], $bisCalls[0]['pvaIds']);
        $this->assertSame($whB['sellable_id'], $bisCalls[0]['warehouseId']);

        // Transit shortages audited in stock_adjustments with event_type = 'transfer_shortage'
        $shortageRows = DB::table('stock_adjustments')
            ->where('account_id', $tenantA['account']->id)
            ->where('event_type', 'transfer_shortage')
            ->where('reference_id', $transferId)
            ->get()
            ->keyBy('product_variation_attribute_id');
        $this->assertCount(2, $shortageRows);
        $this->assertEquals(8.0, (float) $shortageRows[$pva1]->old_quantity);
        $this->assertEquals(7.0, (float) $shortageRows[$pva1]->new_quantity);
        $this->assertEquals(5.0, (float) $shortageRows[$pva2]->old_quantity);
        $this->assertEquals(3.0, (float) $shortageRows[$pva2]->new_quantity);

        // Destination incoming is now 0 after receipt
        $destAvailAfter = $availService->forPvas([$pva1, $pva2], (int) $tenantA['account']->id, $whB['root_id']);
        $this->assertEquals(0.0, (float) $destAvailAfter[$pva1]['incoming']);
        $this->assertEquals(0.0, (float) $destAvailAfter[$pva2]['incoming']);

        // Double-receive rejected (409 ALREADY_RECEIVED)
        $this->postJson("/api/transfers/{$transferId}/receive")
            ->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_RECEIVED');

        // Delete received transfer rejected (422)
        $this->deleteJson("/api/transfers/{$transferId}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CANNOT_DELETE_ACTIVE_TRANSFER');

        // 7. Null-safe PDFs (transfer slip & inventory PDF even without legacy inventories rows)
        $pdfRes = $this->getJson("/api/transfers/{$transferId}/print")->assertOk()->assertJsonPath('statut', 1);
        $this->assertStringStartsWith('%PDF-', base64_decode((string) $pdfRes->json('data')));

        $invPdfRes = $this->getJson("/api/transfers/{$transferId}/inventory-pdf")->assertOk()->assertJsonPath('statut', 1);
        $this->assertStringStartsWith('%PDF-', base64_decode((string) $invPdfRes->json('data')));
    }

    // =========================================================================
    // C-CW-3: StockGuard 422 + Override on Dispatch AND on Received Reversal
    //         (Normal + Quarantine), Cancel/Delete Guards, Analytics & Legacy
    // =========================================================================

    public function test_ccw3_stock_guard_dispatch_and_dual_rayon_reversal_analytics_and_legacy(): void
    {
        $tenant = $this->createTenant('TrfGuard');
        $this->actAsTenant($tenant);

        // Enable strict negative stock blocking with audited override
        $this->putJson('/api/catalog-tools/inventory-settings', [
            'block_negative_stock' => true,
            'allow_negative_stock_override' => true,
        ])->assertOk();

        $whA = $tenant['whA'];
        $whB = $tenant['whB'];

        $prod = $this->createProductWithPvas($tenant, ['title' => 'Guarded Transfer Item', 'cost_price' => 50.0]);
        $pvaId = $prod['pva_id'];
        $this->seedStock($whA['sellable_id'], $pvaId, 5);

        // 1. Dispatch exceeding source stock (5 available, 8 requested) -> 422 INSUFFICIENT_STOCK
        $draftRes = $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'lines' => [['pva_id' => $pvaId, 'quantity' => 8]],
        ])->assertStatus(201);
        $trf1Id = (int) $draftRes->json('data.id');

        $this->postJson("/api/transfers/{$trf1Id}/dispatch")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        // Override with force_negative_stock + override_reason -> succeeds & logs override
        $this->postJson("/api/transfers/{$trf1Id}/dispatch", [
            'force_negative_stock' => true,
            'override_reason' => 'Urgent store replenishment',
        ])->assertOk()->assertJsonPath('data.transfer_status', 'in_transit');

        $this->assertEquals(-3.0, $this->stockQty($whA['sellable_id'], $pvaId));
        $this->assertTrue(
            DB::table('stock_adjustments')
                ->where('account_id', $tenant['account']->id)
                ->where('event_type', 'negative_stock_override')
                ->where('reference_id', $trf1Id)
                ->exists()
        );

        // Cancel in_transit -> restores source stock back to 5, then delete succeeds
        $this->postJson("/api/transfers/{$trf1Id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.transfer_status', 'cancelled');
        $this->assertEquals(5.0, $this->stockQty($whA['sellable_id'], $pvaId));
        $this->deleteJson("/api/transfers/{$trf1Id}")->assertOk();

        // 2. Dual-rayon StockGuard on RECEIVED reversal (both destination normal & quarantine rayons!)
        $this->seedStock($whA['sellable_id'], $pvaId, 10);
        $trf2Id = (int) $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'dispatch_now' => true,
            'lines' => [['pva_id' => $pvaId, 'quantity' => 6]],
        ])->assertStatus(201)->json('data.id');

        // Receive 4 usable + 2 damaged
        $trf2Received = $this->postJson("/api/transfers/{$trf2Id}/receive", [
            'lines' => [['pva_id' => $pvaId, 'received_quantity' => 4, 'damaged_quantity' => 2]],
        ])->assertOk();
        $discMvtId = (int) $trf2Received->json('data.discrepancy_mouvement_id');

        $this->assertEquals(4.0, $this->stockQty($whA['sellable_id'], $pvaId));
        $this->assertEquals(4.0, $this->stockQty($whB['sellable_id'], $pvaId));
        $this->assertEquals(2.0, $this->stockQty($whB['quarantine_id'], $pvaId));

        // Consume destination NORMAL stock so normal rayon fails StockGuard (2 < 4)
        $this->seedStock($whB['sellable_id'], $pvaId, 2);
        $this->postJson("/api/transfers/{$trf2Id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        // Zero stock mutated on failed guard
        $this->assertEquals(4.0, $this->stockQty($whA['sellable_id'], $pvaId));
        $this->assertEquals(2.0, $this->stockQty($whB['quarantine_id'], $pvaId));

        // Restore destination normal to 4, but consume destination QUARANTINE to 1 (1 < 2) -> ALSO blocked!
        $this->seedStock($whB['sellable_id'], $pvaId, 4);
        $this->seedStock($whB['quarantine_id'], $pvaId, 1);
        $this->postJson("/api/transfers/{$trf2Id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        // Neither normal nor source changed when quarantine guard blocked!
        $this->assertEquals(4.0, $this->stockQty($whB['sellable_id'], $pvaId));
        $this->assertEquals(4.0, $this->stockQty($whA['sellable_id'], $pvaId));

        // Override reversal on quarantine shortage -> succeeds, deducts normal (4->0) & quarantine (1->-1),
        // restores source (4->10), deactivates discrepancy movement, logs override
        $this->postJson("/api/transfers/{$trf2Id}/cancel", [
            'force_negative_stock' => true,
            'override_reason' => 'Quarantine already scrapped',
        ])->assertOk()->assertJsonPath('data.transfer_status', 'cancelled');

        $this->assertEquals(10.0, $this->stockQty($whA['sellable_id'], $pvaId));
        $this->assertEquals(0.0, $this->stockQty($whB['sellable_id'], $pvaId));
        $this->assertEquals(-1.0, $this->stockQty($whB['quarantine_id'], $pvaId));
        $this->assertSame(0, (int) Mouvement::find($discMvtId)->statut);

        // 3. ProductAnalyticsController::movements() MUST NOT be inflated by draft, cancelled, or in_transit transfers
        $prodAnalytics = $this->createProductWithPvas($tenant, ['title' => 'Analytics Item', 'cost_price' => 20.0]);
        $aPva = $prodAnalytics['pva_id'];
        $this->seedStock($whA['sellable_id'], $aPva, 50);

        // Draft transfer (qty 10)
        $draftId = (int) $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'lines' => [['pva_id' => $aPva, 'quantity' => 10]],
        ])->assertStatus(201)->json('data.id');

        // Cancelled transfer (qty 7)
        $cancelId = (int) $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'lines' => [['pva_id' => $aPva, 'quantity' => 7]],
        ])->assertStatus(201)->json('data.id');
        $this->postJson("/api/transfers/{$cancelId}/cancel")->assertOk();

        // In-transit transfer (qty 9)
        $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'dispatch_now' => true,
            'lines' => [['pva_id' => $aPva, 'quantity' => 9]],
        ])->assertStatus(201);

        // Before any received transfer, total_transferred MUST be 0!
        $anResBefore = $this->getJson("/api/products/{$prodAnalytics['product_id']}/movements")->assertOk();
        $this->assertEquals(0.0, (float) $anResBefore->json('data.summary.total_transferred'));

        // Now create + dispatch + receive a transfer of qty 4 -> total_transferred MUST be exactly 4
        $rxId = (int) $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'dispatch_now' => true,
            'lines' => [['pva_id' => $aPva, 'quantity' => 4]],
        ])->assertStatus(201)->json('data.id');
        $this->postJson("/api/transfers/{$rxId}/receive")->assertOk();

        $anResAfter = $this->getJson("/api/products/{$prodAnalytics['product_id']}/movements")->assertOk();
        $this->assertEquals(4.0, (float) $anResAfter->json('data.summary.total_transferred'));

        // Delete draft transfer succeeds
        $this->deleteJson("/api/transfers/{$draftId}")->assertOk();

        // 4. Legacy /api/tranferts and /api/deplacements hardening (indexed payload + StockGuard 422)
        $this->seedStock($whA['sellable_id'], $aPva, 2);
        $this->postJson('/api/tranferts', [[
            'from_warehouse' => $whA['root_id'],
            'to_warehouse' => $whB['root_id'],
            'statut' => 1,
            'productVariationAttributes' => [['id' => $aPva, 'quantity' => 5]],
        ]])->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        $this->postJson('/api/deplacements', [[
            'from_warehouse' => $whA['root_id'],
            'to_warehouse' => $whB['root_id'],
            'statut' => 1,
            'productVariationAttributes' => [['id' => $aPva, 'quantity' => 2]],
        ]])->assertOk()->assertJsonPath('statut', 1);
        $this->assertEquals(0.0, $this->stockQty($whA['sellable_id'], $aPva));
    }

    // =========================================================================
    // C-CW-5: All 5 Scopes, Cost Fallbacks, Barcode Scan, Drift Detection (409),
    //         Atomic Adjustment Posting, StockGuard, BackInStock, Idempotency & PDF
    // =========================================================================

    public function test_ccw5_cycle_count_scopes_scan_drift_posting_guard_and_idempotency(): void
    {
        $tenantA = $this->createTenant('CcA');
        $tenantB = $this->createTenant('CcB');
        $this->actAsTenant($tenantA);

        $this->putJson('/api/catalog-tools/inventory-settings', [
            'block_negative_stock' => true,
            'allow_negative_stock_override' => true,
        ])->assertOk();

        $whA = $tenantA['whA'];

        // 3 products with distinct unit-cost fallbacks: WAC, product cost_price, supplier_pva
        $pWac = $this->createProductWithPvas($tenantA, ['title' => 'WAC Sneaker', 'cost_price' => 50.0], 1, ['barcode' => 'BC-WAC-001', 'wac_cost' => 75.5]);
        $pProd = $this->createProductWithPvas($tenantA, ['title' => 'ProdCost Hat', 'cost_price' => 33.25], 1, ['barcode' => 'BC-PRD-002']);
        $pSup = $this->createProductWithPvas($tenantA, ['title' => 'SupCost Bag', 'cost_price' => null], 1, ['barcode' => 'BC-SUP-003']);
        $pForeign = $this->createProductWithPvas($tenantB, ['title' => 'Foreign CC Item'], 1, ['barcode' => 'BC-FRN-999']);

        SupplierPva::create([
            'supplier_id' => $tenantA['supplier']->id,
            'product_variation_attribute_id' => $pSup['pva_id'],
            'price' => 42.0,
            'statut' => 1,
            'account_id' => $tenantA['account']->id,
        ]);

        // Attach pWac to category, pProd to brand
        $catId = $this->createTaxonomy($tenantA, 'Sneakers');
        DB::table('taxonomy_product')->insert([
            'account_product_id' => $pWac['account_product_id'],
            'taxonomy_id' => $catId,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_brand_source')->insert([
            'product_id' => $pProd['product_id'],
            'brand_source_id' => $tenantA['brandSourceId'],
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Seed sellable stock (and quarantine stock that MUST be excluded from expected_quantity!)
        $this->seedStock($whA['sellable_id'], $pWac['pva_id'], 10);
        $this->seedStock($whA['quarantine_id'], $pWac['pva_id'], 50); // excluded!
        $this->seedStock($whA['sellable_id'], $pProd['pva_id'], 0);   // 0 -> >0 tests BackInStockTriggerService
        $this->seedStock($whA['sellable_id'], $pSup['pva_id'], 6);

        // 1. Scope: category
        $catSession = $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'category',
            'category_ids' => [$catId],
        ])->assertStatus(201);
        $this->assertCount(1, $catSession->json('data.lines'));
        $this->assertSame($pWac['pva_id'], (int) $catSession->json('data.lines.0.pva_id'));
        $this->assertEquals(10.0, (float) $catSession->json('data.lines.0.expected_quantity')); // excludes quarantine 50!
        $this->assertEquals(75.5, (float) $catSession->json('data.lines.0.unit_cost'));
        $this->assertSame('wac', $catSession->json('data.lines.0.cost_source'));

        // 2. Scope: brand
        $brandSession = $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'brand',
            'brand_ids' => [$tenantA['brand']->id],
        ])->assertStatus(201);
        $this->assertCount(1, $brandSession->json('data.lines'));
        $this->assertSame($pProd['pva_id'], (int) $brandSession->json('data.lines.0.pva_id'));
        $this->assertEquals(33.25, (float) $brandSession->json('data.lines.0.unit_cost'));
        $this->assertSame('product', $brandSession->json('data.lines.0.cost_source'));

        // 3. Scope: selected
        $selSession = $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'selected',
            'pva_ids' => [$pSup['pva_id']],
        ])->assertStatus(201);
        $this->assertCount(1, $selSession->json('data.lines'));
        $this->assertEquals(42.0, (float) $selSession->json('data.lines.0.unit_cost'));
        $this->assertSame('supplier', $selSession->json('data.lines.0.cost_source'));

        // 4. Scope: barcode (starts empty, scans add dynamically with added_on_scan = true)
        $bcSessionRes = $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'barcode',
            'notes' => 'Shelf A barcode sweep',
        ])->assertStatus(201);
        $bcSessionId = (int) $bcSessionRes->json('data.id');
        $this->assertCount(0, $bcSessionRes->json('data.lines'));

        // Scan adds line dynamically (added_on_scan = true)
        $scan1 = $this->postJson("/api/cycle-counts/{$bcSessionId}/scan", [
            'code' => 'BC-SUP-003',
            'mode' => 'increment',
            'quantity' => 2,
        ])->assertOk();
        $this->assertTrue((bool) $scan1->json('data.added_on_scan'));
        $this->assertEquals(2.0, (float) $scan1->json('data.line.counted_quantity'));

        // Second scan increments existing line (added_on_scan = false)
        $scan2 = $this->postJson("/api/cycle-counts/{$bcSessionId}/scan", [
            'code' => 'BC-SUP-003',
            'mode' => 'increment',
            'quantity' => 3,
        ])->assertOk();
        $this->assertFalse((bool) $scan2->json('data.added_on_scan'));
        $this->assertEquals(5.0, (float) $scan2->json('data.line.counted_quantity'));

        // Foreign tenant barcode -> 404 BARCODE_NOT_FOUND
        $this->postJson("/api/cycle-counts/{$bcSessionId}/scan", [
            'code' => 'BC-FRN-999',
        ])->assertStatus(404)->assertJsonPath('code', 'BARCODE_NOT_FOUND');

        // Cancel barcode session cleanly
        $this->postJson("/api/cycle-counts/{$bcSessionId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        // 5. Scope: all -> full workflow with LIVE-STOCK DRIFT DETECTION (409), posting & BackInStock
        $allRes = $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'all',
            'notes' => 'Full warehouse count',
        ])->assertStatus(201);
        $sessionId = (int) $allRes->json('data.id');
        $this->assertCount(3, $allRes->json('data.lines'));

        // Cross-tenant isolation on all cycle-count endpoints
        $this->actAsTenant($tenantB);
        $this->getJson("/api/cycle-counts/{$sessionId}")->assertStatus(404);
        $this->putJson("/api/cycle-counts/{$sessionId}/lines", ['lines' => [['pva_id' => $pWac['pva_id'], 'counted_quantity' => 1]]])->assertStatus(404);
        $this->postJson("/api/cycle-counts/{$sessionId}/scan", ['code' => 'BC-WAC-001'])->assertStatus(404);
        $this->postJson("/api/cycle-counts/{$sessionId}/review", ['ready' => true])->assertStatus(404);
        $this->postJson("/api/cycle-counts/{$sessionId}/approve")->assertStatus(404);
        $this->postJson("/api/cycle-counts/{$sessionId}/cancel")->assertStatus(404);
        $this->getJson("/api/cycle-counts/{$sessionId}/print")->assertStatus(404);
        $this->postJson('/api/cycle-counts', ['warehouse_id' => $whA['root_id'], 'scope_type' => 'all'])->assertStatus(422);
        $this->actAsTenant($tenantA);

        // Save counted quantities:
        // - pWac: expected 10, counted 7 (shortage)
        // - pProd: expected 0, counted 4 (overage: 0 -> 4 triggers BackInStockTriggerService!)
        // - pSup: expected 6, counted 6 (match)
        $this->putJson("/api/cycle-counts/{$sessionId}/lines", [
            'lines' => [
                ['pva_id' => $pWac['pva_id'], 'counted_quantity' => 7, 'reason' => 'Missing on shelf'],
                ['pva_id' => $pProd['pva_id'], 'counted_quantity' => 4, 'reason' => 'Found extra box'],
                ['pva_id' => $pSup['pva_id'], 'counted_quantity' => 6],
            ],
        ])->assertOk();

        // Mark ready for review
        $this->postJson("/api/cycle-counts/{$sessionId}/review", ['ready' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'review');

        // SIMULATE LIVE-STOCK DRIFT: pWac live stock moves from 10 -> 12 while counting was in progress!
        $this->seedStock($whA['sellable_id'], $pWac['pva_id'], 12);

        // Approve WITHOUT acknowledge_drift -> 409 STOCK_DRIFT_DETECTED (zero writes, session stays in review!)
        $driftRes = $this->postJson("/api/cycle-counts/{$sessionId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('code', 'STOCK_DRIFT_DETECTED');

        $drifted = $driftRes->json('drifted_lines');
        $this->assertCount(1, $drifted);
        $this->assertSame($pWac['pva_id'], (int) $drifted[0]['pva_id']);
        $this->assertEquals(10.0, (float) $drifted[0]['expected_quantity']);
        $this->assertEquals(12.0, (float) $drifted[0]['live_stock']);
        $this->assertEquals(7.0, (float) $drifted[0]['counted_quantity']);
        $this->assertEquals(-5.0, (float) $drifted[0]['posted_delta']); // 7 - 12 = -5!

        // Confirm zero stock writes on 409 rollback
        $this->assertEquals(12.0, $this->stockQty($whA['sellable_id'], $pWac['pva_id']));
        $this->assertEquals(0.0, $this->stockQty($whA['sellable_id'], $pProd['pva_id']));
        $this->assertSame('review', CycleCountSession::find($sessionId)->status);

        // Now approve WITH acknowledge_drift = true!
        $bisCalls = [];
        $bisMock = Mockery::mock(BackInStockTriggerService::class);
        $bisMock->shouldReceive('handleStockEntered')
            ->andReturnUsing(function (int $accountId, array $pvaIds, ?int $warehouseId) use (&$bisCalls) {
                $bisCalls[] = compact('accountId', 'pvaIds', 'warehouseId');
                return 0;
            });
        $this->app->instance(BackInStockTriggerService::class, $bisMock);

        $approveRes = $this->postJson("/api/cycle-counts/{$sessionId}/approve", [
            'acknowledge_drift' => true,
        ])->assertOk()->assertJsonPath('data.status', 'posted');
        $this->flushAfterCommitCallbacks();

        // Verify posted_delta = counted - live_stock so stock_after_post == counted_quantity!
        $this->assertEquals(7.0, $this->stockQty($whA['sellable_id'], $pWac['pva_id']));
        $this->assertEquals(4.0, $this->stockQty($whA['sellable_id'], $pProd['pva_id']));
        $this->assertEquals(6.0, $this->stockQty($whA['sellable_id'], $pSup['pva_id']));

        $wacLine = CycleCountLine::where(['session_id' => $sessionId, 'product_variation_attribute_id' => $pWac['pva_id']])->first();
        $this->assertEquals(12.0, (float) $wacLine->stock_before_post);
        $this->assertEquals(-5.0, (float) $wacLine->posted_delta);
        $this->assertEquals(7.0, (float) $wacLine->stock_after_post);

        // Atomic MouvementType::ADJUSTMENT (7) created for both IN and OUT
        $inMvtId = (int) $approveRes->json('data.posted_mouvement_in_id');
        $outMvtId = (int) $approveRes->json('data.posted_mouvement_out_id');
        $this->assertGreaterThan(0, $inMvtId);
        $this->assertGreaterThan(0, $outMvtId);
        $this->assertSame(MouvementType::ADJUSTMENT, (int) Mouvement::find($inMvtId)->mouvement_type_id);
        $this->assertSame(MouvementType::ADJUSTMENT, (int) Mouvement::find($outMvtId)->mouvement_type_id);

        // stock_adjustments audit rows written with event_type = 'cycle_count'
        $ccAudits = DB::table('stock_adjustments')
            ->where('account_id', $tenantA['account']->id)
            ->where('event_type', 'cycle_count')
            ->where('reference_id', $sessionId)
            ->get()
            ->keyBy('product_variation_attribute_id');
        $this->assertCount(2, $ccAudits); // pWac (-5) and pProd (+4); pSup had 0 delta
        $this->assertEquals(12.0, (float) $ccAudits[$pWac['pva_id']]->old_quantity);
        $this->assertEquals(7.0, (float) $ccAudits[$pWac['pva_id']]->new_quantity);
        $this->assertEquals(0.0, (float) $ccAudits[$pProd['pva_id']]->old_quantity);
        $this->assertEquals(4.0, (float) $ccAudits[$pProd['pva_id']]->new_quantity);

        // BackInStockTriggerService fired ONLY for pProd (0 -> 4)
        $this->assertCount(1, $bisCalls);
        $this->assertSame([$pProd['pva_id']], $bisCalls[0]['pvaIds']);
        $this->assertSame($whA['sellable_id'], $bisCalls[0]['warehouseId']);

        // Idempotency: double-posting rejected with 409 ALREADY_POSTED
        $this->postJson("/api/cycle-counts/{$sessionId}/approve", ['acknowledge_drift' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_POSTED');

        // Cannot cancel posted session (409 ALREADY_POSTED)
        $this->postJson("/api/cycle-counts/{$sessionId}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_POSTED');

        // Printable PDF returns valid base64 PDF
        $ccPdf = $this->getJson("/api/cycle-counts/{$sessionId}/print")->assertOk()->assertJsonPath('statut', 1);
        $this->assertStringStartsWith('%PDF-', base64_decode((string) $ccPdf->json('data')));

        // 6. StockGuard 422 + audited override on negative delta exceeding available stock
        $guardSessId = (int) $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'selected',
            'pva_ids' => [$pSup['pva_id']],
        ])->assertStatus(201)->json('data.id');

        // Force a negative counted target at DB level so requested out-delta (8) exceeds live available (6)
        CycleCountLine::where(['session_id' => $guardSessId, 'product_variation_attribute_id' => $pSup['pva_id']])
            ->update(['counted_quantity' => -2, 'variance_quantity' => -8]);

        $this->postJson("/api/cycle-counts/{$guardSessId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->assertEquals(6.0, $this->stockQty($whA['sellable_id'], $pSup['pva_id']));

        $this->postJson("/api/cycle-counts/{$guardSessId}/approve", [
            'force_negative_stock' => true,
            'override_reason' => 'Audit deficit reconciliation',
        ])->assertOk()->assertJsonPath('data.status', 'posted');

        $this->assertEquals(-2.0, $this->stockQty($whA['sellable_id'], $pSup['pva_id']));
        $this->assertTrue(
            DB::table('stock_adjustments')
                ->where('account_id', $tenantA['account']->id)
                ->where('event_type', 'negative_stock_override')
                ->where('reference_id', $guardSessId)
                ->exists()
        );
    }

    // =========================================================================
    // RBAC: inventory.view (manager) vs inventory.manage (admin) for C-CW-3 & C-CW-5
    // =========================================================================

    public function test_ccw3_and_ccw5_rbac_inventory_view_vs_inventory_manage(): void
    {
        $admin = $this->createTenant('RbacAdmin', 'admin');
        $viewer = $this->addUserToTenant($admin, 'manager', 'RbacViewer'); // has inventory.view, NOT inventory.manage

        $whA = $admin['whA'];
        $whB = $admin['whB'];
        $prod = $this->createProductWithPvas($admin, ['title' => 'RBAC Item', 'cost_price' => 25.0]);
        $this->seedStock($whA['sellable_id'], $prod['pva_id'], 15);

        // Seed 1 transfer and 1 cycle count session as admin (inventory.manage)
        $this->actAsTenant($admin);
        $transferId = (int) $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'lines' => [['pva_id' => $prod['pva_id'], 'quantity' => 3]],
        ])->assertStatus(201)->json('data.id');

        $ccId = (int) $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'selected',
            'pva_ids' => [$prod['pva_id']],
        ])->assertStatus(201)->json('data.id');

        // Switch to manager (inventory.view ONLY)
        $this->actAsTenant($viewer);

        // Allowed reads & PDFs (200)
        $this->getJson('/api/transfers')->assertOk();
        $this->getJson("/api/transfers/source-stock?from_warehouse_id={$whA['root_id']}")->assertOk();
        $this->getJson("/api/transfers/{$transferId}")->assertOk();
        $this->getJson("/api/transfers/{$transferId}/print")->assertOk();
        $this->getJson("/api/transfers/{$transferId}/inventory-pdf")->assertOk();
        $this->getJson('/api/cycle-counts')->assertOk();
        $this->getJson("/api/cycle-counts/{$ccId}")->assertOk();
        $this->getJson("/api/cycle-counts/{$ccId}/print")->assertOk();

        // Denied mutations (403)
        $this->postJson('/api/transfers', [
            'from_warehouse_id' => $whA['root_id'],
            'to_warehouse_id' => $whB['root_id'],
            'lines' => [['pva_id' => $prod['pva_id'], 'quantity' => 1]],
        ])->assertStatus(403);
        $this->putJson("/api/transfers/{$transferId}", ['description' => 'Forbidden'])->assertStatus(403);
        $this->postJson("/api/transfers/{$transferId}/dispatch")->assertStatus(403);
        $this->postJson("/api/transfers/{$transferId}/receive")->assertStatus(403);
        $this->postJson("/api/transfers/{$transferId}/cancel")->assertStatus(403);
        $this->deleteJson("/api/transfers/{$transferId}")->assertStatus(403);

        $this->postJson('/api/cycle-counts', [
            'warehouse_id' => $whA['root_id'],
            'scope_type' => 'all',
        ])->assertStatus(403);
        $this->putJson("/api/cycle-counts/{$ccId}/lines", [
            'lines' => [['pva_id' => $prod['pva_id'], 'counted_quantity' => 10]],
        ])->assertStatus(403);
        $this->postJson("/api/cycle-counts/{$ccId}/scan", ['code' => 'ANY'])->assertStatus(403);
        $this->postJson("/api/cycle-counts/{$ccId}/review", ['ready' => true])->assertStatus(403);
        $this->postJson("/api/cycle-counts/{$ccId}/approve")->assertStatus(403);
        $this->postJson("/api/cycle-counts/{$ccId}/cancel")->assertStatus(403);
    }
}

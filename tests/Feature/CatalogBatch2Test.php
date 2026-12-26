<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\Carrier;
use App\Models\City;
use App\Models\Collector;
use App\Models\Customer;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Pickup;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\Role;
use App\Models\Source;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderPva;
use App\Models\SupplierPva;
use App\Models\SupplierReceipt;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Services\InventoryCostService;
use App\Services\StockAvailabilityService;
use App\Services\StockMovementService;
use App\Services\SupplierProcurementService;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class CatalogBatch2Test extends TestCase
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

    private function createTenant(string $label = 'A', string $roleName = 'admin'): array
    {
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'Catalog2',
            'lastname' => $label,
            'name' => 'Catalog2 ' . $label,
            'email' => "cb2-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $account = Account::create([
            'title' => 'CB2 Account ' . $suffix,
            'name' => 'CB2 Account ' . $suffix,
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

        $rootWarehouseId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'WH-' . substr(uniqid(), -6),
            'title' => 'Root WH ' . $suffix,
            'account_id' => $account->id,
            'warehouse_id' => null,
            'warehouse_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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
            'warehouseId' => $rootWarehouseId,
            'supplier' => $supplier,
            'cityId' => $cityId,
            'paymentTypeId' => $paymentTypeId,
            'paymentMethodId' => $paymentMethodId,
        ];
    }

    private function createMemberWithRole(array $tenant, string $roleName, string $label = 'Sub'): array
    {
        $suffix = $label . '-' . uniqid();
        $user = User::create([
            'firstname' => 'Member',
            'lastname' => $label,
            'name' => 'Member ' . $label,
            'email' => "cb2-member-{$suffix}@example.test",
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

        return array_merge($tenant, [
            'user' => $user,
            'accountUser' => $accountUser,
        ]);
    }

    private function actAsTenant(array $tenant): void
    {
        AccountContext::flush();
        Passport::actingAs($tenant['user'], [], 'api');
        $this->actingAs($tenant['user'], 'api');
    }

    private function createProductWithPvas(
        array $tenant,
        array $productOverrides = [],
        int $variationCount = 1,
        ?float $retailPrice = null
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

        DB::table('account_product')->insert([
            'account_id' => $tenant['account']->id,
            'product_id' => $productId,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($retailPrice !== null) {
            $offer = Offer::create([
                'code' => 'OFR-' . substr(uniqid(), -6),
                'title' => 'Offer ' . $suffix,
                'price' => $retailPrice,
                'account_id' => $tenant['account']->id,
                'offer_type_id' => 1,
                'statut' => 1,
            ]);
            DB::table('offerables')->insert([
                'offer_id' => $offer->id,
                'offerable_type' => Product::class,
                'offerable_id' => $productId,
                'account_user_id' => $tenant['accountUser']->id,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $baseVaId = DB::table('variation_attributes')->value('id');
        if (! $baseVaId) {
            $baseVaId = DB::table('variation_attributes')->insertGetId([
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $pvaIds = [];
        for ($i = 0; $i < $variationCount; $i++) {
            $pvaIds[] = (int) DB::table('product_variation_attribute')->insertGetId([
                'account_id' => $tenant['account']->id,
                'code' => 'PVA-' . $suffix . '-' . $i,
                'product_id' => $productId,
                'variation_attribute_id' => $baseVaId,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return [
            'product_id' => $productId,
            'pva_ids' => $pvaIds,
            'pva_id' => $pvaIds[0],
        ];
    }

    private function makeOrder(array $tenant, Customer $customer, array $overrides = []): Order
    {
        return AccountContext::run($tenant['account']->id, function () use ($tenant, $customer, $overrides) {
            return Order::create(array_merge([
                'code' => 'CB2-' . strtoupper(uniqid()),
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

    private function addOrderLine(Order $order, int $accountUserId, int $pvaId, float $price, int $qty, ?int $statusId = null): OrderPva
    {
        return OrderPva::create([
            'order_id' => $order->id,
            'account_user_id' => $accountUserId,
            'product_variation_attribute_id' => $pvaId,
            'price' => $price,
            'realprice' => $price,
            'initial_price' => $price,
            'quantity' => $qty,
            'order_status_id' => $statusId ?? $order->order_status_id,
        ]);
    }

    private function createPartitionAndRayons(int $accountId, int $rootWarehouseId, string $suffix = '1'): array
    {
        $partitionId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'PT-' . substr(uniqid(), -5) . $suffix,
            'title' => 'Partition ' . $suffix,
            'account_id' => $accountId,
            'warehouse_id' => $rootWarehouseId,
            'warehouse_type_id' => 2,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sellableRayonId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'RY-' . substr(uniqid(), -5) . $suffix,
            'title' => 'Rayon Normale ' . $suffix,
            'account_id' => $accountId,
            'warehouse_id' => $partitionId,
            'warehouse_type_id' => 3,
            'warehouse_nature_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $quarantineRayonId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'RQ-' . substr(uniqid(), -5) . $suffix,
            'title' => 'Rayon Quarantaine ' . $suffix,
            'account_id' => $accountId,
            'warehouse_id' => $partitionId,
            'warehouse_type_id' => 3,
            'warehouse_nature_id' => 2,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'partition_id' => $partitionId,
            'sellable_rayon_id' => $sellableRayonId,
            'quarantine_rayon_id' => $quarantineRayonId,
        ];
    }

    public function test_ccw1_inventory_settings_stock_guard_overrides_audit_and_warehouse_rollup(): void
    {
        $tenant = $this->createTenant('CCW1');
        $this->actAsTenant($tenant);

        $accountId = (int) $tenant['account']->id;
        $auId = (int) $tenant['accountUser']->id;
        $rootWh = $tenant['warehouseId'];
        $hierarchy = $this->createPartitionAndRayons($accountId, $rootWh, 'A');
        $sellableRayon = $hierarchy['sellable_rayon_id'];
        $quarantineRayon = $hierarchy['quarantine_rayon_id'];

        // 1. Default inventory settings endpoint & persistence
        $this->getJson('/api/catalog-tools/inventory-settings')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.allow_negative_stock_override', true)
            ->assertJsonPath('data.default_low_stock_threshold', (int) config('inventory.default_low_stock_threshold', 10));

        $this->putJson('/api/catalog-tools/inventory-settings', [
            'block_negative_stock' => true,
            'allow_negative_stock_override' => true,
            'default_low_stock_threshold' => 14,
        ])->assertOk()
            ->assertJsonPath('data.block_negative_stock', true)
            ->assertJsonPath('data.allow_negative_stock_override', true)
            ->assertJsonPath('data.default_low_stock_threshold', 14);

        // Non-inventory.manage member cannot PUT inventory-settings (RBAC rule before catalog-tools*)
        $viewerTenant = $this->createMemberWithRole($tenant, 'agent', 'Viewer');
        $this->actAsTenant($viewerTenant);
        $this->putJson('/api/catalog-tools/inventory-settings', [
            'block_negative_stock' => false,
        ])->assertStatus(403);

        // Back to admin
        $this->actAsTenant($tenant);

        $prod = $this->createProductWithPvas($tenant, ['title' => 'CCW1 Guarded Product']);
        $pvaId = $prod['pva_id'];

        $whPva = WarehousePva::create([
            'warehouse_id' => $sellableRayon,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 5,
            'statut' => 1,
        ]);

        // Quarantine rayon stock must NOT roll up into root warehouse sellable stock
        WarehousePva::create([
            'warehouse_id' => $quarantineRayon,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 40,
            'statut' => 1,
        ]);
        // Partition stock DOES roll up into root warehouse
        WarehousePva::create([
            'warehouse_id' => $hierarchy['partition_id'],
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 3,
            'statut' => 1,
        ]);

        // 2. Root warehouse index rolls up partition (3) + sellable rayon (5) = 8, excluding quarantine (40)
        $whIndexRes = $this->getJson('/api/warehouses?pagination[per_page]=50&pagination[current_page]=0')->assertOk();
        $whRow = collect($whIndexRes->json('data'))->firstWhere('id', $rootWh);
        $this->assertNotNull($whRow);
        $whProd = collect($whRow['products'])->firstWhere('product_id', $prod['product_id']);
        $this->assertNotNull($whProd);
        $this->assertEquals(8.0, (float) $whProd['productVariations'][0]['quantity']);

        // 3. ExitslipController::store() blocked with structured 422 INSUFFICIENT_STOCK and full rollback
        $beforeMvtCount = Mouvement::count();
        $exitBlocked = $this->postJson('/api/exitslips', [
            'from_warehouse' => $rootWh,
            'statut' => 1,
            'description' => 'Over-exit test',
            'productVariationAttributes' => [['id' => $pvaId, 'quantity' => 8]],
        ])->assertStatus(422)
            ->assertJsonPath('statut', 0)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('can_override', true);

        $shortage = $exitBlocked->json('shortages.0');
        $this->assertSame($sellableRayon, (int) $shortage['warehouse_id']);
        $this->assertSame($pvaId, (int) $shortage['pva_id']);
        $this->assertEquals(5.0, (float) $shortage['available']);
        $this->assertEquals(8.0, (float) $shortage['requested']);
        $this->assertEquals(3.0, (float) $shortage['deficit']);
        $this->assertSame($beforeMvtCount, Mouvement::count());
        $this->assertEquals(5.0, (float) $whPva->fresh()->quantity);

        // 4. SAFEGUARD 1: force_negative_stock=true without non-empty override_reason fails with 422 ValidationException
        $this->postJson('/api/exitslips', [
            'from_warehouse' => $rootWh,
            'statut' => 1,
            'force_negative_stock' => true,
            'override_reason' => '   ',
            'productVariationAttributes' => [['id' => $pvaId, 'quantity' => 8]],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['override_reason']);
        $this->assertEquals(5.0, (float) $whPva->fresh()->quantity);

        // 5. Override blocked when allow_negative_stock_override is disabled
        $this->putJson('/api/catalog-tools/inventory-settings', [
            'allow_negative_stock_override' => false,
        ])->assertOk();

        $this->postJson('/api/exitslips', [
            'from_warehouse' => $rootWh,
            'statut' => 1,
            'force_negative_stock' => true,
            'override_reason' => 'Urgent VIP dispatch',
            'productVariationAttributes' => [['id' => $pvaId, 'quantity' => 8]],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('can_override', false);
        $this->assertEquals(5.0, (float) $whPva->fresh()->quantity);

        // Re-enable override and execute authorized override with non-empty reason
        $this->putJson('/api/catalog-tools/inventory-settings', [
            'allow_negative_stock_override' => true,
        ])->assertOk();

        $overrideRes = $this->postJson('/api/exitslips', [
            'from_warehouse' => $rootWh,
            'statut' => 1,
            'force_negative_stock' => true,
            'override_reason' => 'Urgent VIP dispatch',
            'productVariationAttributes' => [['id' => $pvaId, 'quantity' => 8]],
        ])->assertStatus(201);

        $createdExitslipId = (int) ($overrideRes->json('id') ?? $overrideRes->json('data.id') ?? $overrideRes->json('data.0.id'));
        $this->assertGreaterThan(0, $createdExitslipId);
        $this->assertEquals(-3.0, (float) $whPva->fresh()->quantity);

        $auditRow = DB::table('stock_adjustments')
            ->where('account_id', $accountId)
            ->where('product_variation_attribute_id', $pvaId)
            ->where('event_type', 'negative_stock_override')
            ->latest('id')
            ->first();
        $this->assertNotNull($auditRow);
        $this->assertSame(Mouvement::class, $auditRow->reference_type);
        $this->assertSame($createdExitslipId, (int) $auditRow->reference_id);
        $this->assertEquals(5.0, (float) $auditRow->old_quantity);
        $this->assertEquals(-3.0, (float) $auditRow->new_quantity);
        $this->assertSame('Urgent VIP dispatch', $auditRow->reason);

        // ProductAnalyticsController::movements surfaces negative_stock_override label
        $movRes = $this->getJson("/api/products/{$prod['product_id']}/movements")->assertOk();
        $overrideMov = collect($movRes->json('data.items'))
            ->firstWhere('event_type', 'negative_stock_override');
        $this->assertNotNull($overrideMov);
        $this->assertSame('Forçage stock négatif', $overrideMov['type_label']);

        // 6. ExitslipController::update() rollback + StockGuard atomicity
        // Currently exitslip holds qty 8 and stock is -3 (rolling back gives +5). Updating to qty 10 without override must 422 & preserve -3.
        $this->putJson("/api/exitslips/{$createdExitslipId}", [[
            'id' => $createdExitslipId,
            'from_warehouse' => $rootWh,
            'statut' => 1,
            'productVariationAttributes' => [['id' => $pvaId, 'quantity' => 10]],
        ]])->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->assertEquals(-3.0, (float) $whPva->fresh()->quantity);

        // Updating to qty 3 succeeds -> stock = 5 - 3 = 2
        $this->putJson("/api/exitslips/{$createdExitslipId}", [[
            'id' => $createdExitslipId,
            'from_warehouse' => $rootWh,
            'statut' => 1,
            'productVariationAttributes' => [['id' => $pvaId, 'quantity' => 3]],
        ]])->assertOk()->assertJsonPath('statut', 1);
        $this->assertEquals(2.0, (float) $whPva->fresh()->quantity);

        // 7. CatalogStockService::adjust() blocks negative adjustment when guard is enabled
        $this->postJson('/api/catalog-tools/stock-adjust', [
            'warehouse_pva_id' => $whPva->id,
            'quantity' => -1,
            'reason' => 'Manual drop below zero',
        ])->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->assertEquals(2.0, (float) $whPva->fresh()->quantity);

        // 8. PickupController::store() blocks on insufficient stock and rolls back Pickup creation
        $customer = Customer::create(['name' => 'CCW1 Customer', 'account_id' => $accountId]);
        $order = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::CONFIRMED,
            'warehouse_id' => $rootWh,
        ]);
        $this->addOrderLine($order, $auId, $pvaId, 100, 6, OrderStatus::CONFIRMED);

        $carrier = Carrier::create([
            'code' => 'CAR-' . substr(uniqid(), -5),
            'title' => 'Test Carrier',
            'account_id' => $accountId,
            'statut' => 1,
        ]);
        $collectorId = (int) DB::table('collectors')->insertGetId([
            'name' => 'Test Collector',
            'carrier_id' => $carrier->id,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $beforePickupCount = Pickup::count();
        $this->postJson('/api/pickups', [[
            'warehouse_id' => $rootWh,
            'carrier_id' => $carrier->id,
            'collector_id' => $collectorId,
            'statut' => 1,
            'orders' => [$order->id],
        ]])->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->assertSame($beforePickupCount, Pickup::count());
        $this->assertNull($order->fresh()->pickup_id);

        // 9. SupplierReceipt unvalidation blocked when stock was already consumed below receipt qty
        $receipt = SupplierReceipt::create([
            'code' => 'RCUG' . substr(uniqid(), -5),
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $rootWh,
            'account_user_id' => $auId,
            'statut' => SupplierReceipt::STATUS_DRAFT,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $receipt->id,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 10,
            'received_quantity' => 0,
            'cancelled_quantity' => 0,
            'hors_commande_quantity' => 0,
            'price' => 40,
            'sop_type_id' => 1,
            'statut' => 1,
            'account_user_id' => $auId,
        ]);

        $this->postJson("/api/supplier_receipts/{$receipt->id}/validate")->assertOk();
        $this->assertEquals(12.0, (float) $whPva->fresh()->quantity);

        // Consume 5 units so only 7 remain (unvalidating 10 would drop to -3)
        DB::table('warehouse_pva')->where('id', $whPva->id)->update(['quantity' => 7]);

        $this->postJson("/api/supplier_receipts/{$receipt->id}/unvalidate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->assertSame(SupplierReceipt::STATUS_VALIDATED, (int) $receipt->fresh()->statut);
        $this->assertEquals(7.0, (float) $whPva->fresh()->quantity);

        // Unvalidating with authorized override + reason succeeds
        $this->postJson("/api/supplier_receipts/{$receipt->id}/unvalidate", [
            'force_negative_stock' => true,
            'override_reason' => 'Duplicate supplier invoice reversal',
        ])->assertOk()->assertJsonPath('statut', 1);
        $this->assertSame(SupplierReceipt::STATUS_DRAFT, (int) $receipt->fresh()->statut);
        $this->assertEquals(-3.0, (float) $whPva->fresh()->quantity);
    }

    public function test_ccw2_stock_availability_null_warehouse_orders_alerts_thresholds_and_no_n_plus_1(): void
    {
        $tenant = $this->createTenant('CCW2');
        $this->actAsTenant($tenant);

        $accountId = (int) $tenant['account']->id;
        $auId = (int) $tenant['accountUser']->id;
        $root1 = $tenant['warehouseId'];
        $h1 = $this->createPartitionAndRayons($accountId, $root1, '1');

        $root2 = (int) DB::table('warehouses')->insertGetId([
            'code' => 'WH2-' . substr(uniqid(), -6),
            'title' => 'Root WH 2',
            'account_id' => $accountId,
            'warehouse_id' => null,
            'warehouse_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $h2 = $this->createPartitionAndRayons($accountId, $root2, '2');

        // Set account default low stock threshold = 12
        $this->putJson('/api/catalog-tools/inventory-settings', [
            'default_low_stock_threshold' => 12,
        ])->assertOk();

        // Product 1 with 2 variations:
        // pva1 has variation-level low_stock_threshold = 20 (overrides product threshold 5 and account default 12)
        // pva2 has null variation threshold (inherits product threshold 5)
        $prod1 = $this->createProductWithPvas($tenant, ['title' => 'CCW2 Main Product', 'low_stock_threshold' => 5], 2);
        $pva1 = $prod1['pva_ids'][0];
        $pva2 = $prod1['pva_ids'][1];
        DB::table('product_variation_attribute')->where('id', $pva1)->update(['low_stock_threshold' => 20]);

        // Product 2 & 3 for N+1 batching check on ProductController::index
        $prod2 = $this->createProductWithPvas($tenant, ['title' => 'CCW2 Second Product'], 2);
        $prod3 = $this->createProductWithPvas($tenant, ['title' => 'CCW2 Third Product'], 2);

        // Stock for pva1:
        // root1 sellable rayon = 10, root1 quarantine rayon = 50 (EXCLUDED!), root2 sellable rayon = 6 => total sellable on_hand = 16
        WarehousePva::create(['warehouse_id' => $h1['sellable_rayon_id'], 'product_variation_attribute_id' => $pva1, 'quantity' => 10, 'statut' => 1]);
        WarehousePva::create(['warehouse_id' => $h1['quarantine_rayon_id'], 'product_variation_attribute_id' => $pva1, 'quantity' => 50, 'statut' => 1]);
        WarehousePva::create(['warehouse_id' => $h2['sellable_rayon_id'], 'product_variation_attribute_id' => $pva1, 'quantity' => 6, 'statut' => 1]);

        // Stock for pva2: 8 (above product threshold 5 -> should NOT alert)
        WarehousePva::create(['warehouse_id' => $h1['sellable_rayon_id'], 'product_variation_attribute_id' => $pva2, 'quantity' => 8, 'statut' => 1]);

        // Orders on pva1:
        $customer = Customer::create(['name' => 'CCW2 Client', 'account_id' => $accountId]);

        // 1. Confirmed (4), unpicked, assigned to child partition of root1 -> qty 4 (normalizes to root1!)
        $oConfWh1 = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::CONFIRMED,
            'warehouse_id' => $h1['partition_id'],
            'pickup_id' => null,
            'shipment_id' => null,
        ]);
        $this->addOrderLine($oConfWh1, $auId, $pva1, 100, 4, OrderStatus::CONFIRMED);
        // Cancelled line (status 2) on same order -> MUST be excluded from Reserved
        $this->addOrderLine($oConfWh1, $auId, $pva1, 100, 7, OrderStatus::ABANDONED);

        // 2. SAFEGUARD 3: In preparation (5), unpicked, warehouse_id = NULL -> qty 14
        // Account-wide reserved = 4 + 14 = 18 => ATP = 16 - 18 = -2 (negative ATP even though on_hand = 16 > 0!)
        $oNullWh = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::IN_PREPARATION,
            'warehouse_id' => null,
            'pickup_id' => null,
            'shipment_id' => null,
        ]);
        $this->addOrderLine($oNullWh, $auId, $pva1, 100, 14, OrderStatus::IN_PREPARATION);

        // 3. Picked order (pickup_id != null) -> NOT reserved
        $dummyPickup = Pickup::create([
            'code' => 'PK-DUM-' . substr(uniqid(), -4),
            'warehouse_id' => $root1,
            'account_user_id' => $auId,
            'statut' => 1,
        ]);
        $oPicked = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::CONFIRMED,
            'warehouse_id' => $root1,
            'pickup_id' => $dummyPickup->id,
        ]);
        $this->addOrderLine($oPicked, $auId, $pva1, 100, 9, OrderStatus::CONFIRMED);

        // 4. Return-type order in status 4 -> NOT reserved
        $oRetType = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::CONFIRMED,
            'warehouse_id' => $root1,
            'type' => 'return',
        ]);
        $this->addOrderLine($oRetType, $auId, $pva1, 100, 5, OrderStatus::CONFIRMED);

        // 5. Pending order (status 1) -> NOT reserved
        $oPending = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::PENDING,
            'warehouse_id' => $root1,
        ]);
        $this->addOrderLine($oPending, $auId, $pva1, 100, 6, OrderStatus::PENDING);

        // Incoming supplier orders for pva1:
        // PO1 (PENDING, root1): qty 12, received 2, cancelled 1 => incoming 9
        $po1 = SupplierOrder::create([
            'code' => 'PO-INC1-' . substr(uniqid(), -4),
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $root1,
            'account_user_id' => $auId,
            'statut' => SupplierOrder::STATUS_PENDING,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => $po1->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 12, 'received_quantity' => 2, 'cancelled_quantity' => 1, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auId,
        ]);
        // PO2 (PARTIAL, root2): qty 5, received 1 => incoming 4
        $po2 = SupplierOrder::create([
            'code' => 'PO-INC2-' . substr(uniqid(), -4),
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $root2,
            'account_user_id' => $auId,
            'statut' => SupplierOrder::STATUS_PARTIAL,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => $po2->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 5, 'received_quantity' => 1, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auId,
        ]);
        // PO3 (DRAFT, root1): MUST be excluded from incoming
        $poDraft = SupplierOrder::create([
            'code' => 'PO-DRF-' . substr(uniqid(), -4),
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $root1,
            'account_user_id' => $auId,
            'statut' => SupplierOrder::STATUS_DRAFT,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => $poDraft->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 100, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auId,
        ]);

        // Verify StockAvailabilityService account-wide AND warehouse-filtered
        $availService = app(StockAvailabilityService::class);
        $acctAvail = $availService->forPvas([$pva1], $accountId)[$pva1];
        $this->assertEquals(16.0, $acctAvail['on_hand']);
        $this->assertEquals(18.0, $acctAvail['reserved']); // 4 (WH1) + 14 (NULL WH)
        $this->assertEquals(13.0, $acctAvail['incoming']); // 9 (WH1) + 4 (WH2)
        $this->assertEquals(-2.0, $acctAvail['atp']);      // 16 - 18

        $whBuckets = collect($acctAvail['warehouses'])->keyBy('warehouse_id');
        $this->assertEquals(10.0, (float) $whBuckets[$root1]['on_hand']);
        $this->assertEquals(4.0, (float) $whBuckets[$root1]['reserved']);
        $this->assertEquals(6.0, (float) $whBuckets[$root1]['atp']);
        $this->assertEquals(9.0, (float) $whBuckets[$root1]['incoming']);
        $this->assertEquals(6.0, (float) $whBuckets[$root2]['on_hand']);
        $this->assertEquals(0.0, (float) $whBuckets[$root2]['reserved']);
        $this->assertEquals(6.0, (float) $whBuckets[$root2]['atp']);
        $this->assertEquals(4.0, (float) $whBuckets[$root2]['incoming']);

        // Passing a child rayon ID normalizes to root1
        $wh1Avail = $availService->forPvas([$pva1], $accountId, $h1['sellable_rayon_id'])[$pva1];
        $this->assertEquals(10.0, $wh1Avail['on_hand']);
        $this->assertEquals(4.0, $wh1Avail['reserved']);
        $this->assertEquals(6.0, $wh1Avail['atp']);
        $this->assertEquals(9.0, $wh1Avail['incoming']);

        // Verify GET /api/catalog-tools/stock-alerts (account-wide)
        $alertsRes = $this->getJson('/api/catalog-tools/stock-alerts?window=30')->assertOk();
        $alertItems = collect($alertsRes->json('data.items'));
        $pva1Alert = $alertItems->firstWhere('pva_id', $pva1);
        $this->assertNotNull($pva1Alert);
        $this->assertNull($alertItems->firstWhere('pva_id', $pva2), 'pva2 has stock 8 > product threshold 5');
        $this->assertSame(20, (int) $pva1Alert['threshold']);
        $this->assertEquals(16.0, (float) $pva1Alert['on_hand']);
        $this->assertEquals(18.0, (float) $pva1Alert['reserved']);
        $this->assertEquals(13.0, (float) $pva1Alert['incoming']);
        $this->assertEquals(-2.0, (float) $pva1Alert['atp']);
        $this->assertSame('negative', $pva1Alert['level']); // negative because ATP < 0 even though on_hand = 16
        $this->assertNull($pva1Alert['days_of_cover']);     // ATP <= 0 -> null
        // Velocity in 30d = 45/30 = 1.5/day => rawSuggested = ceil(1.5*30 - (-2)) = 47; suggested = 47 - incoming (13) = 34
        $this->assertSame(47, (int) $pva1Alert['raw_suggested_reorder']);
        $this->assertSame(34, (int) $pva1Alert['suggested_reorder']);
        $this->assertGreaterThanOrEqual(2, count($pva1Alert['warehouses']));
        $this->assertEquals(18.0, (float) $alertsRes->json('data.summary.reserved_units'));
        $this->assertEquals(2.0, (float) $alertsRes->json('data.summary.atp_deficit_units'));

        // Verify warehouse_id filter on stock-alerts
        $wh1AlertsRes = $this->getJson("/api/catalog-tools/stock-alerts?window=30&warehouse_id={$root1}")->assertOk();
        $pva1Wh1 = collect($wh1AlertsRes->json('data.items'))->firstWhere('pva_id', $pva1);
        $this->assertNotNull($pva1Wh1);
        $this->assertEquals(10.0, (float) $pva1Wh1['on_hand']);
        $this->assertEquals(4.0, (float) $pva1Wh1['reserved']);
        $this->assertEquals(6.0, (float) $pva1Wh1['atp']);
        $this->assertSame('low', $pva1Wh1['level']);

        // Verify OrderController::pvaStockAndTrouble() alignment
        $orderStock = \App\Http\Controllers\OrderController::pvaStockAndTrouble([$pva1], $accountId)[$pva1];
        $this->assertEquals(16.0, (float) $orderStock['on_hand']);
        $this->assertEquals(16.0, (float) $orderStock['physical_stock']);
        $this->assertEquals(18.0, (float) $orderStock['reserved']);
        $this->assertEquals(18.0, (float) $orderStock['confirmed_stock']);
        $this->assertEquals(-2.0, (float) $orderStock['atp']);
        $this->assertEquals(-2.0, (float) $orderStock['available_stock']);
        $this->assertEquals(13.0, (float) $orderStock['incoming']);
        $this->assertEquals(13.0, (float) $orderStock['arriving_stock']);

        // Verify StockController::index Low Stock respects variation threshold (pva1 stock 66 total raw? wait: warehouse_pva has 10+50+6=66, set low_stock_threshold=70 on pva1)
        // Wait: test clean variation threshold on prod2's first pva: stock 15, pva.low_stock_threshold = 20 -> Low Stock
        WarehousePva::create(['warehouse_id' => $h1['sellable_rayon_id'], 'product_variation_attribute_id' => $prod2['pva_ids'][0], 'quantity' => 15, 'statut' => 1]);
        DB::table('product_variation_attribute')->where('id', $prod2['pva_ids'][0])->update(['low_stock_threshold' => 20]);
        $invLowRes = $this->getJson('/api/inventory?status=Low%20Stock')->assertOk();
        $this->assertTrue(collect($invLowRes->json('data'))->contains(fn ($r) => $r['name'] === 'CCW2 Second Product'));

        // SAFEGUARD 3: ProductController::index() calls StockAvailabilityService::forPvas() ONCE per page (no N+1)
        $forPvasCalls = 0;
        $realService = new StockAvailabilityService();
        $spyService = new class($realService, $forPvasCalls) extends StockAvailabilityService {
            public int $calls = 0;

            public function __construct(private StockAvailabilityService $inner, int &$counter)
            {
            }

            public function forPvas(array $pvaIds, int $accountId, ?int $warehouseId = null): array
            {
                $this->calls++;
                return $this->inner->forPvas($pvaIds, $accountId, $warehouseId);
            }
        };
        $this->app->instance(StockAvailabilityService::class, $spyService);

        $prodIndexRes = $this->getJson('/api/products?pagination[per_page]=20&pagination[current_page]=0')->assertOk();
        $this->assertSame(1, $spyService->calls, 'ProductController::index() must call StockAvailabilityService::forPvas() exactly once per page.');

        $p1Row = collect($prodIndexRes->json('data'))->firstWhere('id', $prod1['product_id']);
        $this->assertNotNull($p1Row);
        $p1Var = collect($p1Row['depot_attributes'])->firstWhere('id', $pva1);
        $this->assertNotNull($p1Var);
        $this->assertEquals(16.0, (float) $p1Var['on_hand']);
        $this->assertEquals(16.0, (float) $p1Var['real']);
        $this->assertEquals(18.0, (float) $p1Var['reserved']);
        $this->assertEquals(-2.0, (float) $p1Var['atp']);
        $this->assertEquals(-2.0, (float) $p1Var['available']);
        $this->assertEquals(13.0, (float) $p1Var['incoming']);
        $this->assertEquals(13.0, (float) $p1Var['ordered']);
        $this->assertNotEmpty($p1Var['warehouses']);
    }

    public function test_ccw6_moving_wac_pre_receipt_prior_stock_unvalidate_replay_fee_proration_and_margins(): void
    {
        $tenant = $this->createTenant('CCW6');
        $this->actAsTenant($tenant);

        $accountId = (int) $tenant['account']->id;
        $auId = (int) $tenant['accountUser']->id;
        $rootWh = $tenant['warehouseId'];
        $sup = $tenant['supplier'];

        // Product with 2 variations:
        // pvaA gets WAC via SupplierReceipts
        // pvaB has NO cost (no WAC, product.cost_price = null, no supplier price) -> tests cost_coverage_pct & uncosted_revenue
        $prod = $this->createProductWithPvas($tenant, ['title' => 'CCW6 Margin Product', 'cost_price' => null], 2, 300.0);
        $pvaA = $prod['pva_ids'][0];
        $pvaB = $prod['pva_ids'][1];

        // 1. SAFEGUARD 2: Receipt #1 (10 @ 100) then Receipt #2 (10 @ 140) -> WAC must be 120.0 (NOT 113.3333!)
        $now = now()->startOfMinute();

        $rc1 = SupplierReceipt::create([
            'code' => 'RC1-' . substr(uniqid(), -5),
            'supplier_id' => $sup->id,
            'warehouse_id' => $rootWh,
            'account_user_id' => $auId,
            'statut' => SupplierReceipt::STATUS_DRAFT,
        ]);
        DB::table('supplier_receipts')->where('id', $rc1->id)->update(['created_at' => $now->copy()->subHours(2)]);
        $rc1Line = SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $rc1->id,
            'product_variation_attribute_id' => $pvaA,
            'quantity' => 10, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 100.0, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auId,
        ]);

        $this->postJson("/api/supplier_receipts/{$rc1->id}/validate")->assertOk();

        $pvaAModel = ProductVariationAttribute::find($pvaA);
        $this->assertEquals(100.0, (float) $pvaAModel->wac_cost);
        $this->assertEquals(100.0, (float) $pvaAModel->last_receipt_cost);
        $rc1Line->refresh();
        $this->assertNull($rc1Line->wac_before);
        $this->assertEquals(100.0, (float) $rc1Line->wac_after);
        $this->assertEquals(0.0, (float) $rc1Line->stock_before_wac);

        // Receipt #2 (10 @ 140): pre-receipt on-hand is 10 -> (10*100 + 10*140)/20 = 120.0
        $rc2 = SupplierReceipt::create([
            'code' => 'RC2-' . substr(uniqid(), -5),
            'supplier_id' => $sup->id,
            'warehouse_id' => $rootWh,
            'account_user_id' => $auId,
            'statut' => SupplierReceipt::STATUS_DRAFT,
        ]);
        DB::table('supplier_receipts')->where('id', $rc2->id)->update(['created_at' => $now->copy()->subHour()]);
        $rc2Line = SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $rc2->id,
            'product_variation_attribute_id' => $pvaA,
            'quantity' => 10, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 140.0, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auId,
        ]);

        $this->postJson("/api/supplier_receipts/{$rc2->id}/validate")->assertOk();

        $pvaAModel->refresh();
        $this->assertEquals(120.0, (float) $pvaAModel->wac_cost);
        $this->assertEquals(140.0, (float) $pvaAModel->last_receipt_cost);
        $rc2Line->refresh();
        $this->assertEquals(100.0, (float) $rc2Line->wac_before);
        $this->assertEquals(120.0, (float) $rc2Line->wac_after);
        $this->assertEquals(10.0, (float) $rc2Line->stock_before_wac);

        // Unvalidate Receipt #2 -> replays back to Receipt #1 (100.0) and clears rc2Line metadata
        $this->postJson("/api/supplier_receipts/{$rc2->id}/unvalidate")->assertOk();
        $pvaAModel->refresh();
        $this->assertEquals(100.0, (float) $pvaAModel->wac_cost);
        $this->assertEquals(100.0, (float) $pvaAModel->last_receipt_cost);
        $rc2Line->refresh();
        $this->assertNull($rc2Line->wac_before);
        $this->assertNull($rc2Line->wac_after);
        $this->assertNull($rc2Line->stock_before_wac);

        // Re-validate Receipt #2 (120.0), then unvalidate Receipt #1 -> replays chronologically to 140.0
        $this->postJson("/api/supplier_receipts/{$rc2->id}/validate")->assertOk();
        $this->assertEquals(120.0, (float) $pvaAModel->fresh()->wac_cost);

        $this->postJson("/api/supplier_receipts/{$rc1->id}/unvalidate")->assertOk();
        $pvaAModel->refresh();
        $this->assertEquals(140.0, (float) $pvaAModel->wac_cost);
        $this->assertEquals(140.0, (float) $pvaAModel->last_receipt_cost);

        // Unvalidate Receipt #2 as well -> no validated receipts remain -> null
        $this->postJson("/api/supplier_receipts/{$rc2->id}/unvalidate")->assertOk();
        $pvaAModel->refresh();
        $this->assertNull($pvaAModel->wac_cost);
        $this->assertNull($pvaAModel->last_receipt_cost);

        // Re-validate Receipt #1 so pvaA has clean WAC = 100.0 and stock = 10 for margin tests
        $this->postJson("/api/supplier_receipts/{$rc1->id}/validate")->assertOk();
        $this->assertEquals(100.0, (float) $pvaAModel->fresh()->wac_cost);

        // 2. SAFEGUARD 2: Revenue-share carrier fee proration + 0-revenue qty-share fallback + COD net margin
        $customer = Customer::create(['name' => 'CCW6 Client', 'account_id' => $accountId]);

        // Order 1 (DELIVERED, real_carrier_price = 40):
        // pvaA: 1 @ 300 (75% rev share -> 30 delivery fee)
        // pvaB: 1 @ 100 (25% rev share -> 10 delivery fee)
        // cancelled line (status 2): 5 @ 500 -> EXCLUDED from order totals!
        $oDelivered = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'real_carrier_price' => 40,
            'carrier_price' => 25,
            'created_at' => $now,
        ]);
        $this->addOrderLine($oDelivered, $auId, $pvaA, 300, 1, OrderStatus::DELIVERED);
        $this->addOrderLine($oDelivered, $auId, $pvaB, 100, 1, OrderStatus::DELIVERED);
        $this->addOrderLine($oDelivered, $auId, $pvaA, 500, 5, OrderStatus::ABANDONED);

        // Order 2 (RETURNED, real_carrier_price = 0, carrier_price = 20):
        // 0-revenue order -> MUST fall back to quantity share (1/4 = 5.0 for pvaA, 3/4 = 15.0 for pvaB)!
        $oReturned = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::RETURNED,
            'real_carrier_price' => 0,
            'carrier_price' => 20,
            'created_at' => $now,
        ]);
        $this->addOrderLine($oReturned, $auId, $pvaA, 0, 1, OrderStatus::RETURNED);
        $this->addOrderLine($oReturned, $auId, $pvaB, 0, 3, OrderStatus::RETURNED);

        $date = $now->toDateString();
        $perfRes = $this->getJson("/api/products/{$prod['product_id']}/performance?date_from={$date}&date_to={$date}")
            ->assertOk();

        $varsById = collect($perfRes->json('data.variations'))->keyBy('pva_id');
        $varA = $varsById[$pvaA];
        $varB = $varsById[$pvaB];

        // Variation A assertions (note: pvaA has 1 delivered unit + 5 abandoned on same order? Wait: check revenue/units!)
        // Wait: check if pvaSalesQuery filters abandoned lines or not! Let's verify exact fee proration first:
        $this->assertEquals(100.0, (float) $varA['unit_cost']);
        $this->assertEquals(100.0, (float) $varA['wac_cost']);
        $this->assertEquals(100.0, (float) $varA['last_receipt_cost']);
        $this->assertSame('wac', $varA['cost_source']);
        $this->assertEquals(30.0, (float) $varA['delivery_fees']);
        $this->assertEquals(5.0, (float) $varA['return_fees']);
        $this->assertEquals(35.0, (float) $varA['cod_fee_drag']);

        // Variation B assertions (uncosted, receives 25% of 40 = 10 delivery fee & 3/4 of 20 = 15 return fee)
        $this->assertNull($varB['unit_cost']);
        $this->assertSame('none', $varB['cost_source']);
        $this->assertNull($varB['cogs']);
        $this->assertNull($varB['gross_margin']);
        $this->assertEquals(10.0, (float) $varB['delivery_fees']);
        $this->assertEquals(15.0, (float) $varB['return_fees']);
        $this->assertEquals(25.0, (float) $varB['cod_fee_drag']);

        // Overall KPIs for fees
        $kpis = $perfRes->json('data.kpis');
        $this->assertEquals(40.0, (float) $kpis['delivery_fees']);
        $this->assertEquals(20.0, (float) $kpis['return_fees']);
        $this->assertEquals(60.0, (float) $kpis['cod_fee_drag']);

        // 3. Clean single-line delivered order on a second tenant for exact Gross Margin, COD Net Margin, & Overview cost_coverage_pct
        $tenantM = $this->createTenant('CCW6M');
        $this->actAsTenant($tenantM);
        $auM = (int) $tenantM['accountUser']->id;
        $prodM = $this->createProductWithPvas($tenantM, ['title' => 'CCW6 Clean Margin', 'cost_price' => null], 2, 300.0);
        $mPvaA = $prodM['pva_ids'][0];
        $mPvaB = $prodM['pva_ids'][1];

        // Set WAC = 100 on mPvaA via validated receipt (10 @ 100)
        $rcM = SupplierReceipt::create([
            'code' => 'RC-M-' . substr(uniqid(), -4),
            'supplier_id' => $tenantM['supplier']->id,
            'warehouse_id' => $tenantM['warehouseId'],
            'account_user_id' => $auM,
            'statut' => SupplierReceipt::STATUS_DRAFT,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $rcM->id,
            'product_variation_attribute_id' => $mPvaA,
            'quantity' => 10, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 100.0, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auM,
        ]);
        $this->postJson("/api/supplier_receipts/{$rcM->id}/validate")->assertOk();

        // Also seed a supplier_pva price (80) on mPvaA to verify WAC (100) takes priority over supplier_pva (80)
        SupplierPva::create([
            'supplier_id' => $tenantM['supplier']->id,
            'product_variation_attribute_id' => $mPvaA,
            'price' => 80.0,
            'statut' => 1,
            'account_id' => $tenantM['account']->id,
        ]);

        $custM = Customer::create(['name' => 'CCW6M Client', 'account_id' => $tenantM['account']->id]);
        $ordM1 = $this->makeOrder($tenantM, $custM, [
            'order_status_id' => OrderStatus::DELIVERED,
            'real_carrier_price' => 40,
            'created_at' => $now,
        ]);
        $this->addOrderLine($ordM1, $auM, $mPvaA, 300, 1, OrderStatus::DELIVERED);
        $this->addOrderLine($ordM1, $auM, $mPvaB, 100, 1, OrderStatus::DELIVERED);

        $ordM2 = $this->makeOrder($tenantM, $custM, [
            'order_status_id' => OrderStatus::RETURNED,
            'real_carrier_price' => 20,
            'created_at' => $now,
        ]);
        $this->addOrderLine($ordM2, $auM, $mPvaA, 0, 1, OrderStatus::RETURNED);
        $this->addOrderLine($ordM2, $auM, $mPvaB, 0, 3, OrderStatus::RETURNED);

        $perfM = $this->getJson("/api/products/{$prodM['product_id']}/performance?date_from={$date}&date_to={$date}")->assertOk();
        $mVars = collect($perfM->json('data.variations'))->keyBy('pva_id');
        $this->assertEquals(100.0, (float) $mVars[$mPvaA]['cogs']);
        $this->assertEquals(200.0, (float) $mVars[$mPvaA]['gross_margin']);
        $this->assertEquals(66.67, (float) $mVars[$mPvaA]['gross_margin_pct']);
        $this->assertEquals(30.0, (float) $mVars[$mPvaA]['delivery_fees']);
        $this->assertEquals(5.0, (float) $mVars[$mPvaA]['return_fees']);
        $this->assertEquals(165.0, (float) $mVars[$mPvaA]['cod_net_margin']);
        $this->assertEquals(55.0, (float) $mVars[$mPvaA]['cod_net_margin_pct']);

        $mKpis = $perfM->json('data.kpis');
        $this->assertEquals(400.0, (float) $mKpis['total_revenue']);
        $this->assertEquals(100.0, (float) $mKpis['uncosted_revenue']);
        $this->assertEquals(75.0, (float) $mKpis['cost_coverage_pct']);
        $this->assertEquals(100.0, (float) $mKpis['total_cogs']);
        $this->assertEquals(200.0, (float) $mKpis['gross_margin']);
        $this->assertEquals(66.67, (float) $mKpis['gross_margin_pct']);
        $this->assertEquals(140.0, (float) $mKpis['cod_net_margin']);
        $this->assertEquals(46.67, (float) $mKpis['cod_net_margin_pct']);

        // 4. CatalogOverviewService profit_margin uses WAC & reports cost_coverage_pct + uncosted_revenue
        $catOv = $this->getJson("/api/overviews/catalog?start_date={$date}&end_date={$date}")->assertOk();
        $this->assertEquals(66.67, (float) $catOv->json('data.summary.profit_margin.value'));
        $this->assertEquals(75.0, (float) $catOv->json('data.summary.profit_margin.cost_coverage_pct'));
        $this->assertEquals(100.0, (float) $catOv->json('data.summary.profit_margin.uncosted_revenue'));

        // 5. OperationsOverviewService inventory cost valuation uses WAC (10 units * 100 = 1000, not supplier 80 -> 800)
        $procOv = $this->getJson("/api/overviews/procurement?start_date={$date}&end_date={$date}")->assertOk();
        $this->assertEquals(1000.0, (float) $procOv->json('data.summary.inventory_value_at_cost.value'));
    }
}

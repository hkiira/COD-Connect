<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\City;
use App\Models\Customer;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\MouvementType;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\Role;
use App\Models\Source;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderPva;
use App\Models\SupplierOrderReceiptAllocation;
use App\Models\SupplierPva;
use App\Models\SupplierReceipt;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Services\CustomerIdentityService;
use App\Support\AccountContext;
use App\Support\DeliveryMetrics;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class CatalogBatch1Test extends TestCase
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

    /**
     * Create an isolated tenant with manager permissions, root warehouse, brand/source, and lookups.
     */
    private function createTenant(string $label = 'A'): array
    {
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'Catalog',
            'lastname' => $label,
            'name' => 'Catalog ' . $label,
            'email' => "cb1-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $account = Account::create([
            'title' => 'CB1 Account ' . $suffix,
            'name' => 'CB1 Account ' . $suffix,
        ]);

        $accountUser = AccountUser::create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        $adminRole = Role::firstOrCreate(
            ['name' => 'admin', 'guard_name' => 'api'],
            ['statut' => 1]
        );
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $adminRole->id,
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
                'code' => 'CB1-' . strtoupper(uniqid()),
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

    private function addOrderLine(Order $order, int $accountUserId, int $pvaId, float $price, int $qty, int $statusId): OrderPva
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

    public function test_cqw1_procurement_overview_po_statuses_pending_lead_days_and_warehouse_rollup(): void
    {
        $tenant = $this->createTenant('CQW1');
        $this->actAsTenant($tenant);

        $accountId = (int) $tenant['account']->id;
        $auId = (int) $tenant['accountUser']->id;
        $root1 = $tenant['warehouseId'];

        // Child partition (type 2) and child rayon (type 3) under root1
        $partitionId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'PART-' . substr(uniqid(), -6),
            'title' => 'Partition 1',
            'account_id' => $accountId,
            'warehouse_id' => $root1,
            'warehouse_type_id' => 2,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $rayonId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'RAY-' . substr(uniqid(), -6),
            'title' => 'Rayon 1',
            'account_id' => $accountId,
            'warehouse_id' => $partitionId,
            'warehouse_type_id' => 3,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Second root warehouse with 0 stock — must still appear in stock_by_warehouse
        $root2 = (int) DB::table('warehouses')->insertGetId([
            'code' => 'WH2-' . substr(uniqid(), -6),
            'title' => 'Empty Root WH',
            'account_id' => $accountId,
            'warehouse_id' => null,
            'warehouse_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $prod = $this->createProductWithPvas($tenant, [], 2, 100.0);
        $pva1 = $prod['pva_ids'][0];
        $pva2 = $prod['pva_ids'][1];

        // Put stock in partition (5) and rayon (15) -> must roll up to root1 = 20, value = 2000, products = 1
        WarehousePva::create(['warehouse_id' => $partitionId, 'product_variation_attribute_id' => $pva1, 'quantity' => 5, 'statut' => 1]);
        WarehousePva::create(['warehouse_id' => $rayonId, 'product_variation_attribute_id' => $pva2, 'quantity' => 15, 'statut' => 1]);

        $now = now()->startOfHour();
        $createdOrders = [];
        foreach ([
            SupplierOrder::STATUS_DRAFT,
            SupplierOrder::STATUS_PENDING,
            SupplierOrder::STATUS_PARTIAL,
            SupplierOrder::STATUS_COMPLETED,
            SupplierOrder::STATUS_CANCELLED,
        ] as $status) {
            $order = SupplierOrder::create([
                'code' => 'PO-S' . $status . '-' . substr(uniqid(), -4),
                'supplier_id' => $tenant['supplier']->id,
                'warehouse_id' => $root1,
                'account_user_id' => $auId,
                'statut' => $status,
            ]);
            // Set created_at explicitly for lead time calculation
            $createdAt = match ($status) {
                SupplierOrder::STATUS_PARTIAL => $now->copy()->subDays(4),
                SupplierOrder::STATUS_COMPLETED => $now->copy()->subDays(2),
                default => $now,
            };
            DB::table('supplier_orders')->where('id', $order->id)->update(['created_at' => $createdAt]);
            $createdOrders[$status] = $order->fresh();
        }

        // Receipt 1 allocated to PARTIAL order (4-day lead time) with TWO allocation rows for the SAME (order, receipt) pair
        $receipt1 = SupplierReceipt::create([
            'code' => 'RC-1-' . substr(uniqid(), -4),
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $root1,
            'account_user_id' => $auId,
            'statut' => SupplierReceipt::STATUS_VALIDATED,
        ]);
        DB::table('supplier_receipts')->where('id', $receipt1->id)->update(['created_at' => $now]);

        $poLine1a = SupplierOrderPva::create([
            'supplier_order_id' => $createdOrders[SupplierOrder::STATUS_PARTIAL]->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 10, 'received_quantity' => 5, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auId,
        ]);
        $poLine1b = SupplierOrderPva::create([
            'supplier_order_id' => $createdOrders[SupplierOrder::STATUS_PARTIAL]->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pva2,
            'quantity' => 10, 'received_quantity' => 5, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auId,
        ]);
        $rcLine1a = SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $receipt1->id,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 5, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 2, 'account_user_id' => $auId,
        ]);
        $rcLine1b = SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $receipt1->id,
            'product_variation_attribute_id' => $pva2,
            'quantity' => 5, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 2, 'account_user_id' => $auId,
        ]);
        SupplierOrderReceiptAllocation::create([
            'supplier_order_id' => $createdOrders[SupplierOrder::STATUS_PARTIAL]->id,
            'supplier_order_pva_id' => $poLine1a->id,
            'supplier_receipt_id' => $receipt1->id,
            'supplier_receipt_pva_id' => $rcLine1a->id,
            'product_variation_attribute_id' => $pva1,
            'allocated_quantity' => 5,
        ]);
        SupplierOrderReceiptAllocation::create([
            'supplier_order_id' => $createdOrders[SupplierOrder::STATUS_PARTIAL]->id,
            'supplier_order_pva_id' => $poLine1b->id,
            'supplier_receipt_id' => $receipt1->id,
            'supplier_receipt_pva_id' => $rcLine1b->id,
            'product_variation_attribute_id' => $pva2,
            'allocated_quantity' => 5,
        ]);

        // Receipt 2 allocated to COMPLETED order (2-day lead time) with 1 allocation row
        $receipt2 = SupplierReceipt::create([
            'code' => 'RC-2-' . substr(uniqid(), -4),
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $root1,
            'account_user_id' => $auId,
            'statut' => SupplierReceipt::STATUS_VALIDATED,
        ]);
        DB::table('supplier_receipts')->where('id', $receipt2->id)->update(['created_at' => $now]);

        $poLine2 = SupplierOrderPva::create([
            'supplier_order_id' => $createdOrders[SupplierOrder::STATUS_COMPLETED]->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 4, 'received_quantity' => 4, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 2, 'account_user_id' => $auId,
        ]);
        $rcLine2 = SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $receipt2->id,
            'product_variation_attribute_id' => $pva1,
            'quantity' => 4, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 50, 'sop_type_id' => 1, 'statut' => 2, 'account_user_id' => $auId,
        ]);
        SupplierOrderReceiptAllocation::create([
            'supplier_order_id' => $createdOrders[SupplierOrder::STATUS_COMPLETED]->id,
            'supplier_order_pva_id' => $poLine2->id,
            'supplier_receipt_id' => $receipt2->id,
            'supplier_receipt_pva_id' => $rcLine2->id,
            'product_variation_attribute_id' => $pva1,
            'allocated_quantity' => 4,
        ]);

        $startDate = $now->copy()->subDays(10)->toDateString();
        $endDate = $now->toDateString();

        $res = $this->getJson("/api/overviews/procurement?start_date={$startDate}&end_date={$endDate}")
            ->assertOk();

        // pending_orders counts [1, 2] only (excludes draft 0, completed 3, cancelled 4)
        $this->assertSame(2, (int) $res->json('data.summary.pending_orders.value'));
        $this->assertSame(5, (int) $res->json('data.summary.total_purchase_orders.value'));

        // PO status map covers 0..4 with zero 'unknown'
        $poStatuses = collect($res->json('data.purchase_orders_by_status'))->pluck('count', 'status')->all();
        $this->assertSame([
            'draft' => 1,
            'pending' => 1,
            'partial' => 1,
            'completed' => 1,
            'cancelled' => 1,
        ], $poStatuses);

        // Deduplicated lead days: avg(4 days, 2 days) = 3.0 (NOT (4+4+2)/3 = 3.3)
        $this->assertEquals(3.0, (float) $res->json('data.summary.supplier_lead_time.value'));

        // stockByWarehouse rolls partition + rayon up to root1 and retains 0-stock root2
        $byWarehouse = collect($res->json('data.stock_by_warehouse'))->keyBy('warehouse_id');
        $this->assertCount(2, $byWarehouse);
        $this->assertArrayHasKey($root1, $byWarehouse->all());
        $this->assertArrayHasKey($root2, $byWarehouse->all());
        $this->assertEquals(20.0, (float) $byWarehouse[$root1]['total_stock']);
        $this->assertSame(1, (int) $byWarehouse[$root1]['total_products']);
        $this->assertEquals(2000.0, (float) $byWarehouse[$root1]['total_value']);
        $this->assertEquals(0.0, (float) $byWarehouse[$root2]['total_stock']);
        $this->assertSame(0, (int) $byWarehouse[$root2]['total_products']);
    }

    public function test_cqw2_stock_alerts_inventory_thresholds_and_po_generation_security(): void
    {
        $tenantA = $this->createTenant('CQW2A');
        $tenantB = $this->createTenant('CQW2B');

        $prodB = $this->createProductWithPvas($tenantB);

        $this->actAsTenant($tenantA);
        $auA = (int) $tenantA['accountUser']->id;
        $whA = $tenantA['warehouseId'];
        $supA = $tenantA['supplier'];

        // Product 1: custom threshold 20, stock 15 -> Low Stock
        $prodCustomLow = $this->createProductWithPvas($tenantA, ['title' => 'CQW2 Custom Low', 'low_stock_threshold' => 20]);
        WarehousePva::create(['warehouse_id' => $whA, 'product_variation_attribute_id' => $prodCustomLow['pva_id'], 'quantity' => 15, 'statut' => 1]);

        // Product 2: default threshold (10), stock -3 -> Negative Stock
        $prodNeg = $this->createProductWithPvas($tenantA, ['title' => 'CQW2 Negative', 'low_stock_threshold' => null]);
        WarehousePva::create(['warehouse_id' => $whA, 'product_variation_attribute_id' => $prodNeg['pva_id'], 'quantity' => -3, 'statut' => 1]);

        // Product 3: default threshold (10), stock 12 -> In Stock
        $prodIn = $this->createProductWithPvas($tenantA, ['title' => 'CQW2 InStock', 'low_stock_threshold' => null]);
        WarehousePva::create(['warehouse_id' => $whA, 'product_variation_attribute_id' => $prodIn['pva_id'], 'quantity' => 12, 'statut' => 1]);

        // Product 4: default threshold (10), stock 8 -> Low Stock under config default (10), NOT under old hardcoded 5
        $prodDefaultLow = $this->createProductWithPvas($tenantA, ['title' => 'CQW2 Default Low', 'low_stock_threshold' => null]);
        WarehousePva::create(['warehouse_id' => $whA, 'product_variation_attribute_id' => $prodDefaultLow['pva_id'], 'quantity' => 8, 'statut' => 1]);

        // Orders on prodCustomLow in last 30d: 30 delivered (status 7), 30 returned (status 11), 50 cancelled (status 8)
        $customerA = Customer::create(['name' => 'CQW2 Client', 'account_id' => $tenantA['account']->id]);
        $oDelivered = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::DELIVERED]);
        $this->addOrderLine($oDelivered, $auA, $prodCustomLow['pva_id'], 100, 30, OrderStatus::DELIVERED);

        $oReturned = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::RETURNED]);
        $this->addOrderLine($oReturned, $auA, $prodCustomLow['pva_id'], 100, 30, OrderStatus::RETURNED);

        $oCancelled = $this->makeOrder($tenantA, $customerA, ['order_status_id' => OrderStatus::CANCELLED]);
        $this->addOrderLine($oCancelled, $auA, $prodCustomLow['pva_id'], 100, 50, OrderStatus::CANCELLED);

        // 1. CatalogStockService::alerts() via /api/catalog-tools/stock-alerts
        $alertsRes = $this->getJson('/api/catalog-tools/stock-alerts?window=30')->assertOk();
        $alertRow = collect($alertsRes->json('data.items'))->firstWhere('pva_id', $prodCustomLow['pva_id']);
        $this->assertNotNull($alertRow);
        // Excludes status 11 & 8 from net_velocity / daily_velocity: 30 / 30 = 1.0
        $this->assertEquals(1.0, (float) $alertRow['net_velocity']);
        $this->assertEquals(1.0, (float) $alertRow['daily_velocity']);
        // gross_velocity includes returned units: (30 + 30) / 30 = 2.0
        $this->assertEquals(2.0, (float) $alertRow['gross_velocity']);
        // return_rate = 30 / (30 + 30) * 100 = 50.0
        $this->assertEquals(50.0, (float) $alertRow['return_rate']);

        // 2. StockController::index() + ProductInventoryResource status alignment
        $negRes = $this->getJson('/api/inventory?status=Negative%20Stock')->assertOk();
        $negItems = collect($negRes->json('data'));
        $this->assertSame(['CQW2 Negative'], $negItems->pluck('name')->values()->all());
        $this->assertSame('Negative Stock', $negItems->first()['variations'][0]['status']);

        $lowRes = $this->getJson('/api/inventory?status=Low%20Stock')->assertOk();
        $lowNames = collect($lowRes->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['CQW2 Custom Low', 'CQW2 Default Low'], $lowNames);
        foreach ($lowRes->json('data') as $row) {
            $this->assertSame('Low Stock', $row['variations'][0]['status']);
        }

        $inRes = $this->getJson('/api/inventory?status=In%20Stock')->assertOk();
        $inItems = collect($inRes->json('data'));
        $this->assertSame(['CQW2 InStock'], $inItems->pluck('name')->values()->all());
        $this->assertSame('In Stock', $inItems->first()['variations'][0]['status']);

        // 3. generateSupplierOrder tenant guards (422)
        $this->postJson('/api/catalog-tools/generate-supplier-order', [
            'supplier_id' => $tenantB['supplier']->id,
            'warehouse_id' => $whA,
            'items' => [['pva_id' => $prodCustomLow['pva_id'], 'quantity' => 5, 'price' => 50]],
        ])->assertStatus(422);

        $this->postJson('/api/catalog-tools/generate-supplier-order', [
            'supplier_id' => $supA->id,
            'warehouse_id' => $tenantB['warehouseId'],
            'items' => [['pva_id' => $prodCustomLow['pva_id'], 'quantity' => 5, 'price' => 50]],
        ])->assertStatus(422);

        $this->postJson('/api/catalog-tools/generate-supplier-order', [
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'items' => [['pva_id' => $prodB['pva_id'], 'quantity' => 5, 'price' => 50]],
        ])->assertStatus(422);

        // 4. generateSupplierOrder merges into STATUS_PARTIAL (2) and returns price-mismatch warnings
        SupplierPva::create([
            'supplier_id' => $supA->id,
            'product_variation_attribute_id' => $prodCustomLow['pva_id'],
            'price' => 50.0,
            'statut' => 1,
            'account_id' => $tenantA['account']->id,
        ]);

        $partialPo = SupplierOrder::create([
            'code' => 'PO-PART-' . substr(uniqid(), -5),
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'account_user_id' => $auA,
            'statut' => SupplierOrder::STATUS_PARTIAL,
        ]);
        $existingPoLine = SupplierOrderPva::create([
            'supplier_order_id' => $partialPo->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $prodCustomLow['pva_id'],
            'quantity' => 5,
            'received_quantity' => 2,
            'cancelled_quantity' => 0,
            'hors_commande_quantity' => 0,
            'price' => 45.0,
            'sop_type_id' => 1,
            'statut' => 1,
            'account_user_id' => $auA,
        ]);

        $mergeRes = $this->postJson('/api/catalog-tools/generate-supplier-order', [
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'merge_open_order' => true,
            'items' => [['pva_id' => $prodCustomLow['pva_id'], 'quantity' => 10, 'price' => 60.0]],
        ])->assertOk();

        $mergeRes->assertJsonPath('merged', true);
        $mergeRes->assertJsonPath('data.id', $partialPo->id);
        $this->assertEquals(15.0, (float) $existingPoLine->fresh()->quantity);

        $warnings = collect($mergeRes->json('warnings'));
        $this->assertTrue($warnings->contains(fn ($w) => ($w['source'] ?? null) === 'supplier_catalog' && (float) $w['existing_price'] === 50.0 && (float) $w['incoming_price'] === 60.0));
        $this->assertTrue($warnings->contains(fn ($w) => ($w['source'] ?? null) === 'order_line' && (float) $w['existing_price'] === 45.0 && (float) $w['incoming_price'] === 60.0));
    }

    public function test_cqw3_product_cost_compare_threshold_validation_persistence_clear_and_edit_info(): void
    {
        $tenantA = $this->createTenant('CQW3A');
        $tenantB = $this->createTenant('CQW3B');

        $this->actAsTenant($tenantA);
        $auA = (int) $tenantA['accountUser']->id;

        // Create type_attribute, attribute, taxonomy for tenant A
        $typeAttrId = (int) DB::table('type_attributes')->insertGetId([
            'code' => 'TA-' . substr(uniqid(), -5),
            'title' => 'Size ' . uniqid(),
            'description' => 'Size attribute type',
            'account_user_id' => $auA,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $attrId = (int) DB::table('attributes')->insertGetId([
            'code' => 'AT-' . substr(uniqid(), -5),
            'title' => 'M-' . substr(uniqid(), -4),
            'types_attribute_id' => $typeAttrId,
            'account_user_id' => $auA,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $taxonomyId = (int) DB::table('taxonomies')->insertGetId([
            'code' => 'TX-' . substr(uniqid(), -5),
            'title' => 'Cat ' . uniqid(),
            'description' => 'Test category',
            'type_taxonomy_id' => 1,
            'account_user_id' => $auA,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $basePayload = [
            'title' => 'CQW3 Product ' . uniqid(),
            'reference' => 'CQW3-REF-' . uniqid(),
            'price' => 150,
            'statut' => 1,
            'attributes' => [$attrId],
            'taxonomiesToActive' => [$taxonomyId],
        ];

        // 1. Reject negative values with 422
        $this->postJson('/api/products', [array_merge($basePayload, [
            'cost_price' => -10,
            'compare_at_price' => -5,
            'low_stock_threshold' => -1,
        ])])->assertStatus(422)
            ->assertJsonPath('statut', 0)
            ->assertJsonStructure(['data' => ['0.cost_price', '0.compare_at_price', '0.low_stock_threshold']]);

        // 2. Valid create persists cost_price, compare_at_price, low_stock_threshold
        $createRes = $this->postJson('/api/products', [array_merge($basePayload, [
            'cost_price' => 42.5,
            'compare_at_price' => 199.9,
            'low_stock_threshold' => 15,
        ])])->assertOk()->assertJsonPath('statut', 1);

        $productId = (int) $createRes->json('data.0.id');
        $row = DB::table('products')->where('id', $productId)->first();
        $this->assertEquals(42.5, (float) $row->cost_price);
        $this->assertEquals(199.9, (float) $row->compare_at_price);
        $this->assertSame(15, (int) $row->low_stock_threshold);

        $pvaId = (int) DB::table('product_variation_attribute')->where('product_id', $productId)->value('id');

        // Seed tenant A supplier order price (38.75) and tenant B foreign price (999.0) — edit must return 38.75
        $poA = SupplierOrder::create([
            'code' => 'PO-A-' . substr(uniqid(), -5),
            'supplier_id' => $tenantA['supplier']->id,
            'warehouse_id' => $tenantA['warehouseId'],
            'account_user_id' => $auA,
            'statut' => SupplierOrder::STATUS_PENDING,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => $poA->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 5, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 38.75, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auA,
        ]);

        $poB = SupplierOrder::create([
            'code' => 'PO-B-' . substr(uniqid(), -5),
            'supplier_id' => $tenantB['supplier']->id,
            'warehouse_id' => $tenantB['warehouseId'],
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => SupplierOrder::STATUS_PENDING,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => $poB->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 5, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 999.0, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $tenantB['accountUser']->id,
        ]);

        // 3. edit productInfo returns latest_supplier_cost (tenant-scoped) and default_low_stock_threshold
        $editRes = $this->getJson("/api/products/{$productId}/edit?productInfo=1")->assertOk();
        $this->assertEquals(38.75, (float) $editRes->json('data.productInfo.data.latest_supplier_cost'));
        $this->assertSame(
            (int) config('inventory.default_low_stock_threshold', 10),
            (int) $editRes->json('data.productInfo.data.default_low_stock_threshold')
        );

        // 4. PUT update rejects negative values (422)
        $this->putJson("/api/products/{$productId}", [[
            'id' => $productId,
            'title' => $basePayload['title'],
            'reference' => $basePayload['reference'],
            'price' => 150,
            'statut' => 1,
            'cost_price' => -1,
        ]])->assertStatus(422);

        // 5. PUT update clears cost_price, compare_at_price, low_stock_threshold via '' -> null
        $this->putJson("/api/products/{$productId}", [[
            'id' => $productId,
            'title' => $basePayload['title'],
            'reference' => $basePayload['reference'],
            'price' => 150,
            'statut' => 1,
            'attributes' => [$attrId],
            'cost_price' => '',
            'compare_at_price' => '',
            'low_stock_threshold' => '',
        ]])->assertOk()->assertJsonPath('statut', 1);

        $cleared = DB::table('products')->where('id', $productId)->first();
        $this->assertNull($cleared->cost_price);
        $this->assertNull($cleared->compare_at_price);
        $this->assertNull($cleared->low_stock_threshold);
    }

    public function test_cqw4_adjustment_type_movements_performance_and_delivery_metrics_consistency(): void
    {
        $tenant = $this->createTenant('CQW4');
        $this->actAsTenant($tenant);

        $auId = (int) $tenant['accountUser']->id;
        $wh1 = $tenant['warehouseId'];
        $wh2 = (int) DB::table('warehouses')->insertGetId([
            'code' => 'WH2-' . substr(uniqid(), -6),
            'title' => 'Secondary WH',
            'account_id' => $tenant['account']->id,
            'warehouse_id' => null,
            'warehouse_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $prod = $this->createProductWithPvas($tenant, ['title' => 'CQW4 Analytics Product']);
        $productId = $prod['product_id'];
        $pvaId = $prod['pva_id'];

        $whPva = WarehousePva::create([
            'warehouse_id' => $wh1,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 10,
            'statut' => 1,
        ]);

        // 1. CatalogStockService::adjust() writes mouvement_type_id = 7 (ADJUSTMENT)
        $adjRes = $this->postJson('/api/catalog-tools/stock-adjust', [
            'warehouse_pva_id' => $whPva->id,
            'quantity' => 14,
            'reason' => 'Cycle count +4',
        ])->assertOk();

        $adjMouvementId = (int) $adjRes->json('data.mouvement_id');
        $this->assertGreaterThan(0, $adjMouvementId);
        $this->assertSame(
            MouvementType::ADJUSTMENT,
            (int) DB::table('mouvements')->where('id', $adjMouvementId)->value('mouvement_type_id')
        );

        // 2. Add movements: standard entry (+10), exit (-3), transfer (7)
        $mvtEntry = Mouvement::create([
            'code' => 'MVT-IN-' . substr(uniqid(), -4),
            'mouvement_type_id' => MouvementType::RECEIPT,
            'from_warehouse' => null,
            'to_warehouse' => $wh1,
            'statut' => 1,
            'account_user_id' => $auId,
        ]);
        MouvementPva::create([
            'mouvement_id' => $mvtEntry->id,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 10, 'price' => 0, 'statut' => 1, 'account_user_id' => $auId,
        ]);

        $mvtExit = Mouvement::create([
            'code' => 'MVT-EXIT-' . substr(uniqid(), -4),
            'mouvement_type_id' => MouvementType::EXIT,
            'from_warehouse' => $wh1,
            'to_warehouse' => null,
            'statut' => 1,
            'account_user_id' => $auId,
        ]);
        MouvementPva::create([
            'mouvement_id' => $mvtExit->id,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 3, 'price' => 0, 'statut' => 1, 'account_user_id' => $auId,
        ]);

        $mvtTransfer = Mouvement::create([
            'code' => 'MVT-TR-' . substr(uniqid(), -4),
            'mouvement_type_id' => MouvementType::TRANSFER,
            'from_warehouse' => $wh1,
            'to_warehouse' => $wh2,
            'statut' => 1,
            'account_user_id' => $auId,
        ]);
        MouvementPva::create([
            'mouvement_id' => $mvtTransfer->id,
            'product_variation_attribute_id' => $pvaId,
            'quantity' => 7, 'price' => 0, 'statut' => 1, 'account_user_id' => $auId,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $movRes = $this->getJson("/api/products/{$productId}/movements")->assertOk();
        $movQueries = DB::getQueryLog();
        DB::disableQueryLog();

        // Confirm the SQL excludes MouvementType::ADJUSTMENT (7) while retaining NULL mouvement_type_id rows
        $hasNullSafeAdjustmentFilter = collect($movQueries)->contains(function (array $entry): bool {
            $sql = strtolower($entry['query'] ?? '');
            return str_contains($sql, '`m`.`mouvement_type_id` is null')
                && str_contains($sql, '`m`.`mouvement_type_id` != ?')
                && in_array(MouvementType::ADJUSTMENT, $entry['bindings'] ?? [], true);
        });
        $this->assertTrue($hasNullSafeAdjustmentFilter, 'movements() query must use null-safe mouvement_type_id != ADJUSTMENT filter.');

        $movItems = collect($movRes->json('data.items'));

        // Adjustment appears ONCE (from stock_adjustments), NOT duplicated by mouvement_type_id = 7
        $this->assertSame(1, $movItems->where('type', 'adjustment')->count());
        // Entry movement is retained
        $this->assertTrue($movItems->contains(fn ($item) => $item['reference'] === $mvtEntry->code));
        // total_in = 10 (entry) + 4 (adjustment) = 14 (excludes transfer 7)
        // total_out = 3 (exit) (excludes transfer 7)
        // total_transferred = 7
        $this->assertEquals(14.0, (float) $movRes->json('data.summary.total_in'));
        $this->assertEquals(3.0, (float) $movRes->json('data.summary.total_out'));
        $this->assertEquals(7.0, (float) $movRes->json('data.summary.total_transferred'));

        // 3. performance() + DeliveryMetrics consistency across all 4 services
        $now = now()->startOfMinute();
        $customer = Customer::create(['name' => 'CQW4 Client', 'account_id' => $tenant['account']->id]);
        $confirmedCommentId = DB::table('comments')->insertGetId([
            'title' => 'CQW4 Confirmed',
            'statut' => 1,
            'postponed' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 2 delivered sale orders (1 unit each = 2 units) + cancelled line on first (status 2, qty 5 -> excluded!)
        $oDel1 = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED, 'created_at' => $now]);
        $this->addOrderLine($oDel1, $auId, $pvaId, 100, 1, OrderStatus::DELIVERED);
        $this->addOrderLine($oDel1, $auId, $pvaId, 100, 5, OrderStatus::ABANDONED);

        $oDel2 = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED, 'created_at' => $now]);
        $this->addOrderLine($oDel2, $auId, $pvaId, 100, 1, OrderStatus::DELIVERED);

        // 1 returned sale order (1 unit)
        $oRet = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::RETURNED, 'created_at' => $now]);
        $this->addOrderLine($oRet, $auId, $pvaId, 100, 1, OrderStatus::RETURNED);

        // 1 in_trouble sale order (1 unit) — excluded from delivery/return rate denominator, included in total_units_sold
        $oTrouble = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::IN_TROUBLE, 'created_at' => $now]);
        $this->addOrderLine($oTrouble, $auId, $pvaId, 100, 1, OrderStatus::IN_TROUBLE);

        // 1 in_delivery sale order (1 unit) — included in total_units_sold & in_transit_orders
        $oTransit = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::IN_DELIVERY, 'created_at' => $now]);
        $this->addOrderLine($oTransit, $auId, $pvaId, 100, 1, OrderStatus::IN_DELIVERY);

        // Excluded from total_units_sold: cancelled (8), OOS (3), and type='return' delivered (7)
        $oCanc = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::CANCELLED, 'created_at' => $now]);
        $this->addOrderLine($oCanc, $auId, $pvaId, 100, 4, OrderStatus::CANCELLED);

        $oOos = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::OUT_OF_STOCK, 'created_at' => $now]);
        $this->addOrderLine($oOos, $auId, $pvaId, 100, 5, OrderStatus::OUT_OF_STOCK);

        $oTypeReturn = $this->makeOrder($tenant, $customer, ['type' => 'return', 'order_status_id' => OrderStatus::DELIVERED, 'created_at' => $now]);
        $this->addOrderLine($oTypeReturn, $auId, $pvaId, 100, 9, OrderStatus::DELIVERED);

        // Attach confirmation comments for OrderWorkspaceController::agentStats
        foreach ([$oDel1, $oDel2, $oRet, $oTrouble] as $ord) {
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

        $date = $now->toDateString();
        $perfRes = $this->getJson("/api/products/{$productId}/performance?date_from={$date}&date_to={$date}")->assertOk();

        // total_units_sold = 2 (del) + 1 (trouble) + 1 (transit) = 4
        // (excludes cancelled line qty 5, return-type order qty 9, returned qty 1, cancelled qty 4, OOS qty 5)
        $this->assertSame(4, (int) $perfRes->json('data.kpis.total_units_sold'));
        $this->assertSame(1, (int) $perfRes->json('data.kpis.in_trouble_orders'));
        $this->assertSame(1, (int) $perfRes->json('data.kpis.in_transit_orders'));
        $this->assertSame(1, (int) $perfRes->json('data.status_distribution.in_trouble'));
        $this->assertSame(1, (int) $perfRes->json('data.status_distribution.in_transit'));

        // Consistent DeliveryMetrics across a clean 2-delivered / 1-returned / 1-in_trouble tenant
        $expectedDeliveryRate = DeliveryMetrics::deliveryRate(2, 1); // 66.7
        $expectedReturnRate = DeliveryMetrics::returnRate(2, 1);     // 33.3
        $this->assertEquals(66.7, $expectedDeliveryRate);
        $this->assertEquals(33.3, $expectedReturnRate);

        // OrderWorkspaceController::agentStats
        $agentRes = $this->getJson("/api/orders/agents/stats?start_date={$date}&end_date={$date}")->assertOk();
        $agentRow = collect($agentRes->json('data.agents'))->firstWhere('agent.id', $auId);
        $this->assertNotNull($agentRow);
        $this->assertEquals($expectedDeliveryRate, (float) $agentRow['delivery_rate']);

        // CustomerIdentityService + CatalogOverviewService + ProductAnalyticsController on clean sale-only tenant
        $tenantM = $this->createTenant('CQW4M');
        $this->actAsTenant($tenantM);
        $auM = (int) $tenantM['accountUser']->id;
        $prodM = $this->createProductWithPvas($tenantM, ['title' => 'Metrics Parity Product']);
        $custM = Customer::create(['name' => 'Metrics Parity Client', 'account_id' => $tenantM['account']->id]);

        foreach ([OrderStatus::DELIVERED, OrderStatus::DELIVERED, OrderStatus::RETURNED, OrderStatus::IN_TROUBLE] as $st) {
            $ord = $this->makeOrder($tenantM, $custM, ['order_status_id' => $st, 'created_at' => $now]);
            $this->addOrderLine($ord, $auM, $prodM['pva_id'], 100, 1, $st);
        }

        $catalogRes = $this->getJson("/api/overviews/catalog?start_date={$date}&end_date={$date}")->assertOk();
        $perfMRes = $this->getJson("/api/products/{$prodM['product_id']}/performance?date_from={$date}&date_to={$date}")->assertOk();
        $custMetrics = CustomerIdentityService::batchCustomerMetrics([$custM->id])[$custM->id];

        $this->assertEquals($expectedDeliveryRate, (float) $catalogRes->json('data.delivery.rate'));
        $this->assertEquals($expectedReturnRate, (float) $catalogRes->json('data.delivery.return_rate'));
        $this->assertSame(1, (int) $catalogRes->json('data.delivery.in_trouble'));
        $this->assertSame(3, (int) $catalogRes->json('data.delivery.resolved'));

        $this->assertEquals($expectedDeliveryRate, (float) $perfMRes->json('data.kpis.delivery_rate'));
        $this->assertEquals($expectedReturnRate, (float) $perfMRes->json('data.kpis.return_rate'));

        $this->assertEquals(DeliveryMetrics::deliveryRatio(2, 1), $custMetrics['delivery_rate']);
        $this->assertEquals($expectedReturnRate, $custMetrics['return_rate']);
    }

    public function test_cqw6_procurement_ownership_delete_guards_lead_time_inventory_pdf_and_draft_activation(): void
    {
        $tenantA = $this->createTenant('CQW6A');
        $tenantB = $this->createTenant('CQW6B');

        // Seed Tenant B's PO and Receipt
        $poB = SupplierOrder::create([
            'code' => 'PO-B-' . substr(uniqid(), -5),
            'supplier_id' => $tenantB['supplier']->id,
            'warehouse_id' => $tenantB['warehouseId'],
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => SupplierOrder::STATUS_PENDING,
        ]);
        $rcB = SupplierReceipt::create([
            'code' => 'RC-B-' . substr(uniqid(), -5),
            'supplier_id' => $tenantB['supplier']->id,
            'warehouse_id' => $tenantB['warehouseId'],
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => SupplierReceipt::STATUS_DRAFT,
        ]);

        $this->actAsTenant($tenantA);
        $auA = (int) $tenantA['accountUser']->id;
        $whA = $tenantA['warehouseId'];
        $supA = $tenantA['supplier'];

        // 1. Cross-tenant SupplierOrder & SupplierReceipt & ReceiptController::inventoryPdf return 404
        $this->deleteJson("/api/supplier_orders/{$poB->id}")->assertStatus(404);
        $this->postJson("/api/supplier_orders/{$poB->id}/close-remaining")->assertStatus(404);
        $this->postJson("/api/supplier_receipts/{$rcB->id}/validate")->assertStatus(404);
        $this->postJson("/api/supplier_receipts/{$rcB->id}/unvalidate")->assertStatus(404);
        $this->deleteJson("/api/supplier_receipts/{$rcB->id}")->assertStatus(404);
        $this->getJson("/api/receipts/inventory/{$rcB->id}")->assertStatus(404);

        $prodA = $this->createProductWithPvas($tenantA, ['title' => 'CQW6 Active Product']);

        // 2. Deleting PO with received_quantity > 0 returns 422
        $poWithReceived = SupplierOrder::create([
            'code' => 'PO-REC-' . substr(uniqid(), -5),
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'account_user_id' => $auA,
            'statut' => SupplierOrder::STATUS_PARTIAL,
        ]);
        SupplierOrderPva::create([
            'supplier_order_id' => $poWithReceived->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $prodA['pva_id'],
            'quantity' => 10, 'received_quantity' => 3, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 20, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auA,
        ]);
        $this->deleteJson("/api/supplier_orders/{$poWithReceived->id}")->assertStatus(422);

        // Deleting PO with received_quantity = 0 but an existing allocation returns 422
        $poWithAlloc = SupplierOrder::create([
            'code' => 'PO-ALC-' . substr(uniqid(), -5),
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'account_user_id' => $auA,
            'statut' => SupplierOrder::STATUS_PENDING,
        ]);
        $poAllocLine = SupplierOrderPva::create([
            'supplier_order_id' => $poWithAlloc->id,
            'supplier_receipt_id' => null,
            'product_variation_attribute_id' => $prodA['pva_id'],
            'quantity' => 10, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 20, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auA,
        ]);
        $dummyRc = SupplierReceipt::create([
            'code' => 'RCA' . substr(uniqid(), -6),
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'account_user_id' => $auA,
            'statut' => SupplierReceipt::STATUS_DRAFT,
        ]);
        $dummyRcLine = SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $dummyRc->id,
            'product_variation_attribute_id' => $prodA['pva_id'],
            'quantity' => 2, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
            'price' => 20, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auA,
        ]);
        SupplierOrderReceiptAllocation::create([
            'supplier_order_id' => $poWithAlloc->id,
            'supplier_order_pva_id' => $poAllocLine->id,
            'supplier_receipt_id' => $dummyRc->id,
            'supplier_receipt_pva_id' => $dummyRcLine->id,
            'product_variation_attribute_id' => $prodA['pva_id'],
            'allocated_quantity' => 2,
        ]);
        $this->deleteJson("/api/supplier_orders/{$poWithAlloc->id}")->assertStatus(422);

        // 3. SupplierOrderController::index() returns real lead time (not hardcoded '3 Days')
        $poOverdue = SupplierOrder::create([
            'code' => 'PO-LEAD-' . substr(uniqid(), -5),
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'account_user_id' => $auA,
            'shipping_date' => now()->subDays(2)->toDateString(),
            'statut' => SupplierOrder::STATUS_PENDING,
        ]);
        DB::table('supplier_orders')->where('id', $poOverdue->id)->update(['created_at' => now()->subDays(5)]);

        $poCancelled = SupplierOrder::create([
            'code' => 'PO-CANC-' . substr(uniqid(), -5),
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'account_user_id' => $auA,
            'statut' => SupplierOrder::STATUS_CANCELLED,
        ]);

        $indexRes = $this->getJson('/api/supplier_orders?pagination[per_page]=50&pagination[current_page]=0')->assertOk();
        $ordersById = collect($indexRes->json('data'))->keyBy('id');

        $this->assertSame('5 Days', $ordersById[$poOverdue->id]['time']['data']);
        $this->assertSame(2, (int) $ordersById[$poOverdue->id]['time']['statut']);
        $this->assertSame('—', $ordersById[$poCancelled->id]['time']['data']);
        $this->assertSame(0, (int) $ordersById[$poCancelled->id]['time']['statut']);

        // 4. Draft product with 2 variations validated via receipt -> deduplicated activated_draft_products
        $draftProd = $this->createProductWithPvas($tenantA, [
            'title' => 'CQW6 Draft Shirt',
            'reference' => 'DRAFT-SHIRT-' . substr(uniqid(), -4),
            'statut' => Product::STATUS_DRAFT,
        ], 2);

        $draftReceipt = SupplierReceipt::create([
            'code' => 'RCD' . substr(uniqid(), -6),
            'supplier_id' => $supA->id,
            'warehouse_id' => $whA,
            'account_user_id' => $auA,
            'statut' => SupplierReceipt::STATUS_DRAFT,
        ]);
        foreach ($draftProd['pva_ids'] as $pvaId) {
            SupplierOrderPva::create([
                'supplier_order_id' => null,
                'supplier_receipt_id' => $draftReceipt->id,
                'product_variation_attribute_id' => $pvaId,
                'quantity' => 5, 'received_quantity' => 0, 'cancelled_quantity' => 0, 'hors_commande_quantity' => 0,
                'price' => 30, 'sop_type_id' => 1, 'statut' => 1, 'account_user_id' => $auA,
            ]);
        }

        // Draft receipt inventory PDF returns 422
        $this->getJson("/api/receipts/inventory/{$draftReceipt->id}")->assertStatus(422);

        // Validate receipt -> promotes draft product once (deduplicated across 2 variations)
        $validateRes = $this->postJson("/api/supplier_receipts/{$draftReceipt->id}/validate")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $activated = $validateRes->json('activated_draft_products');
        $this->assertCount(1, $activated);
        $this->assertSame($draftProd['product_id'], (int) $activated[0]['id']);
        $this->assertSame('CQW6 Draft Shirt', $activated[0]['title']);
        $this->assertSame(
            Product::STATUS_ACTIVE,
            (int) DB::table('products')->where('id', $draftProd['product_id'])->value('statut')
        );

        // 5. ReceiptController::inventoryPdf() succeeds without Inventory snapshots
        $validatedReceipt = $draftReceipt->fresh();
        $this->assertNotNull($validatedReceipt->mouvement_id);
        $this->assertSame(0, DB::table('inventories')->where('mouvement_id', $validatedReceipt->mouvement_id)->count());

        $pdfRes = $this->getJson("/api/receipts/inventory/{$validatedReceipt->id}")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $decodedPdf = base64_decode((string) $pdfRes->json('data'), true);
        $this->assertNotFalse($decodedPdf);
        $this->assertStringStartsWith('%PDF-', $decodedPdf);
    }
}

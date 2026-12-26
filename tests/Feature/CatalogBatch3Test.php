<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\City;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\Offer;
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
use App\Models\SupplierPvaPriceHistory;
use App\Models\SupplierReceipt;
use App\Models\User;
use App\Models\WarehousePva;
use App\Services\BackInStockTriggerService;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Mockery;
use Tests\TestCase;

class CatalogBatch3Test extends TestCase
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
            'firstname' => 'Catalog3',
            'lastname' => $label,
            'name' => 'Catalog3 ' . $label,
            'email' => "cb3-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $account = Account::create([
            'title' => 'CB3 Account ' . $suffix,
            'name' => 'CB3 Account ' . $suffix,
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

    private function actAsTenant(array $tenant): void
    {
        AccountContext::flush();
        Passport::actingAs($tenant['user'], [], 'api');
        $this->actingAs($tenant['user'], 'api');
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

    private function createProductWithPvas(
        array $tenant,
        array $productOverrides = [],
        int $variationCount = 1,
        ?float $retailPrice = null,
        ?float $promoPrice = null,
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

        $baseOfferId = null;
        if ($retailPrice !== null) {
            $offer = Offer::create([
                'code' => 'OFR-' . substr(uniqid(), -6),
                'title' => 'Base Offer ' . $suffix,
                'price' => $retailPrice,
                'account_id' => $tenant['account']->id,
                'offer_type_id' => 1,
                'statut' => 1,
            ]);
            $baseOfferId = $offer->id;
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

        $promoOfferId = null;
        if ($promoPrice !== null) {
            $promoOffer = Offer::create([
                'code' => 'PRM-' . substr(uniqid(), -6),
                'title' => 'Promo Offer ' . $suffix,
                'price' => $promoPrice,
                'account_id' => $tenant['account']->id,
                'offer_type_id' => 2,
                'statut' => 1,
            ]);
            $promoOfferId = $promoOffer->id;
            DB::table('offerables')->insert([
                'offer_id' => $promoOffer->id,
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
            $pvaIds[] = (int) DB::table('product_variation_attribute')->insertGetId(array_merge([
                'account_id' => $tenant['account']->id,
                'code' => 'PVA-' . $suffix . '-' . $i,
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
            'base_offer_id' => $baseOfferId,
            'promo_offer_id' => $promoOfferId,
            'pva_ids' => $pvaIds,
            'pva_id' => $pvaIds[0],
        ];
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

    private function createSupplierOrderWithLines(
        array $tenant,
        int $statut,
        array $lines,
        ?string $createdAt = null
    ): SupplierOrder {
        $order = SupplierOrder::create([
            'code' => 'PO-' . strtoupper(substr(uniqid(), -6)),
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $tenant['warehouseId'],
            'account_user_id' => $tenant['accountUser']->id,
            'statut' => $statut,
        ]);

        if ($createdAt !== null) {
            DB::table('supplier_orders')->where('id', $order->id)->update(['created_at' => $createdAt]);
            $order->refresh();
        }

        foreach ($lines as $line) {
            SupplierOrderPva::create([
                'supplier_order_id' => $order->id,
                'supplier_receipt_id' => null,
                'product_variation_attribute_id' => $line['pva_id'],
                'quantity' => $line['quantity'],
                'received_quantity' => $line['received_quantity'] ?? 0,
                'cancelled_quantity' => $line['cancelled_quantity'] ?? 0,
                'hors_commande_quantity' => 0,
                'price' => $line['price'],
                'account_user_id' => $tenant['accountUser']->id,
                'sop_type_id' => 1,
                'statut' => 1,
            ]);
        }

        return $order;
    }

    // =========================================================================
    // C-CW-4: Direct PO-to-Receipt Prefill
    // =========================================================================

    public function test_ccw4_receive_prefill_statuses_and_cross_tenant_isolation(): void
    {
        $tenantA = $this->createTenant('PrefillA');
        $tenantB = $this->createTenant('PrefillB');
        $this->actAsTenant($tenantA);

        $prod = $this->createProductWithPvas($tenantA, ['title' => 'Prefill Jacket']);
        $pvaId = $prod['pva_id'];

        SupplierPva::create([
            'supplier_id' => $tenantA['supplier']->id,
            'product_variation_attribute_id' => $pvaId,
            'price' => 100,
            'statut' => 1,
            'account_id' => $tenantA['account']->id,
        ]);

        SupplierPvaPriceHistory::create([
            'account_id' => $tenantA['account']->id,
            'supplier_id' => $tenantA['supplier']->id,
            'product_variation_attribute_id' => $pvaId,
            'previous_price' => 95,
            'new_price' => 100,
            'change_pct' => 5.26,
            'source_type' => 'receipt_validation',
            'source_id' => 1,
            'account_user_id' => $tenantA['accountUser']->id,
            'notes' => 'Earlier receipt',
        ]);

        // Open (statut=1) and Partial (statut=2) POs
        $openOrder = $this->createSupplierOrderWithLines($tenantA, SupplierOrder::STATUS_PENDING, [
            ['pva_id' => $pvaId, 'quantity' => 10, 'received_quantity' => 0, 'price' => 110],
        ]);
        $partialOrder = $this->createSupplierOrderWithLines($tenantA, SupplierOrder::STATUS_PARTIAL, [
            ['pva_id' => $pvaId, 'quantity' => 10, 'received_quantity' => 4, 'cancelled_quantity' => 1, 'price' => 115],
        ]);

        // Non-receivable statuses: draft (0), completed (3), cancelled (4)
        $draftOrder = $this->createSupplierOrderWithLines($tenantA, SupplierOrder::STATUS_DRAFT, [
            ['pva_id' => $pvaId, 'quantity' => 5, 'price' => 100],
        ]);
        $completedOrder = $this->createSupplierOrderWithLines($tenantA, SupplierOrder::STATUS_COMPLETED, [
            ['pva_id' => $pvaId, 'quantity' => 5, 'received_quantity' => 5, 'price' => 100],
        ]);
        $cancelledOrder = $this->createSupplierOrderWithLines($tenantA, SupplierOrder::STATUS_CANCELLED, [
            ['pva_id' => $pvaId, 'quantity' => 5, 'price' => 100],
        ]);

        // 200 on open PO
        $openRes = $this->getJson("/api/supplier_orders/{$openOrder->id}/receive-prefill")
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.supplier_order.id', $openOrder->id)
            ->assertJsonPath('data.supplier.id', $tenantA['supplier']->id)
            ->assertJsonPath('data.warehouse.id', $tenantA['warehouseId']);

        $openItem = $openRes->json('data.items.0');
        $this->assertSame($pvaId, (int) $openItem['id']);
        $this->assertEquals(10.0, (float) $openItem['expected_quantity']);
        $this->assertEquals(10.0, (float) $openItem['quantity']);
        $this->assertEquals(110.0, (float) $openItem['po_unit_price']);
        $this->assertEquals(100.0, (float) $openItem['catalog_price']);
        $this->assertCount(1, $openItem['price_history']);

        // 200 on partial PO with remaining = 10 - 4 - 1 = 5
        $partialRes = $this->getJson("/api/supplier_orders/{$partialOrder->id}/receive-prefill")
            ->assertOk()
            ->assertJsonPath('statut', 1);
        $this->assertEquals(5.0, (float) $partialRes->json('data.items.0.expected_quantity'));
        $this->assertEquals(115.0, (float) $partialRes->json('data.items.0.po_unit_price'));

        // 422 on draft / completed / cancelled PO
        $this->getJson("/api/supplier_orders/{$draftOrder->id}/receive-prefill")->assertStatus(422);
        $this->getJson("/api/supplier_orders/{$completedOrder->id}/receive-prefill")->assertStatus(422);
        $this->getJson("/api/supplier_orders/{$cancelledOrder->id}/receive-prefill")->assertStatus(422);

        // 404 cross-tenant
        $this->actAsTenant($tenantB);
        $this->getJson("/api/supplier_orders/{$openOrder->id}/receive-prefill")->assertStatus(404);
    }

    // =========================================================================
    // C-CW-4: Direct PO-linked receipt, quarantine split, target PO priority,
    //         billable total, shortage/overage, WAC on usable units
    // =========================================================================

    public function test_ccw4_direct_po_receipt_discrepancy_quarantine_priority_billable_total_and_wac(): void
    {
        $tenant = $this->createTenant('RcptFlow');
        $this->actAsTenant($tenant);

        $accountId = (int) $tenant['account']->id;
        $hierarchy = $this->createPartitionAndRayons($accountId, $tenant['warehouseId'], 'R1');
        $sellableRayonId = $hierarchy['sellable_rayon_id'];
        $quarantineRayonId = $hierarchy['quarantine_rayon_id'];

        $prodA = $this->createProductWithPvas($tenant, ['title' => 'Shortage+Damaged Item']);
        $prodB = $this->createProductWithPvas($tenant, ['title' => 'Overage Item']);
        $pvaA = $prodA['pva_id'];
        $pvaB = $prodB['pva_id'];

        // Seed prior sellable stock = 4 @ WAC 50 for pvaA via an earlier validated receipt
        $seedRes = $this->postJson('/api/supplier_receipts', [[
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $tenant['warehouseId'],
            'statut' => 1,
            'productVariationAttributes' => [
                ['id' => $pvaA, 'quantity' => 4, 'price' => 50],
            ],
        ]])->assertOk()->assertJsonPath('statut', 1);
        $this->assertEquals(50.0, (float) ProductVariationAttribute::find($pvaA)->wac_cost);

        // Create an OLDER open PO (#1) and a NEWER target PO (#2) for the same supplier
        $olderPo = $this->createSupplierOrderWithLines(
            $tenant,
            SupplierOrder::STATUS_PENDING,
            [
                ['pva_id' => $pvaA, 'quantity' => 10, 'price' => 90],
            ],
            now()->subDays(5)->toDateTimeString()
        );
        $targetPo = $this->createSupplierOrderWithLines(
            $tenant,
            SupplierOrder::STATUS_PENDING,
            [
                ['pva_id' => $pvaA, 'quantity' => 10, 'price' => 100],
                ['pva_id' => $pvaB, 'quantity' => 5, 'price' => 40],
            ],
            now()->subDay()->toDateTimeString()
        );

        // Receipt linked directly to targetPo:
        // - pvaA: expected 10, usable 6 @ 100, damaged 2 (shortage 2) -> billable 6*100 = 600
        // - pvaB: expected 5, usable 7 @ 40, damaged 0 (overage 2 -> hors_commande_quantity = 2) -> billable 7*40 = 280
        // Total billable = 600 + 280 = 880 (NOT including 2 damaged units)
        $res = $this->postJson('/api/supplier_receipts', [[
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $tenant['warehouseId'],
            'target_supplier_order_id' => $targetPo->id,
            'statut' => 1,
            'productVariationAttributes' => [
                [
                    'id' => $pvaA,
                    'expected_quantity' => 10,
                    'quantity' => 6,
                    'damaged_quantity' => 2,
                    'discrepancy_reason' => 'damaged',
                    'discrepancy_note' => '2 crushed boxes, 2 missing',
                    'po_unit_price' => 100,
                    'price' => 100,
                ],
                [
                    'id' => $pvaB,
                    'expected_quantity' => 5,
                    'quantity' => 7,
                    'damaged_quantity' => 0,
                    'discrepancy_reason' => 'overage',
                    'po_unit_price' => 40,
                    'price' => 40,
                ],
            ],
        ]])->assertOk()->assertJsonPath('statut', 1);

        $receiptId = (int) $res->json('data.0.id');
        $receipt = SupplierReceipt::findOrFail($receiptId);

        // Both sellable movement (nature=1) and quarantine movement (nature=2) exist
        $this->assertNotNull($receipt->mouvement_id);
        $this->assertNotNull($receipt->damaged_mouvement_id);
        $this->assertSame($sellableRayonId, (int) Mouvement::find($receipt->mouvement_id)->to_warehouse);
        $this->assertSame($quarantineRayonId, (int) Mouvement::find($receipt->damaged_mouvement_id)->to_warehouse);

        // Stock split: pvaA has 4 (seed) + 6 (usable) = 10 in sellable, 2 in quarantine
        $this->assertEquals(10.0, (float) WarehousePva::where(['warehouse_id' => $sellableRayonId, 'product_variation_attribute_id' => $pvaA])->value('quantity'));
        $this->assertEquals(2.0, (float) WarehousePva::where(['warehouse_id' => $quarantineRayonId, 'product_variation_attribute_id' => $pvaA])->value('quantity'));
        $this->assertEquals(7.0, (float) WarehousePva::where(['warehouse_id' => $sellableRayonId, 'product_variation_attribute_id' => $pvaB])->value('quantity'));

        // Target PO prioritized over older PO for pvaA!
        $targetLineA = SupplierOrderPva::where(['supplier_order_id' => $targetPo->id, 'product_variation_attribute_id' => $pvaA])->first();
        $olderLineA = SupplierOrderPva::where(['supplier_order_id' => $olderPo->id, 'product_variation_attribute_id' => $pvaA])->first();
        $this->assertSame(6, (int) $targetLineA->received_quantity);
        $this->assertSame(0, (int) $olderLineA->received_quantity);

        // Overage on pvaB recorded as hors_commande_quantity = 2
        $receiptLineB = SupplierOrderPva::where(['supplier_receipt_id' => $receiptId, 'product_variation_attribute_id' => $pvaB])->whereNull('supplier_order_id')->first();
        $this->assertSame(2, (int) $receiptLineB->hors_commande_quantity);

        // WAC computed strictly on usable units with pre-receipt Q_prior = 4 preserved:
        // (4 * 50 + 6 * 100) / (4 + 6) = 800 / 10 = 80.0000
        $pvaAModel = ProductVariationAttribute::find($pvaA);
        $this->assertEquals(80.0, (float) $pvaAModel->wac_cost);
        $this->assertEquals(100.0, (float) $pvaAModel->last_receipt_cost);

        $receiptLineA = SupplierOrderPva::where(['supplier_receipt_id' => $receiptId, 'product_variation_attribute_id' => $pvaA])->whereNull('supplier_order_id')->first();
        $this->assertEquals(4.0, (float) $receiptLineA->stock_before_wac);
        $this->assertEquals(50.0, (float) $receiptLineA->wac_before);
        $this->assertEquals(80.0, (float) $receiptLineA->wac_after);

        // Billable total equals usable quantity * price ONLY (6*100 + 7*40 = 880) in both index and edit
        $indexRes = $this->getJson('/api/supplier_receipts?pagination[per_page]=50&pagination[current_page]=0')->assertOk();
        $indexRow = collect($indexRes->json('data'))->firstWhere('id', $receiptId);
        $this->assertNotNull($indexRow);
        $this->assertEquals(880.0, (float) $indexRow['total']);
        $this->assertEquals(2.0, (float) $indexRow['discrepancy_summary']['total_damaged']);
        $this->assertEquals(2.0, (float) $indexRow['discrepancy_summary']['total_shortage']);
        $this->assertEquals(2.0, (float) $indexRow['discrepancy_summary']['total_overage']);

        $editRes = $this->getJson("/api/supplier_receipts/{$receiptId}/edit?supplierReceiptInfo=1&products[active][pagination][per_page]=50&products[active][pagination][current_page]=0")
            ->assertOk();
        $this->assertEquals(880.0, (float) $editRes->json('data.supplierReceiptInfo.data.total'));
    }

    // =========================================================================
    // C-CW-4: 100% damaged / zero-usable line safeguards
    // =========================================================================

    public function test_ccw4_zero_usable_all_damaged_line_safeguards(): void
    {
        $tenant = $this->createTenant('AllDamaged');
        $this->actAsTenant($tenant);

        $accountId = (int) $tenant['account']->id;
        $hierarchy = $this->createPartitionAndRayons($accountId, $tenant['warehouseId'], 'D1');
        $sellableRayonId = $hierarchy['sellable_rayon_id'];
        $quarantineRayonId = $hierarchy['quarantine_rayon_id'];

        // Create a DRAFT product with existing WAC = 60
        $prod = $this->createProductWithPvas($tenant, [
            'title' => 'Draft All-Damaged Product',
            'statut' => Product::STATUS_DRAFT,
        ]);
        $pvaId = $prod['pva_id'];
        DB::table('product_variation_attribute')->where('id', $pvaId)->update([
            'wac_cost' => 60.0,
            'last_receipt_cost' => 60.0,
        ]);

        $po = $this->createSupplierOrderWithLines($tenant, SupplierOrder::STATUS_PENDING, [
            ['pva_id' => $pvaId, 'quantity' => 5, 'price' => 120],
        ]);

        // Spy on BackInStockTriggerService to confirm it is NEVER called for quarantine-only receipts
        $bisMock = Mockery::mock(BackInStockTriggerService::class);
        $bisMock->shouldNotReceive('handleStockEntered');
        $this->app->instance(BackInStockTriggerService::class, $bisMock);

        $res = $this->postJson('/api/supplier_receipts', [[
            'supplier_id' => $tenant['supplier']->id,
            'warehouse_id' => $tenant['warehouseId'],
            'target_supplier_order_id' => $po->id,
            'statut' => 1,
            'productVariationAttributes' => [[
                'id' => $pvaId,
                'expected_quantity' => 5,
                'quantity' => 0,
                'damaged_quantity' => 2,
                'discrepancy_reason' => 'damaged',
                'po_unit_price' => 120,
                'price' => 120,
            ]],
        ]])->assertOk()->assertJsonPath('statut', 1);

        $receiptId = (int) $res->json('data.0.id');
        $receipt = SupplierReceipt::findOrFail($receiptId);

        // Quarantine stock created; NO usable movement or sellable stock
        $this->assertNull($receipt->mouvement_id);
        $this->assertNotNull($receipt->damaged_mouvement_id);
        $this->assertEquals(0.0, (float) (WarehousePva::where(['warehouse_id' => $sellableRayonId, 'product_variation_attribute_id' => $pvaId])->value('quantity') ?? 0));
        $this->assertEquals(2.0, (float) WarehousePva::where(['warehouse_id' => $quarantineRayonId, 'product_variation_attribute_id' => $pvaId])->value('quantity'));

        // NO zero-allocation rows
        $this->assertSame(0, SupplierOrderReceiptAllocation::where('supplier_receipt_id', $receiptId)->count());

        // PO stays pending / open with received_quantity = 0
        $this->assertSame(SupplierOrder::STATUS_PENDING, (int) $po->fresh()->statut);
        $this->assertSame(0, (int) SupplierOrderPva::where('supplier_order_id', $po->id)->value('received_quantity'));

        // Draft product NOT promoted to active
        $this->assertSame(Product::STATUS_DRAFT, (int) Product::find($prod['product_id'])->statut);
        $this->assertSame([], $res->json('activated_draft_products'));

        // WAC NOT altered
        $pva = ProductVariationAttribute::find($pvaId);
        $this->assertEquals(60.0, (float) $pva->wac_cost);
        $this->assertEquals(60.0, (float) $pva->last_receipt_cost);
    }

    // =========================================================================
    // C-CW-4: Unvalidate, StockGuard, idempotent price history, destroy, drift
    // =========================================================================

    public function test_ccw4_unvalidate_stock_guard_idempotent_price_history_destroy_and_drift(): void
    {
        $tenantA = $this->createTenant('HistA');
        $tenantB = $this->createTenant('HistB');
        $this->actAsTenant($tenantA);

        $accountId = (int) $tenantA['account']->id;
        $hierarchy = $this->createPartitionAndRayons($accountId, $tenantA['warehouseId'], 'H1');
        $sellableRayonId = $hierarchy['sellable_rayon_id'];
        $quarantineRayonId = $hierarchy['quarantine_rayon_id'];

        // Enable strict negative stock blocking
        $this->putJson('/api/catalog-tools/inventory-settings', [
            'block_negative_stock' => true,
            'allow_negative_stock_override' => true,
        ])->assertOk();

        $prod = $this->createProductWithPvas($tenantA, ['title' => 'History & Guard Item']);
        $pvaId = $prod['pva_id'];

        // Seed catalog supplier_pva @ 100
        SupplierPva::create([
            'supplier_id' => $tenantA['supplier']->id,
            'product_variation_attribute_id' => $pvaId,
            'price' => 100,
            'statut' => 1,
            'account_id' => $accountId,
        ]);

        // Receipt 1: 4 usable @ 100 (baseline WAC = 100)
        $r1Res = $this->postJson('/api/supplier_receipts', [[
            'supplier_id' => $tenantA['supplier']->id,
            'warehouse_id' => $tenantA['warehouseId'],
            'statut' => 1,
            'productVariationAttributes' => [
                ['id' => $pvaId, 'quantity' => 4, 'price' => 100],
            ],
        ]])->assertOk();
        $r1Id = (int) $r1Res->json('data.0.id');
        $this->assertEquals(100.0, (float) ProductVariationAttribute::find($pvaId)->wac_cost);

        // Open PO @ 100
        $po = $this->createSupplierOrderWithLines($tenantA, SupplierOrder::STATUS_PENDING, [
            ['pva_id' => $pvaId, 'quantity' => 6, 'price' => 100],
        ]);

        // Receipt 2: 6 usable + 2 damaged @ 120 (+20% drift vs PO 100 -> > ±5% warning)
        $r2Res = $this->postJson('/api/supplier_receipts', [[
            'supplier_id' => $tenantA['supplier']->id,
            'warehouse_id' => $tenantA['warehouseId'],
            'target_supplier_order_id' => $po->id,
            'statut' => 1,
            'productVariationAttributes' => [[
                'id' => $pvaId,
                'expected_quantity' => 6,
                'quantity' => 6,
                'damaged_quantity' => 2,
                'po_unit_price' => 100,
                'price' => 120,
            ]],
        ]])->assertOk()->assertJsonPath('statut', 1);

        $r2Id = (int) $r2Res->json('data.0.id');

        // price_drift_warnings flags +20% drift (> ±5%)
        $warnings = $r2Res->json('price_drift_warnings');
        $this->assertCount(1, $warnings);
        $this->assertSame($pvaId, (int) $warnings[0]['pva_id']);
        $this->assertEquals(20.0, (float) $warnings[0]['drift_pct']);

        // Price history endpoint returns tenant-scoped comparison (PO vs latest receipt vs catalog)
        $phRes = $this->getJson("/api/supplier_receipts/price-history?supplier_id={$tenantA['supplier']->id}&pva_ids={$pvaId}&supplier_order_id={$po->id}")
            ->assertOk()
            ->assertJsonPath('statut', 1);
        $ph = $phRes->json("data.{$pvaId}");
        $this->assertEquals(120.0, (float) $ph['catalog_price']);
        $this->assertEquals(120.0, (float) $ph['last_receipt_price']);
        $this->assertEquals(100.0, (float) $ph['po_unit_price']);
        $this->assertCount(1, $ph['history']);

        // Cross-tenant price-history rejected (422)
        $this->actAsTenant($tenantB);
        $this->getJson("/api/supplier_receipts/price-history?supplier_id={$tenantA['supplier']->id}&pva_ids={$pvaId}")
            ->assertStatus(422);
        $this->actAsTenant($tenantA);

        // Verify WAC after R2 = (4*100 + 6*120) / 10 = 112.0
        $this->assertEquals(112.0, (float) ProductVariationAttribute::find($pvaId)->wac_cost);
        $this->assertSame(SupplierOrder::STATUS_COMPLETED, (int) $po->fresh()->statut);

        // Simulate stock consumption so unvalidate & destroy hit StockGuard (422 INSUFFICIENT_STOCK)
        WarehousePva::where(['warehouse_id' => $sellableRayonId, 'product_variation_attribute_id' => $pvaId])
            ->update(['quantity' => 3]); // less than R2's 6 usable units

        $this->postJson("/api/supplier_receipts/{$r2Id}/unvalidate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        $this->deleteJson("/api/supplier_receipts/{$r2Id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        // Restore stock (10 sellable, 2 quarantine) and unvalidate cleanly
        WarehousePva::where(['warehouse_id' => $sellableRayonId, 'product_variation_attribute_id' => $pvaId])
            ->update(['quantity' => 10]);

        $this->postJson("/api/supplier_receipts/{$r2Id}/unvalidate")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        // Both sellable (10 - 6 = 4) and quarantine (2 - 2 = 0) reversed
        $this->assertEquals(4.0, (float) WarehousePva::where(['warehouse_id' => $sellableRayonId, 'product_variation_attribute_id' => $pvaId])->value('quantity'));
        $this->assertEquals(0.0, (float) WarehousePva::where(['warehouse_id' => $quarantineRayonId, 'product_variation_attribute_id' => $pvaId])->value('quantity'));
        // PO allocations reversed -> PO back to Pending
        $this->assertSame(0, SupplierOrderReceiptAllocation::where('supplier_receipt_id', $r2Id)->count());
        $this->assertSame(SupplierOrder::STATUS_PENDING, (int) $po->fresh()->statut);
        // Price history row for R2 removed
        $this->assertSame(0, SupplierPvaPriceHistory::where(['source_type' => 'receipt_validation', 'source_id' => $r2Id])->count());
        // WAC replayed chronologically back to R1's 100.0
        $this->assertEquals(100.0, (float) ProductVariationAttribute::find($pvaId)->wac_cost);

        // Re-validate R2 (reset catalog price to 100 first so a new history entry is written, then test idempotency)
        SupplierPva::where(['supplier_id' => $tenantA['supplier']->id, 'product_variation_attribute_id' => $pvaId])->update(['price' => 100]);
        $this->postJson("/api/supplier_receipts/{$r2Id}/validate")->assertOk();
        $this->assertSame(1, SupplierPvaPriceHistory::where(['source_type' => 'receipt_validation', 'source_id' => $r2Id])->count());

        // Re-validate again via unvalidate -> validate cycle: still at most 1 row, never duplicates
        $this->postJson("/api/supplier_receipts/{$r2Id}/unvalidate")->assertOk();
        SupplierPva::where(['supplier_id' => $tenantA['supplier']->id, 'product_variation_attribute_id' => $pvaId])->update(['price' => 100]);
        $this->postJson("/api/supplier_receipts/{$r2Id}/validate")->assertOk();
        $this->assertSame(1, SupplierPvaPriceHistory::where(['source_type' => 'receipt_validation', 'source_id' => $r2Id])->count());

        // Destroy R2 cleanly: reverses both sellable & quarantine movements, removes price history, deactivates movements
        $r2BeforeDelete = SupplierReceipt::findOrFail($r2Id);
        $mvtId = $r2BeforeDelete->mouvement_id;
        $dmgMvtId = $r2BeforeDelete->damaged_mouvement_id;

        $this->deleteJson("/api/supplier_receipts/{$r2Id}")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $this->assertEquals(4.0, (float) WarehousePva::where(['warehouse_id' => $sellableRayonId, 'product_variation_attribute_id' => $pvaId])->value('quantity'));
        $this->assertEquals(0.0, (float) WarehousePva::where(['warehouse_id' => $quarantineRayonId, 'product_variation_attribute_id' => $pvaId])->value('quantity'));
        $this->assertSame(0, SupplierPvaPriceHistory::where(['source_type' => 'receipt_validation', 'source_id' => $r2Id])->count());
        $this->assertSame(0, (int) Mouvement::find($mvtId)->statut);
        $this->assertSame(0, (int) Mouvement::find($dmgMvtId)->statut);
        $this->assertSame(0, MouvementPva::whereIn('mouvement_id', [$mvtId, $dmgMvtId])->count());
        $this->assertNotNull(SupplierReceipt::withTrashed()->find($r2Id)->deleted_at);
        $this->assertEquals(100.0, (float) ProductVariationAttribute::find($pvaId)->wac_cost);
    }

    // =========================================================================
    // C-CW-7: Picker & Bulk Update (dry-run vs commit, base offer only, tenant isolation)
    // =========================================================================

    public function test_ccw7_picker_and_bulk_update_base_offer_safety_and_tenant_isolation(): void
    {
        $tenantA = $this->createTenant('BulkA');
        $tenantB = $this->createTenant('BulkB');
        $this->actAsTenant($tenantA);

        $prodA = $this->createProductWithPvas(
            $tenantA,
            ['title' => 'Alpha Sneaker', 'cost_price' => 50, 'compare_at_price' => 250, 'low_stock_threshold' => 5],
            2,
            200.0,
            149.0 // promo offer (offer_type_id = 2) that MUST NOT be touched!
        );
        $prodB = $this->createProductWithPvas($tenantB, ['title' => 'Beta Foreign Product'], 1, 180.0);

        $brand2 = Brand::create([
            'title' => 'New Brand A',
            'email' => 'newbrand-a-' . uniqid() . '@example.test',
            'account_id' => $tenantA['account']->id,
            'statut' => 1,
        ]);
        $catA = $this->createTaxonomy($tenantA, 'Shoes');
        $catB = $this->createTaxonomy($tenantB, 'Foreign Cat');

        // 1. Picker returns tenant-scoped products + variations and supports ids filter
        $pickerRes = $this->getJson('/api/catalog-tools/picker?ids=' . $prodA['product_id'])
            ->assertOk()
            ->assertJsonPath('status', 'success');
        $pickerItems = $pickerRes->json('data');
        $this->assertCount(1, $pickerItems);
        $this->assertSame($prodA['product_id'], (int) $pickerItems[0]['id']);
        $this->assertArrayHasKey('variations', $pickerItems[0]);
        $this->assertCount(2, $pickerItems[0]['variations']);
        $this->assertNotContains($prodB['product_id'], collect($pickerItems)->pluck('id')->all());

        // 2. Dry-run preview (commit=0) returns changes without mutating DB
        $dryRes = $this->postJson('/api/catalog-tools/bulk-update', [
            'ids' => [$prodA['product_id']],
            'commit' => 0,
            'fields' => [
                'status' => 0,
                'price' => 229.5,
                'cost_price' => 75,
                'compare_at_price' => 299,
                'low_stock_threshold' => 12,
                'category_id' => $catA,
                'brand_id' => $brand2->id,
                'supplier_id' => $tenantA['supplier']->id,
                'supplier_price' => 68.5,
            ],
        ])->assertOk()->assertJsonPath('data.committed', false);
        $this->assertNotEmpty($dryRes->json('data.changes'));
        $this->assertEquals(50.0, (float) Product::find($prodA['product_id'])->cost_price);

        // 3. Transactional commit (commit=1) applies all product + relation fields and ONLY touches base Offer (offer_type_id=1)
        $commitRes = $this->postJson('/api/catalog-tools/bulk-update', [
            'ids' => [$prodA['product_id']],
            'commit' => 1,
            'fields' => [
                'status' => 0,
                'price' => 229.5,
                'cost_price' => 75,
                'compare_at_price' => 299,
                'low_stock_threshold' => 12,
                'category_id' => $catA,
                'brand_id' => $brand2->id,
                'supplier_id' => $tenantA['supplier']->id,
                'supplier_price' => 68.5,
            ],
        ])->assertOk()->assertJsonPath('data.committed', true);
        $this->assertSame(1, (int) $commitRes->json('data.updated_products'));
        $this->assertSame(2, (int) $commitRes->json('data.updated_variations'));

        $freshProd = Product::find($prodA['product_id']);
        $this->assertSame(0, (int) $freshProd->statut);
        $this->assertEquals(75.0, (float) $freshProd->cost_price);
        $this->assertEquals(299.0, (float) $freshProd->compare_at_price);
        $this->assertSame(12, (int) $freshProd->low_stock_threshold);

        // Base offer updated to 229.5; promo offer (offer_type_id = 2) completely untouched!
        $activeBasePrice = DB::table('offers as o')
            ->join('offerables as ofr', 'ofr.offer_id', '=', 'o.id')
            ->where('ofr.offerable_type', Product::class)
            ->where('ofr.offerable_id', $prodA['product_id'])
            ->where('o.account_id', $tenantA['account']->id)
            ->where('o.offer_type_id', 1)
            ->where('o.statut', 1)
            ->value('o.price');
        $this->assertEquals(229.5, (float) $activeBasePrice);

        $promoOffer = Offer::find($prodA['promo_offer_id']);
        $this->assertSame(1, (int) $promoOffer->statut);
        $this->assertEquals(149.0, (float) $promoOffer->price);

        // Brand, Category, SupplierPva updated
        $this->assertTrue(DB::table('taxonomy_product')->where(['account_product_id' => $prodA['account_product_id'], 'taxonomy_id' => $catA])->whereNull('deleted_at')->exists());
        $this->assertTrue(DB::table('product_brand_source as pbs')->join('brand_source as bs', 'bs.id', '=', 'pbs.brand_source_id')->where(['pbs.product_id' => $prodA['product_id'], 'bs.brand_id' => $brand2->id])->exists());
        $this->assertEquals(68.5, (float) SupplierPva::where(['supplier_id' => $tenantA['supplier']->id, 'product_variation_attribute_id' => $prodA['pva_ids'][0]])->value('price'));

        // 4. Variant-level bulk update via pva_ids
        $this->postJson('/api/catalog-tools/bulk-update', [
            'pva_ids' => [$prodA['pva_ids'][1]],
            'commit' => 1,
            'fields' => [
                'pva_code' => 'CUSTOM-VAR-02',
                'barcode' => '6110000123456',
                'pva_low_stock_threshold' => 19,
            ],
        ])->assertOk()->assertJsonPath('data.committed', true);

        $var2 = ProductVariationAttribute::find($prodA['pva_ids'][1]);
        $this->assertSame('CUSTOM-VAR-02', $var2->code);
        $this->assertSame('6110000123456', $var2->barcode);
        $this->assertSame(19, (int) $var2->low_stock_threshold);

        // 5. Strict cross-tenant 422 rejection (foreign product, foreign pva, foreign brand/category/supplier)
        $this->postJson('/api/catalog-tools/bulk-update', [
            'ids' => [$prodB['product_id']],
            'commit' => 1,
            'fields' => ['cost_price' => 10],
        ])->assertStatus(422);

        $this->postJson('/api/catalog-tools/bulk-update', [
            'pva_ids' => [$prodB['pva_id']],
            'commit' => 1,
            'fields' => ['pva_low_stock_threshold' => 9],
        ])->assertStatus(422);

        $this->postJson('/api/catalog-tools/bulk-update', [
            'ids' => [$prodA['product_id']],
            'commit' => 1,
            'fields' => [
                'brand_id' => $tenantB['brand']->id,
                'category_id' => $catB,
                'supplier_id' => $tenantB['supplier']->id,
            ],
        ])->assertStatus(422);
    }

    // =========================================================================
    // C-CW-7: CSV Export (BOM, variant columns, filters, formula-injection)
    //         & CSV Import (BOM strip, ',' & ';' auto-detect, dry-run, errors, commit)
    // =========================================================================

    public function test_ccw7_csv_export_bom_formula_escaping_and_import_comma_semicolon(): void
    {
        $tenant = $this->createTenant('CsvIO');
        $this->actAsTenant($tenant);

        // Products with dangerous formula prefixes: =, +, -, @, \t, \r
        $p1 = $this->createProductWithPvas($tenant, ['title' => '=SUM(A1)', 'reference' => '+cmd'], 1, 100.0, 80.0, ['code' => '-1', 'barcode' => '@foo']);
        $p2 = $this->createProductWithPvas($tenant, ['title' => "\tTabbed", 'reference' => "\rCarriage"], 1, 150.0);
        $p3 = $this->createProductWithPvas($tenant, ['title' => 'Excluded By Filter'], 1, 90.0);

        // 1. Export filtered by ids=[p1, p2]
        $exportRes = $this->get('/api/catalog-tools/export?ids=' . $p1['product_id'] . ',' . $p2['product_id']);
        $exportRes->assertOk();
        $csvContent = $exportRes->streamedContent();

        // Starts with UTF-8 BOM
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);

        $cleanCsv = substr($csvContent, 3);
        $lines = preg_split("/\r\n|\n/", trim($cleanCsv));
        $header = str_getcsv($lines[0], ';');

        // Variant-level columns present
        $this->assertContains('product_id', $header);
        $this->assertContains('pva_id', $header);
        $this->assertContains('pva_code', $header);
        $this->assertContains('barcode', $header);
        $this->assertContains('pva_low_stock_threshold', $header);
        $this->assertContains('supplier_price', $header);
        $this->assertContains('wac_cost', $header);

        // Filter applied (p3 excluded)
        $this->assertStringNotContainsString('Excluded By Filter', $cleanCsv);

        // Formula injection escaping checks (=, +, -, @, \t, \r prefixed with ')
        $this->assertStringContainsString("'=SUM(A1)", $cleanCsv);
        $this->assertStringContainsString("'+cmd", $cleanCsv);
        $this->assertStringContainsString("'-1", $cleanCsv);
        $this->assertStringContainsString("'@foo", $cleanCsv);
        $this->assertStringContainsString("'\tTabbed", $cleanCsv);
        $this->assertStringContainsString("'\rCarriage", $cleanCsv);

        // 2. Import with UTF-8 BOM + comma delimiter (dry-run makes no DB mutations)
        $commaCsv = "\xEF\xBB\xBFproduct_id,pva_id,price,cost_price,low_stock_threshold,pva_code,barcode,pva_low_stock_threshold\n"
            . "{$p1['product_id']},{$p1['pva_id']},199.90,65.50,15,SKU-COMMA-1,BC-COMMA-1,8\n";
        $commaFile = UploadedFile::fake()->createWithContent('import-comma.csv', $commaCsv);

        $dryComma = $this->post('/api/catalog-tools/import', ['file' => $commaFile, 'commit' => 0])
            ->assertOk()
            ->assertJsonPath('data.committed', false)
            ->assertJsonPath('data.errors', []);
        $this->assertNotEmpty($dryComma->json('data.changes'));
        $this->assertNull(Product::find($p1['product_id'])->cost_price);

        // Commit comma CSV
        $commaFile2 = UploadedFile::fake()->createWithContent('import-comma.csv', $commaCsv);
        $this->post('/api/catalog-tools/import', ['file' => $commaFile2, 'commit' => 1])
            ->assertOk()
            ->assertJsonPath('data.committed', true)
            ->assertJsonPath('data.updated_products', 1)
            ->assertJsonPath('data.updated_variations', 1);

        $this->assertEquals(65.5, (float) Product::find($p1['product_id'])->cost_price);
        $this->assertSame(15, (int) Product::find($p1['product_id'])->low_stock_threshold);
        $this->assertSame('SKU-COMMA-1', ProductVariationAttribute::find($p1['pva_id'])->code);
        $this->assertSame('BC-COMMA-1', ProductVariationAttribute::find($p1['pva_id'])->barcode);
        $this->assertSame(8, (int) ProductVariationAttribute::find($p1['pva_id'])->low_stock_threshold);
        // Promo offer untouched
        $this->assertEquals(80.0, (float) Offer::find($p1['promo_offer_id'])->price);

        // 3. Import with semicolon delimiter + valid commit
        $semiCsv = "product_id;pva_id;status;compare_at_price;supplier_id;supplier_price\n"
            . "{$p2['product_id']};{$p2['pva_id']};2;240;{$tenant['supplier']->id};92.5\n";
        $semiFile = UploadedFile::fake()->createWithContent('import-semi.csv', $semiCsv);

        $this->post('/api/catalog-tools/import', ['file' => $semiFile, 'commit' => 1])
            ->assertOk()
            ->assertJsonPath('data.committed', true);
        $this->assertSame(2, (int) Product::find($p2['product_id'])->statut);
        $this->assertEquals(240.0, (float) Product::find($p2['product_id'])->compare_at_price);
        $this->assertEquals(92.5, (float) SupplierPva::where(['supplier_id' => $tenant['supplier']->id, 'product_variation_attribute_id' => $p2['pva_id']])->value('price'));

        // 4. Errors block commit=1 with 422 and leave DB untouched
        $badCsv = "product_id;pva_id;cost_price\n"
            . "{$p2['product_id']};{$p2['pva_id']};not-a-number\n";
        $badFile = UploadedFile::fake()->createWithContent('import-bad.csv', $badCsv);

        $this->post('/api/catalog-tools/import', ['file' => $badFile, 'commit' => 1])
            ->assertStatus(422)
            ->assertJsonPath('data.committed', false);
        $this->assertNull(Product::find($p2['product_id'])->cost_price);
    }

    // =========================================================================
    // C-CW-7: Catalog Quality Overview & All 7 Hygiene Fixes + Collision Suffixing
    // =========================================================================

    public function test_ccw7_catalog_quality_and_all_hygiene_fixes_with_cross_tenant_isolation(): void
    {
        $tenantA = $this->createTenant('HygA');
        $tenantB = $this->createTenant('HygB');
        $this->actAsTenant($tenantA);

        // Create product with missing SKU & missing variation code, and create a pre-existing SKU collision
        $pMissingSku = $this->createProductWithPvas(
            $tenantA,
            ['title' => 'Widget', 'reference' => '', 'cost_price' => null, 'low_stock_threshold' => null, 'compare_at_price' => 50],
            1,
            100.0,
            79.0, // promo offer to verify untouched by anomaly fix
            ['code' => '']
        );
        // Pre-occupy the exact base SKU that generate_missing_skus will try ("WIDGET-{$id}") to force collision suffix "-1"!
        $expectedBaseSku = 'WIDGET-' . $pMissingSku['product_id'];
        $this->createProductWithPvas(
            $tenantA,
            ['title' => 'Collision Holder', 'reference' => $expectedBaseSku, 'cost_price' => 40, 'low_stock_threshold' => 10],
            1,
            120.0
        );

        // Product with supplier price so fill_missing_cost (from_supplier) fills it
        $pSupCost = $this->createProductWithPvas(
            $tenantA,
            ['title' => 'Supplier Costed', 'cost_price' => null, 'low_stock_threshold' => null],
            1,
            200.0
        );
        SupplierPva::create([
            'supplier_id' => $tenantA['supplier']->id,
            'product_variation_attribute_id' => $pSupCost['pva_id'],
            'price' => 88.5,
            'statut' => 1,
            'account_id' => $tenantA['account']->id,
        ]);

        // Product with price < cost anomaly
        $pMarginAnomaly = $this->createProductWithPvas(
            $tenantA,
            ['title' => 'Negative Margin Product', 'cost_price' => 150, 'compare_at_price' => 90, 'low_stock_threshold' => 5],
            1,
            100.0,
            65.0 // promo offer (offer_type_id=2)
        );

        // Duplicate categories (same normalized title "Accessories")
        $catKeep = $this->createTaxonomy($tenantA, 'Accessories');
        $catDup = $this->createTaxonomy($tenantA, '  accessories ');
        DB::table('taxonomy_product')->insert([
            [
                'account_product_id' => $pMissingSku['account_product_id'],
                'taxonomy_id' => $catKeep,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'account_product_id' => $pMissingSku['account_product_id'],
                'taxonomy_id' => $catDup,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'account_product_id' => $pSupCost['account_product_id'],
                'taxonomy_id' => $catDup,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Foreign tenant fixtures for cross-tenant isolation
        $foreignProd = $this->createProductWithPvas($tenantB, ['title' => 'Tenant B Product', 'reference' => '']);
        $foreignCat = $this->createTaxonomy($tenantB, 'Accessories');

        // 1. GET /api/overviews/catalog/quality exposes new issue buckets
        $qRes = $this->getJson('/api/overviews/catalog/quality')->assertOk()->assertJsonPath('status', 'success');
        $qData = $qRes->json('data');
        $this->assertArrayHasKey('missing_sku', $qData);
        $this->assertArrayHasKey('missing_low_stock_threshold', $qData);
        $this->assertArrayHasKey('price_margin_anomalies', $qData);
        $this->assertArrayHasKey('duplicate_categories', $qData);
        $this->assertNotEmpty($qData['missing_sku']);
        $this->assertNotEmpty($qData['price_margin_anomalies']);
        $this->assertNotEmpty($qData['duplicate_categories']);

        // 2. generate_missing_skus with collision suffixing (-1)
        $skuRes = $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'generate_missing_skus',
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->assertGreaterThanOrEqual(1, (int) $skuRes->json('data.updated_products'));
        $this->assertGreaterThanOrEqual(1, (int) $skuRes->json('data.updated_variations'));
        $this->assertGreaterThanOrEqual(2, (int) $skuRes->json('data.affected_count'));

        $generatedRef = Product::find($pMissingSku['product_id'])->reference;
        $this->assertSame($expectedBaseSku . '-1', $generatedRef);
        $generatedVarCode = ProductVariationAttribute::find($pMissingSku['pva_id'])->code;
        $this->assertNotEmpty($generatedVarCode);
        // Tenant B product untouched
        $this->assertSame('', (string) DB::table('products')->where('id', $foreignProd['product_id'])->value('reference'));

        // 3. fill_missing_cost (from_supplier)
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'fill_missing_cost',
            'cost_mode' => 'from_supplier',
            'product_ids' => [$pSupCost['product_id']],
        ])->assertOk();
        $this->assertEquals(88.5, (float) Product::find($pSupCost['product_id'])->cost_price);

        // 4. fill_missing_cost (explicit)
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'fill_missing_cost',
            'cost_mode' => 'explicit',
            'cost_price' => 42.25,
            'product_ids' => [$pMissingSku['product_id']],
        ])->assertOk();
        $this->assertEquals(42.25, (float) Product::find($pMissingSku['product_id'])->cost_price);

        // 5. apply_low_stock_threshold
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'apply_low_stock_threshold',
            'low_stock_threshold' => 11,
            'product_ids' => [$pMissingSku['product_id'], $pSupCost['product_id']],
        ])->assertOk();
        $this->assertSame(11, (int) Product::find($pMissingSku['product_id'])->low_stock_threshold);
        $this->assertSame(11, (int) Product::find($pSupCost['product_id'])->low_stock_threshold);

        // 6a. fix_price_margin_anomaly (inline: base offer updated to 180, promo offer 65 untouched!)
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'fix_price_margin_anomaly',
            'product_id' => $pMarginAnomaly['product_id'],
            'price' => 180,
            'cost_price' => 120,
            'compare_at_price' => 220,
        ])->assertOk();
        $newBasePrice = DB::table('offers as o')
            ->join('offerables as ofr', 'ofr.offer_id', '=', 'o.id')
            ->where('ofr.offerable_type', Product::class)
            ->where('ofr.offerable_id', $pMarginAnomaly['product_id'])
            ->where('o.account_id', $tenantA['account']->id)
            ->where('o.offer_type_id', 1)
            ->where('o.statut', 1)
            ->value('o.price');
        $this->assertEquals(180.0, (float) $newBasePrice);
        $this->assertEquals(65.0, (float) Offer::find($pMarginAnomaly['promo_offer_id'])->price);
        $this->assertSame(1, (int) Offer::find($pMarginAnomaly['promo_offer_id'])->statut);

        // 6b. fix_price_margin_anomaly (clear_invalid_compare_at clears pMissingSku's 50 < 100)
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'fix_price_margin_anomaly',
            'clear_invalid_compare_at' => true,
        ])->assertOk();
        $this->assertNull(Product::find($pMissingSku['product_id'])->compare_at_price);

        // 7. assign_brand
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'assign_brand',
            'brand_id' => $tenantA['brand']->id,
            'product_ids' => [$pMissingSku['product_id']],
        ])->assertOk();
        $this->assertTrue(DB::table('product_brand_source')->where('product_id', $pMissingSku['product_id'])->whereNull('deleted_at')->exists());

        // 8. assign_category
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'assign_category',
            'taxonomy_id' => $catKeep,
            'product_ids' => [$pMarginAnomaly['product_id']],
        ])->assertOk();
        $this->assertTrue(DB::table('taxonomy_product')->where(['account_product_id' => $pMarginAnomaly['account_product_id'], 'taxonomy_id' => $catKeep])->whereNull('deleted_at')->exists());

        // 9. merge_duplicate_categories (re-assigns pSupCost, deduplicates pMissingSku, soft-deletes catDup)
        $mergeRes = $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'merge_duplicate_categories',
            'target_taxonomy_id' => $catKeep,
            'source_taxonomy_ids' => [$catDup],
        ])->assertOk();
        $this->assertSame(1, (int) $mergeRes->json('data.reassigned_links'));
        $this->assertSame(1, (int) $mergeRes->json('data.deduplicated_links'));
        $this->assertNotNull(DB::table('taxonomies')->where('id', $catDup)->value('deleted_at'));
        $this->assertTrue(DB::table('taxonomy_product')->where(['account_product_id' => $pSupCost['account_product_id'], 'taxonomy_id' => $catKeep])->whereNull('deleted_at')->exists());

        // 10. Cross-tenant isolation (422 for foreign product, brand, category, merge source)
        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'fix_price_margin_anomaly',
            'product_id' => $foreignProd['product_id'],
            'price' => 50,
        ])->assertStatus(422);

        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'assign_brand',
            'brand_id' => $tenantB['brand']->id,
            'product_ids' => [$pMissingSku['product_id']],
        ])->assertStatus(422);

        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'assign_category',
            'taxonomy_id' => $foreignCat,
            'product_ids' => [$pMissingSku['product_id']],
        ])->assertStatus(422);

        $this->postJson('/api/catalog-tools/hygiene/fix', [
            'action' => 'merge_duplicate_categories',
            'target_taxonomy_id' => $catKeep,
            'source_taxonomy_ids' => [$foreignCat],
        ])->assertStatus(422);
    }
}

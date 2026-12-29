<?php

namespace Tests\Feature;

use App\Http\Controllers\CashDrawerController;
use App\Http\Controllers\InvoiceController;
use App\Models\Account;
use App\Models\AccountCompensation;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\Carrier;
use App\Models\City;
use App\Models\Compensation;
use App\Models\Compensationable;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseType;
use App\Models\Mouvement;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\OrderStatus as OrderStatusModel;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Paymentable;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\RoleType;
use App\Models\Shipment;
use App\Models\ShipmentType;
use App\Models\Source;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccessPermissionService;
use App\Services\AccountCleanupService;
use App\Services\CatalogOverviewService;
use App\Services\OperationsOverviewService;
use App\Services\PaymentLedgerService;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class FinanceQuickWinsTest extends TestCase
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
        app(AccessPermissionService::class)->forgetRequestCache();
    }

    protected function tearDown(): void
    {
        AccountContext::flush();
        app(AccessPermissionService::class)->forgetRequestCache();
        parent::tearDown();
    }

    private function createTenant(string $label = 'A', bool $asAdmin = true): array
    {
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'Fin',
            'lastname' => $label,
            'name' => 'Fin ' . $label,
            'email' => "fqw-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $account = Account::create([
            'code' => 'FQW-' . substr(uniqid(), -6),
            'title' => 'FQW Account ' . $suffix,
            'name' => 'FQW Account ' . $suffix,
            'statut' => 1,
        ]);

        $accountUser = AccountUser::create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        if ($asAdmin) {
            $adminRole = Role::firstOrCreate(
                ['name' => 'admin', 'guard_name' => 'api'],
                ['statut' => 1]
            );
            DB::table('model_has_roles')->updateOrInsert([
                'role_id' => $adminRole->id,
                'model_type' => AccountUser::class,
                'model_id' => $accountUser->id,
            ], []);
        }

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

        $carrier = Carrier::create([
            'code' => 'CAR-' . substr(uniqid(), -6),
            'title' => 'Carrier ' . $suffix,
            'account_id' => $account->id,
            'statut' => 1,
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
            'source' => $source,
            'brandSourceId' => (int) $brandSource->id,
            'warehouseId' => $rootWarehouseId,
            'carrier' => $carrier,
            'supplier' => $supplier,
            'cityId' => $cityId,
            'paymentTypeId' => $paymentTypeId,
            'paymentMethodId' => $paymentMethodId,
        ];
    }

    private function createTeammate(array $tenant, string $label = 'Mate'): array
    {
        $suffix = $label . '-' . uniqid();
        $user = User::create([
            'firstname' => 'Mate',
            'lastname' => $label,
            'name' => 'Mate ' . $label,
            'email' => "mate-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);
        $accountUser = AccountUser::create([
            'account_id' => $tenant['account']->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        return ['user' => $user, 'accountUser' => $accountUser];
    }

    private function actAsUser(User $user): void
    {
        AccountContext::flush();
        app(AccessPermissionService::class)->forgetRequestCache();
        Passport::actingAs($user, [], 'api');
        $this->actingAs($user, 'api');
    }

    private function createProductAndPva(array $tenant, array $productOverrides = [], array $pvaOverrides = []): array
    {
        $suffix = substr(uniqid(), -6);
        $productId = (int) DB::table('products')->insertGetId(array_merge([
            'code' => 'PRD-' . $suffix,
            'reference' => 'REF-' . $suffix,
            'title' => 'Product ' . $suffix,
            'statut' => Product::STATUS_ACTIVE,
            'product_type_id' => 1,
            'account_user_id' => $tenant['accountUser']->id,
            'cost_price' => null,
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

        $baseVaId = DB::table('variation_attributes')->value('id');
        if (!$baseVaId) {
            $baseVaId = DB::table('variation_attributes')->insertGetId([
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $pvaId = (int) DB::table('product_variation_attribute')->insertGetId(array_merge([
            'account_id' => $tenant['account']->id,
            'code' => 'PVA-' . $suffix,
            'product_id' => $productId,
            'variation_attribute_id' => $baseVaId,
            'statut' => 1,
            'wac_cost' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $pvaOverrides));

        return ['product_id' => $productId, 'pva_id' => $pvaId];
    }

    private function createCustomer(array $tenant): Customer
    {
        return Customer::create([
            'name' => 'Cust ' . uniqid(),
            'account_id' => $tenant['account']->id,
            'statut' => 1,
        ]);
    }

    private function createOrder(array $tenant, Customer $customer, array $overrides = []): Order
    {
        return AccountContext::run($tenant['account']->id, function () use ($tenant, $customer, $overrides) {
            return Order::create(array_merge([
                'code' => 'ORD-' . strtoupper(uniqid()),
                'customer_id' => $customer->id,
                'brand_source_id' => $tenant['brandSourceId'],
                'order_status_id' => OrderStatus::DELIVERED,
                'account_id' => $tenant['account']->id,
                'payment_type_id' => $tenant['paymentTypeId'],
                'warehouse_id' => $tenant['warehouseId'],
                'payment_method_id' => $tenant['paymentMethodId'],
                'city_id' => $tenant['cityId'],
                'type' => 'sale',
                'discount' => 0,
                'carrier_price' => 0,
                'real_carrier_price' => 0,
            ], $overrides));
        });
    }

    private function createExpenseType(int $accountUserId, string $title): ExpenseType
    {
        return ExpenseType::create([
            'code' => 'EXT-' . substr(uniqid(), -6),
            'title' => $title,
            'account_user_id' => $accountUserId,
            'statut' => 1,
        ]);
    }

    private function ensureShipmentType(): int
    {
        $id = ShipmentType::where('id', 1)->value('id') ?? ShipmentType::value('id');
        if ($id) {
            return (int) $id;
        }
        return (int) DB::table('shipment_types')->insertGetId([
            'code' => 'DEL',
            'title' => 'Delivery',
            'is_carrier' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // -------------------------------------------------------------------------
    // F-QW-1: ShipmentController & ReturnController
    // -------------------------------------------------------------------------

    public function test_fqw1_shipments_teammate_visibility_cancelled_lines_payment_math_and_pagination(): void
    {
        $tenantA = $this->createTenant('ShipA');
        $teammateA = $this->createTeammate($tenantA, 'ShipMate');
        $tenantB = $this->createTenant('ShipB');

        $shipmentTypeId = $this->ensureShipmentType();
        $product = $this->createProductAndPva($tenantA);
        $customer = $this->createCustomer($tenantA);

        // Parent + child shipment created by TEAMMATE (not actor)
        $parentShipment = Shipment::create([
            'code' => 'SHP-TEAM-' . substr(uniqid(), -5),
            'title' => 'Teammate Slip',
            'warehouse_id' => $tenantA['warehouseId'],
            'carrier_id' => $tenantA['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'account_user_id' => $teammateA['accountUser']->id,
            'statut' => 1,
        ]);

        $childShipment = Shipment::create([
            'code' => $parentShipment->code . '-C',
            'shipment_id' => $parentShipment->id,
            'warehouse_id' => $tenantA['warehouseId'],
            'carrier_id' => $tenantA['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'account_user_id' => $teammateA['accountUser']->id,
            'statut' => 1,
        ]);

        // Cross-tenant shipment (must not appear in Tenant A index)
        $foreignParent = Shipment::create([
            'code' => 'SHP-FOR-' . substr(uniqid(), -5),
            'title' => 'Foreign Slip',
            'warehouse_id' => $tenantB['warehouseId'],
            'carrier_id' => $tenantB['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => 1,
        ]);
        Shipment::create([
            'code' => $foreignParent->code . '-C',
            'shipment_id' => $foreignParent->id,
            'warehouse_id' => $tenantB['warehouseId'],
            'carrier_id' => $tenantB['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => 1,
        ]);

        // Order attached to childShipment: 500 active gross, 999 cancelled lines (statuses 2 and 3), 0 discount, 40 shipping
        $order = $this->createOrder($tenantA, $customer, [
            'shipment_id' => $childShipment->id,
            'discount' => 0,
            'real_carrier_price' => 40,
        ]);

        OrderPva::create([
            'order_id' => $order->id,
            'product_variation_attribute_id' => $product['pva_id'],
            'quantity' => 2,
            'price' => 250,
            'realprice' => 250,
            'order_status_id' => OrderStatus::DELIVERED,
            'account_user_id' => $teammateA['accountUser']->id,
        ]);
        OrderPva::create([
            'order_id' => $order->id,
            'product_variation_attribute_id' => $product['pva_id'],
            'quantity' => 1,
            'price' => 333,
            'realprice' => 333,
            'order_status_id' => 2, // Cancelled line — must be excluded
            'account_user_id' => $teammateA['accountUser']->id,
        ]);
        OrderPva::create([
            'order_id' => $order->id,
            'product_variation_attribute_id' => $product['pva_id'],
            'quantity' => 1,
            'price' => 666,
            'realprice' => 666,
            'order_status_id' => 3, // Cancelled line — must be excluded
            'account_user_id' => $teammateA['accountUser']->id,
        ]);

        // Carrier fee outflow (40) + full cash inflow (460) => orders_net_expected=460, cash_received=460, remaining_balance=0
        Transaction::create([
            'code' => 'TX-FEE-' . uniqid(),
            'account_user_id' => $teammateA['accountUser']->id,
            'transaction_type' => Shipment::class,
            'transaction_id' => $parentShipment->id,
            'amount' => 40,
            'direction' => 'out',
            'category' => 'carrier_fee',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);
        Transaction::create([
            'code' => 'TX-CASH-' . uniqid(),
            'account_user_id' => $teammateA['accountUser']->id,
            'transaction_type' => Shipment::class,
            'transaction_id' => $parentShipment->id,
            'amount' => 460,
            'direction' => 'in',
            'category' => 'shipment',
            'transaction_type_id' => 1,
            'statut' => 1,
        ]);

        $this->actAsUser($tenantA['user']);

        // 1. Index shows teammate slip, excludes foreign slip, excludes cancelled order_pva lines, and remaining_balance=0
        $indexRes = $this->getJson('/api/shipments?pagination[per_page]=25&pagination[current_page]=0')
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $rows = collect($indexRes->json('data'));
        $row = $rows->firstWhere('id', $parentShipment->id);
        $this->assertNotNull($row, 'Teammate shipment slip must be visible in account index.');
        $this->assertNull($rows->firstWhere('id', $foreignParent->id), 'Cross-tenant shipment slip must not leak.');
        $this->assertEquals(500.0, (float) $row['total']);
        $this->assertEquals(40.0, (float) $row['shipping']);
        $this->assertEquals(460.0, (float) $row['paid']);
        $this->assertEquals(420.0, (float) $row['net_paid']);
        $this->assertEquals(0.0, (float) $row['remaining_balance']);

        // Print JSON uses same math without double-subtracting carrier fees
        $printRes = $this->getJson("/api/shipments/print/{$parentShipment->id}")
            ->assertOk()
            ->assertJsonPath('statut', 1);
        $this->assertEquals(500.0, (float) $printRes->json('data.totals.orders_gross_total'));
        $this->assertEquals(460.0, (float) $printRes->json('data.totals.orders_net_total'));
        $this->assertEquals(460.0, (float) $printRes->json('data.totals.cash_received'));
        $this->assertEquals(0.0, (float) $printRes->json('data.totals.total_amount'));

        // 2. Add a reversal outflow (60) => cash_received drops to 400, remaining_balance becomes 60
        Transaction::create([
            'code' => 'TX-REV-' . uniqid(),
            'account_user_id' => $teammateA['accountUser']->id,
            'transaction_type' => Shipment::class,
            'transaction_id' => $parentShipment->id,
            'amount' => 60,
            'direction' => 'out',
            'category' => 'reversal',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        $indexAfterRev = $this->getJson('/api/shipments?pagination[per_page]=25&pagination[current_page]=0')->assertOk();
        $rowAfterRev = collect($indexAfterRev->json('data'))->firstWhere('id', $parentShipment->id);
        $this->assertEquals(400.0, (float) $rowAfterRev['paid']);
        $this->assertEquals(60.0, (float) $rowAfterRev['remaining_balance']);

        // 3. edit() server pagination (per_page=2, current_page=0 & 1) and summary
        $editPage0 = $this->getJson(
            "/api/shipments/{$parentShipment->id}/edit?transactions[active][pagination][per_page]=2&transactions[active][pagination][current_page]=0&transactions[active][sort][0][order]=asc"
        )->assertOk();

        $activeTx0 = $editPage0->json('data.transactions.active');
        $this->assertSame(3, (int) $activeTx0['total']);
        $this->assertSame(2, (int) $activeTx0['per_page']);
        $this->assertSame(1, (int) $activeTx0['current_page']);
        $this->assertCount(2, $activeTx0['data']);
        $this->assertArrayHasKey('direction', $activeTx0['data'][0]);
        $this->assertArrayHasKey('category', $activeTx0['data'][0]);
        $this->assertEquals(400.0, (float) $activeTx0['summary']['cash_received']);
        $this->assertEquals(360.0, (float) $activeTx0['summary']['net_paid']);
        $this->assertEquals(100.0, (float) $activeTx0['summary']['withdrawals_total']);
        $this->assertEquals(460.0, (float) $activeTx0['summary']['orders_net_expected']);
        $this->assertEquals(60.0, (float) $activeTx0['summary']['remaining_balance']);

        $editPage1 = $this->getJson(
            "/api/shipments/{$parentShipment->id}/edit?transactions[active][pagination][per_page]=2&transactions[active][pagination][current_page]=1&transactions[active][sort][0][order]=asc"
        )->assertOk();
        $this->assertCount(1, $editPage1->json('data.transactions.active.data'));
        $this->assertSame(2, (int) $editPage1->json('data.transactions.active.current_page'));
    }

    public function test_fqw1_return_controller_enforces_account_scoping(): void
    {
        $tenantA = $this->createTenant('RetA');
        $teammateA = $this->createTeammate($tenantA, 'RetMate');
        $tenantB = $this->createTenant('RetB');

        $mateReturn = Mouvement::create([
            'code' => 'RET-MATE-' . substr(uniqid(), -5),
            'mouvement_type_id' => 1,
            'to_warehouse' => $tenantA['warehouseId'],
            'account_user_id' => $teammateA['accountUser']->id,
            'statut' => 0,
        ]);

        $foreignReturn = Mouvement::create([
            'code' => 'RET-FOR-' . substr(uniqid(), -5),
            'mouvement_type_id' => 1,
            'to_warehouse' => $tenantB['warehouseId'],
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => 0,
        ]);

        $this->actAsUser($tenantA['user']);

        $indexRes = $this->getJson('/api/returns')->assertOk()->assertJsonPath('statut', 1);
        $ids = collect($indexRes->json('data'))->pluck('id')->all();
        $this->assertContains($mateReturn->id, $ids, 'Teammate return should appear in index.');
        $this->assertNotContains($foreignReturn->id, $ids, 'Cross-tenant return must not appear in index.');

        $this->getJson("/api/returns/{$mateReturn->id}/edit")->assertOk()->assertJsonPath('statut', 1);
        $this->getJson("/api/returns/{$foreignReturn->id}/edit")->assertStatus(404);
        $this->deleteJson("/api/returns/{$foreignReturn->id}")->assertStatus(404);
        $this->assertNotNull(Mouvement::find($foreignReturn->id), 'Cross-tenant return must remain intact.');
    }

    // -------------------------------------------------------------------------
    // F-QW-2: OperationsOverviewService & CatalogOverviewService & InventoryCostService
    // -------------------------------------------------------------------------

    public function test_fqw2_expenses_breakdown_splits_categories_without_row_multiplication_and_net_profit_margin_deducts_all_costs(): void
    {
        $tenantA = $this->createTenant('OvA');
        $tenantB = $this->createTenant('OvB');

        $now = CarbonImmutable::now();
        $range = [$now->startOfDay(), $now->endOfDay()];
        $prevRange = [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()];
        $dates = ['current' => $range, 'previous' => $prevRange];

        // --- Part 1: expensesBreakdown() ---
        // Create a payroll root payment with 3 paymentables lines to prove ZERO LEFT JOIN row multiplication
        $payrollRoot = Payment::create([
            'code' => 'PAY-PR-' . uniqid(),
            'description' => 'Monthly Payroll',
            'date_debut' => $now->toDateString(),
            'date_end' => $now->toDateString(),
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_type' => 'payroll',
            'statut' => 2,
        ]);
        for ($i = 0; $i < 3; $i++) {
            Paymentable::create([
                'account_user_id' => $tenantA['accountUser']->id,
                'paymentable_type' => AccountUser::class,
                'paymentable_id' => $tenantA['accountUser']->id,
                'payment_id' => $payrollRoot->id,
                'amount' => 100,
                'commission' => 100,
                'line_type' => 'salary',
                'statut' => 1,
            ]);
        }
        $payrollSettlement = Payment::create([
            'code' => 'SET-PR-' . uniqid(),
            'payment_id' => $payrollRoot->id,
            'date_debut' => $now->toDateString(),
            'date_end' => $now->toDateString(),
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_type' => 'settlement',
            'settlement_amount' => 300,
            'statut' => 1,
        ]);
        Transaction::create([
            'code' => 'TX-PR-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => $payrollSettlement->id,
            'amount' => 300,
            'direction' => 'out',
            'category' => 'payroll',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // Supplier payment
        $supplierRoot = Payment::create([
            'code' => 'PAY-SUP-' . uniqid(),
            'date_debut' => $now->toDateString(),
            'date_end' => $now->toDateString(),
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_type' => 'supplier',
            'statut' => 2,
        ]);
        Transaction::create([
            'code' => 'TX-SUP-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => $supplierRoot->id,
            'amount' => 200,
            'direction' => 'out',
            'category' => 'supplier',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // Carrier payout
        Transaction::create([
            'code' => 'TX-CAR-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Shipment::class,
            'transaction_id' => 1,
            'amount' => 150,
            'direction' => 'out',
            'category' => 'carrier_fee',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // Commission payment
        Transaction::create([
            'code' => 'TX-COM-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => 999999,
            'amount' => 100,
            'direction' => 'out',
            'category' => 'commission',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // Operating expense (linked to Expense model -> also feeds finance $current['expenses'] = 50)
        $expType = $this->createExpenseType($tenantA['accountUser']->id, 'Office Rent');
        $expense = Expense::create([
            'code' => 'EXP-OV-' . uniqid(),
            'description' => 'Monthly rent',
            'date' => $now->toDateString(),
            'amount' => 50,
            'account_user_id' => $tenantA['accountUser']->id,
            'expense_type_id' => $expType->id,
            'statut' => 1,
        ]);
        Transaction::create([
            'code' => 'TX-EXP-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Expense::class,
            'transaction_id' => $expense->id,
            'amount' => 50,
            'direction' => 'out',
            'category' => 'expense',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // Noise that MUST be excluded: soft-deleted tx, legacy_duplicate tx, cross-tenant tx
        $deletedTx = Transaction::create([
            'code' => 'TX-DEL-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => $payrollSettlement->id,
            'amount' => 999,
            'direction' => 'out',
            'category' => 'payroll',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);
        $deletedTx->delete();

        Transaction::create([
            'code' => 'TX-DUP-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => $payrollSettlement->id,
            'amount' => 888,
            'direction' => 'out',
            'category' => 'legacy_duplicate',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        Transaction::create([
            'code' => 'TX-FOR-' . uniqid(),
            'account_user_id' => $tenantB['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => 1,
            'amount' => 777,
            'direction' => 'out',
            'category' => 'payroll',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // --- Part 2: netProfitMargin() & CatalogOverviewService::grossProfit() ---
        // Product with NO cost_price and NO wac_cost, only supplier_pva:
        // - Tenant A active supplier_pva price = 200 (MUST be used)
        // - Tenant A inactive supplier_pva price = 999 (statut=0 -> MUST be excluded)
        // - Tenant B active supplier_pva price = 999 (other tenant -> MUST be excluded)
        $prod = $this->createProductAndPva($tenantA, ['cost_price' => 0], ['wac_cost' => 0]);
        DB::table('supplier_pva')->insert([
            [
                'account_id' => $tenantA['account']->id,
                'supplier_id' => $tenantA['supplier']->id,
                'product_variation_attribute_id' => $prod['pva_id'],
                'price' => 200,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'account_id' => $tenantA['account']->id,
                'supplier_id' => $tenantA['supplier']->id,
                'product_variation_attribute_id' => $prod['pva_id'],
                'price' => 999,
                'statut' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'account_id' => $tenantB['account']->id,
                'supplier_id' => $tenantB['supplier']->id,
                'product_variation_attribute_id' => $prod['pva_id'],
                'price' => 999,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $customer = $this->createCustomer($tenantA);

        // Delivered order 1: real_carrier_price=40 (takes precedence over carrier_price=90)
        // Active line: 1 * 600 = 600 revenue, COGS = 200. Cancelled line (status 2): 500 (MUST be excluded).
        $order1 = $this->createOrder($tenantA, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'carrier_price' => 90,
            'real_carrier_price' => 40,
        ]);
        OrderPva::create([
            'order_id' => $order1->id,
            'product_variation_attribute_id' => $prod['pva_id'],
            'quantity' => 1,
            'price' => 600,
            'realprice' => 600,
            'order_status_id' => OrderStatus::DELIVERED,
            'account_user_id' => $tenantA['accountUser']->id,
        ]);
        OrderPva::create([
            'order_id' => $order1->id,
            'product_variation_attribute_id' => $prod['pva_id'],
            'quantity' => 1,
            'price' => 500,
            'realprice' => 500,
            'order_status_id' => 2, // Cancelled line
            'account_user_id' => $tenantA['accountUser']->id,
        ]);

        // Delivered order 2: real_carrier_price=0 => falls back to carrier_price=60
        // Active line: 1 * 400 = 400 revenue, COGS = 200.
        $order2 = $this->createOrder($tenantA, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'carrier_price' => 60,
            'real_carrier_price' => 0,
        ]);
        OrderPva::create([
            'order_id' => $order2->id,
            'product_variation_attribute_id' => $prod['pva_id'],
            'quantity' => 1,
            'price' => 400,
            'realprice' => 400,
            'order_status_id' => OrderStatus::DELIVERED,
            'account_user_id' => $tenantA['accountUser']->id,
        ]);

        // Booked commission: active (50) + cancelled root payment commission (999 -> must be excluded)
        $activeComPay = Payment::create([
            'code' => 'PAY-COMA-' . uniqid(),
            'date_debut' => $now->toDateString(),
            'date_end' => $now->toDateString(),
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_type' => 'payroll',
            'statut' => 1,
        ]);
        Paymentable::create([
            'account_user_id' => $tenantA['accountUser']->id,
            'paymentable_type' => Order::class,
            'paymentable_id' => $order1->id,
            'payment_id' => $activeComPay->id,
            'amount' => 50,
            'commission' => 50,
            'line_type' => 'commission',
            'statut' => 1,
        ]);

        $cancelledComPay = Payment::create([
            'code' => 'PAY-COMC-' . uniqid(),
            'date_debut' => $now->toDateString(),
            'date_end' => $now->toDateString(),
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_type' => 'payroll',
            'statut' => PaymentLedgerService::STATUS_CANCELLED,
        ]);
        Paymentable::create([
            'account_user_id' => $tenantA['accountUser']->id,
            'paymentable_type' => Order::class,
            'paymentable_id' => $order2->id,
            'payment_id' => $cancelledComPay->id,
            'amount' => 999,
            'commission' => 999,
            'line_type' => 'commission',
            'statut' => 1,
        ]);

        /** @var CatalogOverviewService $catalogService */
        $catalogService = app(CatalogOverviewService::class);
        $gross = $catalogService->grossProfit($range, $tenantA['account']->id);
        $this->assertEquals(1000.0, $gross['revenue'], 'Cancelled line must be excluded from grossProfit revenue.');
        $this->assertEquals(400.0, $gross['cost'], 'Only active tenant supplier_pva (200 * 2) should be used for COGS.');

        /** @var OperationsOverviewService $opsService */
        $opsService = app(OperationsOverviewService::class);
        $finance = $opsService->finance($dates, $tenantA['account']->id);

        // Verify breakdown buckets and ZERO row multiplication
        $breakdown = collect($finance['expenses_breakdown'])->keyBy('category');
        $this->assertEquals(300.0, (float) $breakdown['Payroll']->amount);
        $this->assertEquals(200.0, (float) $breakdown['Supplier Payments']->amount);
        $this->assertEquals(150.0, (float) $breakdown['Carrier Payouts']->amount);
        $this->assertEquals(100.0, (float) $breakdown['Commissions']->amount);
        $this->assertEquals(50.0, (float) $breakdown['Office Rent']->amount);
        $this->assertEquals(800.0, round((float) $breakdown->sum('amount'), 2));

        // Net profit margin:
        // Revenue = 1000, COGS = 400, Carrier fees = 40 + 60 = 100, Active commissions = 50, Expenses = 50
        // Net profit = 1000 - 400 - 100 - 50 - 50 = 400 => 40.0%
        $this->assertEquals(40.0, $finance['summary']['net_profit_margin']['value']);
    }

    // -------------------------------------------------------------------------
    // F-QW-3: ExpenseController scoping & destroy cancelling linked root payment
    // -------------------------------------------------------------------------

    public function test_fqw3_expense_type_scoping_and_destroy_cancels_linked_root_payment(): void
    {
        $tenantA = $this->createTenant('ExpA');
        $tenantB = $this->createTenant('ExpB');

        $typeA = $this->createExpenseType($tenantA['accountUser']->id, 'Tenant A Expense Type');
        $typeB = $this->createExpenseType($tenantB['accountUser']->id, 'Tenant B Expense Type');

        $this->actAsUser($tenantA['user']);

        // 1. create() returns tenant A's expense types and excludes tenant B's
        $createRes = $this->getJson('/api/expenses/create')->assertOk()->assertJsonPath('statut', 1);
        $typeIds = collect($createRes->json('data.expense_types'))->pluck('id')->all();
        $this->assertContains($typeA->id, $typeIds);
        $this->assertNotContains($typeB->id, $typeIds);

        // 2. store() rejects cross-tenant expense_type_id with 422
        $this->postJson('/api/expenses', [
            'amount' => 120,
            'date' => now()->toDateString(),
            'description' => 'Cross-tenant type attempt',
            'expense_type_id' => $typeB->id,
        ])->assertStatus(422);

        // 3. store() valid unpaid expense -> appears in workspace summary.remaining
        $created = $this->postJson('/api/expenses', [
            'amount' => 180,
            'date' => now()->toDateString(),
            'description' => 'Deletable Office Supplies',
            'expense_type_id' => $typeA->id,
        ])->assertOk()->json('data.0');

        $expenseId = $created['id'];
        $rootPaymentId = $created['payment']['id'];
        $this->assertNotNull($rootPaymentId);

        $beforeWorkspace = $this->getJson('/api/payments/workspace')->assertOk();
        $this->assertEquals(180.0, (float) $beforeWorkspace->json('data.summary.remaining'));

        // 4. destroy() cancels linked root payment (statut=4) with audit event & removes from summary.remaining
        $this->deleteJson("/api/expenses/{$expenseId}")->assertOk()->assertJsonPath('statut', 1);

        $rootPayment = Payment::findOrFail($rootPaymentId);
        $this->assertSame(PaymentLedgerService::STATUS_CANCELLED, (int) $rootPayment->statut);
        $this->assertSame('cancelled', $rootPayment->event_type);
        $this->assertTrue(
            Payment::where('payment_id', $rootPaymentId)
                ->where('payment_type', 'audit')
                ->where('event_type', 'cancelled')
                ->exists(),
            'Audit event must be appended when linked root payment is cancelled.'
        );

        $afterWorkspace = $this->getJson('/api/payments/workspace')->assertOk();
        $this->assertEquals(0.0, (float) $afterWorkspace->json('data.summary.remaining'));
    }

    // -------------------------------------------------------------------------
    // F-QW-4: BonusController, SalaryController, CommissionController, RoleController
    // -------------------------------------------------------------------------

    public function test_fqw4_bonus_salary_commission_controllers_enforce_tenant_scoping_and_fixes(): void
    {
        $tenantA = $this->createTenant('CompA');
        $tenantB = $this->createTenant('CompB');

        $salaryComp = Compensation::where('compensation_type_id', 1)->first()
            ?? Compensation::create(['code' => 'CSAL', 'title' => 'Salary', 'compensation_type_id' => 1, 'statut' => 1]);
        $commComp = Compensation::where('compensation_type_id', 2)->first()
            ?? Compensation::create(['code' => 'CCOM', 'title' => 'Commission', 'compensation_type_id' => 2, 'statut' => 1]);
        $bonusComp = Compensation::where('compensation_type_id', 3)->first()
            ?? Compensation::create(['code' => 'CBON', 'title' => 'Bonus', 'compensation_type_id' => 3, 'statut' => 1]);

        // Bonus records
        $bonusA = AccountCompensation::create([
            'code' => 'BON-A-' . substr(uniqid(), -5),
            'title' => 'Bonus A',
            'compensation_id' => $bonusComp->id,
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);
        $bonusB = AccountCompensation::create([
            'code' => 'BON-B-' . substr(uniqid(), -5),
            'title' => 'Bonus B',
            'compensation_id' => $bonusComp->id,
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => 1,
        ]);

        // Salary records (missing defaultSalary on purpose for Tenant A!)
        $salaryA = AccountCompensation::create([
            'code' => 'SAL-A-' . substr(uniqid(), -5),
            'title' => 'Salary A No Default',
            'compensation_id' => $salaryComp->id,
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);
        $salaryB = AccountCompensation::create([
            'code' => 'SAL-B-' . substr(uniqid(), -5),
            'title' => 'Salary B Foreign',
            'compensation_id' => $salaryComp->id,
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => 1,
        ]);

        // Commission records
        $commA = AccountCompensation::create([
            'code' => 'COM-A-' . substr(uniqid(), -5),
            'title' => 'Commission A',
            'compensation_id' => $commComp->id,
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);
        Compensationable::create([
            'account_compensation_id' => $commA->id,
            'account_user_id' => $tenantA['accountUser']->id,
            'amount' => 10,
            'commission' => 5,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'statut' => 1,
        ]);
        $commB = AccountCompensation::create([
            'code' => 'COM-B-' . substr(uniqid(), -5),
            'title' => 'Commission B Foreign',
            'compensation_id' => $commComp->id,
            'account_user_id' => $tenantB['accountUser']->id,
            'statut' => 1,
        ]);

        $this->actAsUser($tenantA['user']);

        // --- BonusController ---
        $this->getJson('/api/bonuses')->assertOk(); // Must not crash on ->sourcs
        $this->getJson("/api/bonuses/{$bonusB->id}/edit")->assertStatus(404);
        $this->putJson("/api/bonuses/{$bonusB->id}", [
            ['id' => $bonusB->id, 'statut' => 1],
        ])->assertStatus(422);
        $this->deleteJson("/api/bonuses/{$bonusB->id}")->assertStatus(404);
        $this->getJson("/api/bonuses/{$bonusA->id}/edit")->assertOk();

        // --- SalaryController ---
        $salIndex = $this->getJson('/api/salaries')->assertOk();
        $salRow = collect($salIndex->json('data'))->firstWhere('id', $salaryA->id);
        $this->assertNotNull($salRow);
        $this->assertNull($salRow['amount']);

        $this->getJson("/api/salaries/{$salaryA->id}/edit?salaryInfo=1")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        // Update salary with missing defaultSalary creates one cleanly
        $this->putJson("/api/salaries/{$salaryA->id}", [
            ['id' => $salaryA->id, 'amount' => 3200, 'statut' => 1, 'effective_date' => '2026-02-01'],
        ])->assertOk()->assertJsonPath('statut', 1);
        $this->assertSame(1, $salaryA->fresh()->defaultSalary()->count());

        // Cross-tenant salary blocked
        $this->getJson("/api/salaries/{$salaryB->id}/edit?salaryInfo=1")->assertStatus(404);
        $this->putJson("/api/salaries/{$salaryB->id}", [
            ['id' => $salaryB->id, 'amount' => 9999, 'statut' => 1],
        ])->assertStatus(422);
        $this->deleteJson("/api/salaries/{$salaryB->id}")->assertStatus(404);

        // --- CommissionController ---
        $role = Role::where('guard_name', 'api')->firstOrFail();
        $orderStatusId = OrderStatusModel::value('id') ?? 7;

        // Accepts rolesToActive / statusesToActive AND early end_date >= start_date (in the past relative to future, >= 2026-01-01)
        $this->putJson("/api/commissions/{$commA->id}", [
            [
                'id' => $commA->id,
                'statut' => 1,
                'start_date' => '2026-01-01',
                'end_date' => '2026-01-15',
                'rolesToActive' => [$role->id],
                'statusesToActive' => [$orderStatusId],
            ],
        ])->assertOk()->assertJsonPath('statut', 1);

        // Rejects end_date < start_date
        $this->putJson("/api/commissions/{$commA->id}", [
            [
                'id' => $commA->id,
                'statut' => 1,
                'start_date' => '2026-03-01',
                'end_date' => '2026-02-01',
            ],
        ])->assertStatus(422);

        // Blocks cross-tenant commission
        $this->getJson("/api/commissions/{$commB->id}/edit?commissionInfo=1")->assertStatus(404);
        $this->putJson("/api/commissions/{$commB->id}", [
            ['id' => $commB->id, 'statut' => 1],
        ])->assertStatus(422);
        $this->deleteJson("/api/commissions/{$commB->id}")->assertStatus(404);
    }

    public function test_fqw4_role_controller_guards_admin_names_profiles_ownership_and_bumps_access_version(): void
    {
        $tenantA = $this->createTenant('RoleA');
        $tenantB = $this->createTenant('RoleB');
        $roleTypeId = (int) (RoleType::value('id') ?? DB::table('role_types')->insertGetId([
            'code' => 'RT', 'title' => 'Custom', 'statut' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));

        // Foreign role owned by Tenant B
        $foreignRole = Role::create([
            'name' => 'foreign-role-' . uniqid(),
            'guard_name' => 'api',
            'statut' => 1,
            'role_type_id' => $roleTypeId,
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => $foreignRole->id,
            'model_type' => Account::class,
            'model_id' => $tenantB['account']->id,
        ]);

        $this->actAsUser($tenantA['user']);

        // 1. store() rejects normalized reserved admin names and admin profile promotion (422)
        $this->postJson('/api/roles', [
            ['name' => '  AdMiN  ', 'role_type_id' => $roleTypeId],
        ])->assertStatus(422);

        $this->postJson('/api/roles', [
            ['name' => '  Super Admin ', 'role_type_id' => $roleTypeId],
        ])->assertStatus(422);

        $this->postJson('/api/roles', [
            ['name' => 'Sneaky Role ' . uniqid(), 'role_type_id' => $roleTypeId, 'access_profile' => 'admin', 'auto_sync_permissions' => true],
        ])->assertStatus(422);

        // 2. store() creates normal role, defaults auto_sync_permissions=false, bumps access_version
        $versionBeforeStore = (int) $tenantA['accountUser']->fresh()->access_version;
        $storeRes = $this->postJson('/api/roles', [
            ['name' => 'Custom Finance Reviewer ' . uniqid(), 'role_type_id' => $roleTypeId],
        ])->assertOk()->assertJsonPath('statut', 1);

        $roleId = (int) $storeRes->json('data.0.id');
        $this->assertFalse((bool) Role::findOrFail($roleId)->auto_sync_permissions);
        $this->assertGreaterThan($versionBeforeStore, (int) $tenantA['accountUser']->fresh()->access_version);

        // 3. update() rejects reserved admin name, admin profile promotion, and out-of-account role ID (422)
        $this->putJson("/api/roles/{$roleId}", [
            ['id' => $roleId, 'name' => '  OWNER  '],
        ])->assertStatus(422);

        $this->putJson("/api/roles/{$roleId}", [
            ['id' => $roleId, 'name' => 'Still Custom ' . uniqid(), 'access_profile' => 'super_admin'],
        ])->assertStatus(422);

        $this->putJson("/api/roles/{$foreignRole->id}", [
            ['id' => $foreignRole->id, 'name' => 'Hijacked Foreign ' . uniqid()],
        ])->assertStatus(422);

        // Valid update bumps access_version
        $versionBeforeUpdate = (int) $tenantA['accountUser']->fresh()->access_version;
        $this->putJson("/api/roles/{$roleId}", [
            ['id' => $roleId, 'name' => 'Renamed Reviewer ' . uniqid(), 'statut' => 1],
        ])->assertOk()->assertJsonPath('statut', 1);
        $this->assertGreaterThan($versionBeforeUpdate, (int) $tenantA['accountUser']->fresh()->access_version);

        // 4. destroy() blocks foreign role (404), template/admin roles (422), and returns 'data' (no trailing space)
        $this->deleteJson("/api/roles/{$foreignRole->id}")->assertStatus(404);

        $templateRole = Role::whereNotNull('template_key')->where('guard_name', 'api')->first();
        if ($templateRole) {
            $this->deleteJson("/api/roles/{$templateRole->id}")->assertStatus(422);
        }

        $adminRole = Role::where('guard_name', 'api')->where('name', 'admin')->first();
        if ($adminRole) {
            $this->deleteJson("/api/roles/{$adminRole->id}")->assertStatus(422);
        }

        $delRes = $this->deleteJson("/api/roles/{$roleId}")->assertOk()->assertJsonPath('statut', 1);
        $delPayload = $delRes->json();
        $this->assertArrayHasKey('data', $delPayload);
        $this->assertArrayNotHasKey('data ', $delPayload);
    }

    // -------------------------------------------------------------------------
    // F-QW-6: AccountCleanupService financial ledger protection
    // -------------------------------------------------------------------------

    public function test_fqw6_account_cleanup_exposes_financial_counts_and_blocks_deletion_even_with_force(): void
    {
        $tenant = $this->createTenant('CleanFin');

        // 0 orders, but 1 payment + 1 transaction + 1 expense + 1 shipment
        $payment = Payment::create([
            'code' => 'PAY-CLN-' . uniqid(),
            'date_debut' => now()->toDateString(),
            'date_end' => now()->toDateString(),
            'account_user_id' => $tenant['accountUser']->id,
            'payment_type' => 'manual',
            'statut' => 1,
        ]);
        Transaction::create([
            'code' => 'TX-CLN-' . uniqid(),
            'account_user_id' => $tenant['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => $payment->id,
            'amount' => 50,
            'direction' => 'out',
            'category' => 'manual',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);
        $expType = $this->createExpenseType($tenant['accountUser']->id, 'Cleanup Type');
        Expense::create([
            'code' => 'EXP-CLN-' . uniqid(),
            'description' => 'Cleanup Expense',
            'date' => now()->toDateString(),
            'amount' => 25,
            'account_user_id' => $tenant['accountUser']->id,
            'expense_type_id' => $expType->id,
            'statut' => 1,
        ]);
        Shipment::create([
            'code' => 'SHP-CLN-' . uniqid(),
            'warehouse_id' => $tenant['warehouseId'],
            'carrier_id' => $tenant['carrier']->id,
            'shipment_type_id' => $this->ensureShipmentType(),
            'account_user_id' => $tenant['accountUser']->id,
            'statut' => 1,
        ]);

        /** @var AccountCleanupService $cleanup */
        $cleanup = app(AccountCleanupService::class);

        $listed = collect($cleanup->listAccounts())->firstWhere('id', $tenant['account']->id);
        $this->assertNotNull($listed);
        $this->assertSame(0, $listed['orders_count']);
        $this->assertSame(1, $listed['payments_count']);
        $this->assertSame(1, $listed['transactions_count']);
        $this->assertSame(1, $listed['expenses_count']);
        $this->assertSame(1, $listed['shipments_count']);
        $this->assertSame(4, $listed['financial_records_count']);
        $this->assertFalse($listed['is_empty']);
        $this->assertTrue($listed['is_protected']);
        $this->assertFalse($listed['can_delete']);
        $this->assertNotEmpty($listed['block_reason']);

        $inspected = $cleanup->inspectAccount($tenant['account']->id);
        $this->assertSame(1, $inspected['payments_count']);
        $this->assertSame(1, $inspected['transactions_count']);
        $this->assertSame(1, $inspected['expenses_count']);
        $this->assertSame(1, $inspected['shipments_count']);
        $this->assertSame(4, $inspected['financial_records_count']);

        $this->expectException(\Exception::class);
        $cleanup->deleteAccount($tenant['account']->id, null, true);
    }

    // -------------------------------------------------------------------------
    // F-QW-7: Expense filters & 3 streaming CSV exports + BOM + formula escaping + RBAC 403
    // -------------------------------------------------------------------------

    public function test_fqw7_expense_filters_and_csv_exports_with_bom_escaping_scoping_and_403(): void
    {
        $tenantA = $this->createTenant('ExpCsvA');
        $tenantB = $this->createTenant('ExpCsvB');

        $typeA1 = $this->createExpenseType($tenantA['accountUser']->id, 'Marketing');
        $typeA2 = $this->createExpenseType($tenantA['accountUser']->id, 'Software');
        $typeB = $this->createExpenseType($tenantB['accountUser']->id, 'Foreign Type');

        $this->actAsUser($tenantA['user']);

        // Paid expense with formula-injection description on 2026-06-10
        $expPaid = $this->postJson('/api/expenses', [
            'amount' => 250,
            'date' => '2026-06-10',
            'description' => '=SUM(A1:A2) Promo Ads',
            'expense_type_id' => $typeA1->id,
            'paid_now' => true,
            'payment_method_id' => $tenantA['paymentMethodId'],
            'settlement_reference' => 'CSV-PAID-' . uniqid(),
        ])->assertOk()->json('data.0');

        // Pending expense on 2026-06-20
        $expPending = $this->postJson('/api/expenses', [
            'amount' => 90,
            'date' => '2026-06-20',
            'description' => '+HYPERLINK("http://evil") SaaS',
            'expense_type_id' => $typeA2->id,
        ])->assertOk()->json('data.0');

        // Foreign tenant expense (must never leak in exports)
        $this->actAsUser($tenantB['user']);
        $expForeign = $this->postJson('/api/expenses', [
            'amount' => 555,
            'date' => '2026-06-10',
            'description' => 'SECRET_FOREIGN_EXPENSE',
            'expense_type_id' => $typeB->id,
            'paid_now' => true,
            'payment_method_id' => $tenantB['paymentMethodId'],
            'settlement_reference' => 'CSV-FOR-' . uniqid(),
        ])->assertOk()->json('data.0');

        $this->actAsUser($tenantA['user']);

        // 1. GET /api/expenses filters
        $filtered = $this->getJson(
            "/api/expenses?start_date=2026-06-01&end_date=2026-06-15&expense_type_id={$typeA1->id}&payment_statut=2&search=Promo"
        )->assertOk();
        $ids = collect($filtered->json('data.data'))->pluck('id')->all();
        $this->assertSame([$expPaid['id']], $ids);

        $pendingFiltered = $this->getJson('/api/expenses?payment_statut=1&search=SaaS')->assertOk();
        $this->assertSame([$expPending['id']], collect($pendingFiltered->json('data.data'))->pluck('id')->all());

        // 2. GET /api/expenses/export
        $expCsvRes = $this->get('/api/expenses/export?start_date=2026-06-01&end_date=2026-06-30')
            ->assertOk();
        $this->assertStringContainsString('text/csv', strtolower((string) $expCsvRes->headers->get('content-type')));
        $expCsv = $expCsvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $expCsv);
        $this->assertStringContainsString("'=SUM(A1:A2) Promo Ads", $expCsv);
        $this->assertStringContainsString("'+HYPERLINK", $expCsv);
        $this->assertStringNotContainsString('SECRET_FOREIGN_EXPENSE', $expCsv);

        // 3. GET /api/payments/workspace/export
        $wsCsvRes = $this->get('/api/payments/workspace/export?start_date=2026-06-01&end_date=2026-06-30')
            ->assertOk();
        $this->assertStringContainsString('text/csv', strtolower((string) $wsCsvRes->headers->get('content-type')));
        $wsCsv = $wsCsvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $wsCsv);
        $this->assertStringContainsString("'=SUM(A1:A2) Promo Ads", $wsCsv);
        $this->assertStringNotContainsString('SECRET_FOREIGN_EXPENSE', $wsCsv);
        $this->assertStringNotContainsString($expForeign['code'], $wsCsv);

        // 4. GET /api/payments/movements/export
        Transaction::create([
            'code' => 'TX-INJ-' . uniqid(),
            'title' => '@CMD|calc',
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Payment::class,
            'transaction_id' => $expPaid['payment']['id'],
            'amount' => 12,
            'direction' => 'out',
            'category' => 'manual',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);
        $movCsvRes = $this->get('/api/payments/movements/export')
            ->assertOk();
        $this->assertStringContainsString('text/csv', strtolower((string) $movCsvRes->headers->get('content-type')));
        $movCsv = $movCsvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $movCsv);
        $this->assertStringContainsString("'@CMD|calc", $movCsv);
        $this->assertStringNotContainsString('SECRET_FOREIGN_EXPENSE', $movCsv);

        // 5. RBAC 403 when user lacks expenses.view / payments.view
        $restrictedMate = $this->createTeammate($tenantA, 'NoFinPerms');
        $workspacePerm = Permission::where('name', 'workspace.view')->where('guard_name', 'api')->first();
        if ($workspacePerm) {
            DB::table('model_has_permissions')->updateOrInsert([
                'permission_id' => $workspacePerm->id,
                'model_type' => AccountUser::class,
                'model_id' => $restrictedMate['accountUser']->id,
            ], []);
        }

        $this->actAsUser($restrictedMate['user']);
        $this->get('/api/expenses/export')->assertStatus(403);
        $this->get('/api/payments/workspace/export')->assertStatus(403);
        $this->get('/api/payments/movements/export')->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // F-QW-8: CashDrawerController & InvoiceController return HTTP 501
    // -------------------------------------------------------------------------

    public function test_fqw8_cash_drawer_and_invoice_controllers_return_501(): void
    {
        $req = Request::create('/api/stub', 'GET');

        foreach ([new CashDrawerController(), new InvoiceController()] as $controller) {
            $this->assertSame(501, $controller->index($req)->getStatusCode());
            $this->assertSame(501, $controller->create($req)->getStatusCode());
            $this->assertSame(501, $controller->store($req)->getStatusCode());
            $this->assertSame(501, $controller->show(1)->getStatusCode());
            $this->assertSame(501, $controller->edit($req, 1)->getStatusCode());
            $this->assertSame(501, $controller->update($req, 1)->getStatusCode());
            $this->assertSame(501, $controller->destroy(1)->getStatusCode());
        }
    }
}

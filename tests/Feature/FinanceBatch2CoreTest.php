<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountCompensation;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\Carrier;
use App\Models\City;
use App\Models\ComparisonOperator;
use App\Models\Compensation;
use App\Models\CompensationType;
use App\Models\Compensationable;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseType;
use App\Models\Order;
use App\Models\OrderPva;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Paymentable;
use App\Models\Pickup;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\ShipmentType;
use App\Models\Source;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccessPermissionService;
use App\Services\PaymentLedgerService;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

class FinanceBatch2CoreTest extends TestCase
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
            'firstname' => 'Fin2',
            'lastname' => $label,
            'name' => 'Fin2 ' . $label,
            'email' => "fcw-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);

        $account = Account::create([
            'code' => 'FCW-' . substr(uniqid(), -6),
            'title' => 'FCW Account ' . $suffix,
            'name' => 'FCW Account ' . $suffix,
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

        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'WH-' . substr(uniqid(), -6),
            'title' => 'WH ' . $suffix,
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
        $city = City::create(['title' => 'City-' . $suffix]);

        return [
            'account' => $account,
            'user' => $user,
            'accountUser' => $accountUser,
            'brand' => $brand,
            'source' => $source,
            'brandSourceId' => (int) $brandSource->id,
            'warehouseId' => $warehouseId,
            'carrier' => $carrier,
            'supplier' => $supplier,
            'city' => $city,
            'cityId' => (int) $city->id,
            'paymentTypeId' => $paymentTypeId,
            'paymentMethodId' => $paymentMethodId,
        ];
    }

    private function createTeammate(array $tenant, string $label = 'Agent', array $overrides = []): array
    {
        $suffix = $label . '-' . uniqid();
        $user = User::create([
            'firstname' => 'Agent',
            'lastname' => $label,
            'name' => 'Agent ' . $label,
            'email' => "agent-{$suffix}@example.test",
            'password' => bcrypt('password'),
        ]);
        $accountUser = AccountUser::create(array_merge([
            'account_id' => $tenant['account']->id,
            'user_id' => $user->id,
            'statut' => 1,
        ], $overrides));

        return ['user' => $user, 'accountUser' => $accountUser];
    }

    private function actAsUser(User $user): void
    {
        AccountContext::flush();
        app(AccessPermissionService::class)->forgetRequestCache();
        Passport::actingAs($user, [], 'api');
        $this->actingAs($user, 'api');
    }

    private function createProductAndPva(
        array $tenant,
        array $productOverrides = [],
        array $pvaOverrides = [],
        ?string $sizeLabel = null
    ): array {
        $suffix = substr(uniqid(), -6);
        $productId = (int) DB::table('products')->insertGetId(array_merge([
            'code' => 'PRD-' . $suffix,
            'reference' => 'SKU-' . $suffix,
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

        if ($sizeLabel !== null) {
            $typeAttrId = DB::table('type_attributes')
                ->whereRaw("LOWER(TRIM(title)) IN ('size', 'sizes', 'taille', 'tailles')")
                ->value('id');
            if (!$typeAttrId) {
                $typeAttrId = (int) DB::table('type_attributes')->insertGetId([
                    'title' => 'Sizes',
                    'description' => 'Size attribute',
                    'statut' => 1,
                    'account_user_id' => $tenant['accountUser']->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $attrId = (int) DB::table('attributes')->insertGetId([
                'title' => $sizeLabel,
                'code' => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $sizeLabel) ?: 'SZ'),
                'types_attribute_id' => $typeAttrId,
                'account_user_id' => $tenant['accountUser']->id,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $parentVaId = (int) DB::table('variation_attributes')->insertGetId([
                'code' => 'VA-P-' . $suffix,
                'account_id' => $tenant['account']->id,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('variation_attributes')->insert([
                'code' => 'VA-C-' . $suffix,
                'account_id' => $tenant['account']->id,
                'variation_attribute_id' => $parentVaId,
                'attribute_id' => $attrId,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $vaId = $parentVaId;
        } else {
            $vaId = (int) DB::table('variation_attributes')->insertGetId([
                'code' => 'VA-' . $suffix,
                'account_id' => $tenant['account']->id,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $pvaId = (int) DB::table('product_variation_attribute')->insertGetId(array_merge([
            'account_id' => $tenant['account']->id,
            'code' => 'PVA-' . $suffix,
            'product_id' => $productId,
            'variation_attribute_id' => $vaId,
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

    private function ensureShipmentType(int $id = 1): int
    {
        $existing = ShipmentType::where('id', $id)->value('id');
        if ($existing) {
            return (int) $existing;
        }
        return (int) DB::table('shipment_types')->insertGetId([
            'code' => $id === 2 ? 'RET' : 'DEL',
            'title' => $id === 2 ? 'Return' : 'Delivery',
            'is_carrier' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function recordOrderEvent(int $orderId, int $statusId, int $accountUserId, string $casablancaDateTime, ?int $commentId = null, ?string $title = null): int
    {
        $dbTime = Carbon::parse($casablancaDateTime, 'Africa/Casablanca')
            ->setTimezone(config('app.timezone'))
            ->toDateTimeString();

        return (int) DB::table('order_comment')->insertGetId([
            'order_id' => $orderId,
            'order_status_id' => $statusId,
            'account_user_id' => $accountUserId,
            'comment_id' => $commentId,
            'title' => $title,
            'created_at' => $dbTime,
            'updated_at' => $dbTime,
        ]);
    }

    // =========================================================================
    // F-CW-1: Live COD Analytics (7 endpoints + CSV export + isolation + math)
    // =========================================================================

    public function test_fcw1_analytics_endpoints_isolation_no_join_multiplication_proration_and_csv_export(): void
    {
        $tenantA = $this->createTenant('AnA');
        $tenantB = $this->createTenant('AnB');

        $custA = $this->createCustomer($tenantA);
        $custB = $this->createCustomer($tenantB);

        // Tenant A products:
        // P1 uses pva.wac_cost = 40 (overriding product.cost_price = 99) -> verifies InventoryCostService::unitCostSql()
        $prodA1 = $this->createProductAndPva(
            $tenantA,
            ['title' => 'Jacket Alpha', 'reference' => 'SKU-A1', 'cost_price' => 99],
            ['wac_cost' => 40],
            'XL-A'
        );
        // P2 uses product.cost_price = 25 (wac_cost = null)
        $prodA2 = $this->createProductAndPva(
            $tenantA,
            ['title' => 'Shirt Beta', 'reference' => 'SKU-A2', 'cost_price' => 25],
            ['wac_cost' => null],
            'M-A'
        );

        // Foreign Tenant B product (must NEVER leak into Tenant A analytics)
        $prodB = $this->createProductAndPva(
            $tenantB,
            ['title' => 'Foreign Secret Product', 'reference' => 'SKU-B99', 'cost_price' => 10],
            ['wac_cost' => 10],
            'FOREIGN-SZ'
        );

        $inRangeTime = Carbon::parse('2031-06-15 14:00:00', 'Africa/Casablanca')->setTimezone(config('app.timezone'));

        // Order A1 (DELIVERED): 2 active lines + 1 cancelled line (order_status_id = 2)
        // Line 1 (P1): 2 * 150 = 300 gross, COGS = 2 * 40 = 80 (75% revenue share)
        // Line 2 (P2): 1 * 100 = 100 gross, COGS = 1 * 25 = 25 (25% revenue share)
        // Line 3 (CANCELLED, status=2): 5 * 500 = 2500 -> MUST be excluded!
        // Order-level: discount = 40, real_carrier_price = 20, booked commission = 12
        // Expected Order A1:
        //   delivered_revenue = 400, delivered_discount = 40 => total_sales = 360
        //   delivered_cogs = 105, carrier_fees = 20 (plus returned order fee below), booked_commissions = 12
        $orderA1 = $this->createOrder($tenantA, $custA, [
            'order_status_id' => OrderStatus::DELIVERED,
            'discount' => 40,
            'carrier_price' => 35,
            'real_carrier_price' => 20,
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);
        DB::table('order_pva')->insert([
            [
                'order_id' => $orderA1->id,
                'product_variation_attribute_id' => $prodA1['pva_id'],
                'account_user_id' => $tenantA['accountUser']->id,
                'price' => 150,
                'quantity' => 2,
                'order_status_id' => OrderStatus::DELIVERED,
                'created_at' => $inRangeTime,
                'updated_at' => $inRangeTime,
            ],
            [
                'order_id' => $orderA1->id,
                'product_variation_attribute_id' => $prodA2['pva_id'],
                'account_user_id' => $tenantA['accountUser']->id,
                'price' => 100,
                'quantity' => 1,
                'order_status_id' => OrderStatus::DELIVERED,
                'created_at' => $inRangeTime,
                'updated_at' => $inRangeTime,
            ],
            [
                // Cancelled line must be excluded everywhere
                'order_id' => $orderA1->id,
                'product_variation_attribute_id' => $prodA1['pva_id'],
                'account_user_id' => $tenantA['accountUser']->id,
                'price' => 500,
                'quantity' => 5,
                'order_status_id' => 2,
                'created_at' => $inRangeTime,
                'updated_at' => $inRangeTime,
            ],
        ]);

        // Booked commission of 12 DH on Order A1 (active root payment) + 99 DH on a CANCELLED payment (must be ignored)
        $activePay = Payment::create([
            'code' => 'PAY-AN-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $tenantA['accountUser']->id,
            'date_debut' => '2031-06-01',
            'date_end' => '2031-06-30',
            'statut' => PaymentLedgerService::STATUS_APPROVED,
        ]);
        Paymentable::create([
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_id' => $activePay->id,
            'paymentable_type' => Order::class,
            'paymentable_id' => $orderA1->id,
            'line_type' => 'commission',
            'amount' => 12,
            'commission' => 12,
            'statut' => 1,
        ]);
        $cancelledPay = Payment::create([
            'code' => 'PAY-CANC-' . uniqid(),
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $tenantA['accountUser']->id,
            'date_debut' => '2031-06-01',
            'date_end' => '2031-06-30',
            'statut' => PaymentLedgerService::STATUS_CANCELLED,
        ]);
        Paymentable::create([
            'account_user_id' => $tenantA['accountUser']->id,
            'payment_id' => $cancelledPay->id,
            'paymentable_type' => Order::class,
            'paymentable_id' => $orderA1->id,
            'line_type' => 'commission',
            'amount' => 99,
            'commission' => 99,
            'statut' => 1,
        ]);

        // Order A2 (RETURNED): 1 active line (P2: 1 * 100), discount = 10, real_carrier_price = 15
        // Refusal reason via comments.title = "Client absent"
        $orderA2 = $this->createOrder($tenantA, $custA, [
            'order_status_id' => OrderStatus::RETURNED,
            'discount' => 10,
            'carrier_price' => 15,
            'real_carrier_price' => 15,
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);
        DB::table('order_pva')->insert([
            'order_id' => $orderA2->id,
            'product_variation_attribute_id' => $prodA2['pva_id'],
            'account_user_id' => $tenantA['accountUser']->id,
            'price' => 100,
            'quantity' => 1,
            'order_status_id' => OrderStatus::RETURNED,
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);
        $commentId = (int) DB::table('comments')->insertGetId([
            'title' => 'Client absent',
            'account_id' => $tenantA['account']->id,
            'statut' => 1,
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);
        $this->recordOrderEvent($orderA2->id, OrderStatus::RETURNED, $tenantA['accountUser']->id, '2031-06-15 15:00:00', $commentId, 'Ignored fallback');

        // Order A3 (RETURNED): fallback order_comment.title = "Adresse introuvable" (no comment_id)
        $orderA3 = $this->createOrder($tenantA, $custA, [
            'order_status_id' => OrderStatus::RETURNED,
            'discount' => 0,
            'carrier_price' => 10,
            'real_carrier_price' => 0, // fallback to carrier_price = 10
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);
        DB::table('order_pva')->insert([
            'order_id' => $orderA3->id,
            'product_variation_attribute_id' => $prodA1['pva_id'],
            'account_user_id' => $tenantA['accountUser']->id,
            'price' => 150,
            'quantity' => 1,
            'order_status_id' => OrderStatus::RETURNED,
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);
        $this->recordOrderEvent($orderA3->id, OrderStatus::RETURNED, $tenantA['accountUser']->id, '2031-06-15 16:00:00', null, 'Adresse introuvable');

        // Foreign Tenant B order (huge value, must NEVER appear in Tenant A results)
        $orderB = $this->createOrder($tenantB, $custB, [
            'order_status_id' => OrderStatus::DELIVERED,
            'discount' => 0,
            'real_carrier_price' => 50,
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);
        DB::table('order_pva')->insert([
            'order_id' => $orderB->id,
            'product_variation_attribute_id' => $prodB['pva_id'],
            'account_user_id' => $tenantB['accountUser']->id,
            'price' => 9999,
            'quantity' => 10,
            'order_status_id' => OrderStatus::DELIVERED,
            'created_at' => $inRangeTime,
            'updated_at' => $inRangeTime,
        ]);

        $this->actAsUser($tenantA['user']);
        $qs = '?start_date=2031-06-10&end_date=2031-06-20';

        // 1. KPI
        // Total Sales = 400 - 40 = 360.00 (no join multiplication of discount!)
        // COGS = 2*40 + 1*25 = 105.00
        // Carrier fees (delivered + returned) = 20 + 15 + 10 = 45.00 (no join multiplication!)
        // Booked commissions = 12.00 (cancelled payment ignored, no join multiplication!)
        // Net profit = 360 - 105 - 45 - 12 = 198.00
        // Delivery success rate = 1 / (1 + 2) * 100 = 33.3%
        // Refused value = (100 - 10) + (150 - 0) = 240.00
        $kpi = $this->getJson('/api/analytics/kpi' . $qs)->assertOk()->assertJsonPath('statut', 1)->json('data');
        $this->assertEquals(360.0, $kpi['total_sales']['value']);
        $this->assertEquals(198.0, $kpi['net_profit']['value']);
        $this->assertEquals(33.3, $kpi['delivery_success_rate']['value']);
        $this->assertEquals(240.0, $kpi['total_refused_value']['value']);

        // 2. Sales vs Refusals
        $svr = $this->getJson('/api/analytics/sales-vs-refusals' . $qs)->assertOk()->assertJsonPath('statut', 1)->json('data');
        $this->assertCount(1, $svr);
        $this->assertSame('2031-06-15', $svr[0]['date']);
        $this->assertSame(1, $svr[0]['successful']);
        $this->assertSame(2, $svr[0]['refused']);

        // 3. Size Matrix (excludes cancelled line of 5 units and foreign tenant)
        $sizes = collect($this->getJson('/api/analytics/size-matrix' . $qs)->assertOk()->json('data'))->keyBy('size');
        $this->assertFalse($sizes->has('FOREIGN-SZ'));
        $this->assertSame(2, $sizes['XL-A']['sales']);
        $this->assertSame(1, $sizes['XL-A']['refusals']);
        $this->assertSame(1, $sizes['M-A']['sales']);
        $this->assertSame(1, $sizes['M-A']['refusals']);

        // 4. Geographic (tenant isolated + DeliveryMetrics success rate)
        $geo = $this->getJson('/api/analytics/geographic' . $qs)->assertOk()->json('data');
        $this->assertCount(1, $geo);
        $this->assertSame($tenantA['city']->title, $geo[0]['city']);
        $this->assertSame(3, $geo[0]['total_orders']);
        $this->assertEquals(33.3, $geo[0]['success_rate']);

        // 5. Refusal Reasons (uses comments.title and order_comment.title fallback)
        $reasons = collect($this->getJson('/api/analytics/refusal-reasons' . $qs)->assertOk()->json('data'))->keyBy('reason');
        $this->assertSame(1, $reasons['Client absent']['count']);
        $this->assertEquals(50.0, $reasons['Client absent']['percentage']);
        $this->assertSame(1, $reasons['Adresse introuvable']['count']);
        $this->assertEquals(50.0, $reasons['Adresse introuvable']['percentage']);

        // 6. Acquisition Sources (no join multiplication + DeliveryMetrics returnRate)
        $sources = $this->getJson('/api/analytics/acquisition-sources' . $qs)->assertOk()->json('data');
        $this->assertCount(1, $sources);
        $this->assertSame($tenantA['source']->title, $sources[0]['source']);
        $this->assertSame(3, $sources[0]['orders']);
        $this->assertEquals(66.7, $sources[0]['refusal_rate']);
        // ROI = (delivered_rev 360 - (cogs 105 + fees 45)) / (105 + 45) = 210 / 150 = 1.4
        $this->assertEquals(1.4, $sources[0]['roi']);

        // 7. Product Performance (revenue-share proration: P1 75%, P2 25% on Order A1)
        // P1 net profit total:
        //   Order A1 (75% share): 300 - 80 (COGS) - 30 (0.75*40 disc) - 15 (0.75*20 fee) - 9 (0.75*12 comm) = 166
        //   Order A3 (returned, 100% share): -10 (fee)
        //   Total P1 = 156 => per sold item (2 sold) = 78.00
        // P2 net profit total:
        //   Order A1 (25% share): 100 - 25 (COGS) - 10 (0.25*40 disc) - 5 (0.25*20 fee) - 3 (0.25*12 comm) = 57
        //   Order A2 (returned, 100% share): -15 (fee)
        //   Total P2 = 42 => per sold item (1 sold) = 42.00
        // Notice 156 + 42 = 198.00 == KPI net_profit! Zero drift!
        $perfRes = $this->getJson('/api/analytics/product-performance' . $qs . '&limit=10&page=1')->assertOk()->json('data');
        $this->assertSame(2, $perfRes['meta']['total']);
        $perf = collect($perfRes['data'])->keyBy('sku');
        $this->assertFalse($perf->has('SKU-B99'));
        $this->assertSame(2, $perf['SKU-A1']['total_sold']);
        $this->assertSame(1, $perf['SKU-A1']['total_refused']);
        $this->assertEquals(78.0, $perf['SKU-A1']['net_profit_per_item']);
        $this->assertSame('Slow', $perf['SKU-A1']['stock_velocity']);
        $this->assertSame(1, $perf['SKU-A2']['total_sold']);
        $this->assertSame(1, $perf['SKU-A2']['total_refused']);
        $this->assertEquals(42.0, $perf['SKU-A2']['net_profit_per_item']);

        // 8. CSV Export (UTF-8 BOM, headers, tenant A data, zero Tenant B leakage)
        $csvRes = $this->get('/api/analytics/export' . $qs);
        $csvRes->assertOk();
        $csv = $csvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('KPI Summary', $csv);
        $this->assertStringContainsString('360.00', $csv);
        $this->assertStringContainsString('198.00', $csv);
        $this->assertStringContainsString('Jacket Alpha', $csv);
        $this->assertStringNotContainsString('Foreign Secret Product', $csv);
        $this->assertStringNotContainsString($tenantB['city']->title, $csv);
    }

    // =========================================================================
    // F-CW-4: Payroll Engine — Tiered Commissions, Salary Proration & Bounds,
    //         TZ Normalization, and Return Clawbacks
    // =========================================================================

    public function test_fcw4_period_wide_tiered_commission_descending_order_and_split_docs(): void
    {
        $tenant = $this->createTenant('Tier');
        $agent = $this->createTeammate($tenant, 'TierAgent');
        $this->actAsUser($tenant['user']);

        $compType = CompensationType::firstOrCreate(['code' => 'COM'], ['title' => 'Commission', 'statut' => 1]);
        $compensation = Compensation::firstOrCreate(
            ['code' => 'COM-TIER-' . uniqid()],
            ['title' => 'Tiered Commission', 'description' => 'Tiered Commission', 'compensation_type_id' => $compType->id, 'statut' => 1]
        );

        $gteOp = ComparisonOperator::firstOrCreate(['symbol' => '>='], ['title' => 'Greater or equal', 'statut' => 1]);

        $rule = AccountCompensation::create([
            'code' => 'TRULE-' . uniqid(),
            'title' => 'Tiered Orders',
            'compensation_id' => $compensation->id,
            'account_user_id' => $tenant['accountUser']->id,
            'statut' => 1,
        ]);

        // Deliberately insert LOWER threshold (>= 2 -> 5 DH) BEFORE HIGHER threshold (>= 5 -> 12 DH)
        // so naive ascending evaluation would wrongly match >= 2!
        Compensationable::create([
            'account_compensation_id' => $rule->id,
            'account_user_id' => $tenant['accountUser']->id,
            'compensationable_type' => null,
            'compensationable_id' => null,
            'comparison_operator_id' => $gteOp->id,
            'amount' => 2,
            'commission' => 5,
            'effective_date' => '2031-01-01',
            'statut' => 1,
        ]);
        Compensationable::create([
            'account_compensation_id' => $rule->id,
            'account_user_id' => $tenant['accountUser']->id,
            'compensationable_type' => null,
            'compensationable_id' => null,
            'comparison_operator_id' => $gteOp->id,
            'amount' => 5,
            'commission' => 12,
            'effective_date' => '2031-01-01',
            'statut' => 1,
        ]);

        $agentComp = Compensationable::create([
            'account_compensation_id' => $rule->id,
            'account_user_id' => $tenant['accountUser']->id,
            'compensationable_type' => AccountUser::class,
            'compensationable_id' => $agent['accountUser']->id,
            'amount' => 0,
            'commission' => 3,
            'effective_date' => '2031-01-01',
            'statut' => 1,
        ]);

        $ledger = app(PaymentLedgerService::class);
        $customer = $this->createCustomer($tenant);

        // Split across TWO overlapping payroll documents in March 2031:
        // Doc 1 has 2 orders (alone would be >= 2 -> 5 DH), Doc 2 has 3 orders -> combined = 5 (>= 5 -> 12 DH!)
        $doc1 = $ledger->createDocument([
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $agent['accountUser']->id,
            'date_debut' => '2031-03-01',
            'date_end' => '2031-03-15',
        ]);
        $doc2 = $ledger->createDocument([
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $agent['accountUser']->id,
            'date_debut' => '2031-03-10',
            'date_end' => '2031-03-31',
        ]);

        for ($i = 0; $i < 2; $i++) {
            $order = $this->createOrder($tenant, $customer);
            $ledger->addLine($doc1, [
                'line_type' => 'commission',
                'paymentable_type' => Order::class,
                'paymentable_id' => $order->id,
                'account_user_id' => $agent['accountUser']->id,
                'compensationable_id' => $agentComp->id,
                'amount' => 3,
                'line_amount' => 3,
            ]);
        }
        for ($i = 0; $i < 3; $i++) {
            $order = $this->createOrder($tenant, $customer);
            $ledger->addLine($doc2, [
                'line_type' => 'commission',
                'paymentable_type' => Order::class,
                'paymentable_id' => $order->id,
                'account_user_id' => $agent['accountUser']->id,
                'compensationable_id' => $agentComp->id,
                'amount' => 3,
                'line_amount' => 3,
            ]);
        }

        // Calculate Doc 1: period-wide count across Doc 1 + Doc 2 = 5 => matches >= 5 tier (12 DH per line = 24 DH total)
        $calculatedDoc1 = $ledger->calculate($doc1->fresh());
        $this->assertEquals(24.0, $ledger->totalAmount($calculatedDoc1));

        // Calculate Doc 2: 3 lines * 12 DH = 36 DH
        $calculatedDoc2 = $ledger->calculate($doc2->fresh());
        $this->assertEquals(36.0, $ledger->totalAmount($calculatedDoc2));
    }

    public function test_fcw4_salary_reproration_hired_terminated_bounds_manual_override_and_legacy_null_base(): void
    {
        $tenant = $this->createTenant('Sal');
        $this->actAsUser($tenant['user']);
        $ledger = app(PaymentLedgerService::class);

        $salType = CompensationType::firstOrCreate(['code' => 'SAL'], ['title' => 'Salary', 'statut' => 1]);
        $salComp = Compensation::firstOrCreate(
            ['code' => 'SAL-BASE-' . uniqid()],
            ['title' => 'Monthly Salary', 'description' => 'Monthly Salary', 'compensation_type_id' => $salType->id, 'statut' => 1]
        );
        $salRule = AccountCompensation::create([
            'code' => 'SRULE-' . uniqid(),
            'title' => 'Base 3000',
            'compensation_id' => $salComp->id,
            'account_user_id' => $tenant['accountUser']->id,
            'statut' => 1,
        ]);

        // 1. Employee hired on 2031-04-16 and terminated on 2031-04-25 (April has 30 days)
        // Active days in April = 16..25 inclusive = 10 days => 3000 * (10 / 30) = 1000.00
        $emp = $this->createTeammate($tenant, 'Bounded', [
            'hired_at' => '2031-04-16',
            'terminated_at' => '2031-04-25',
        ]);
        Compensationable::create([
            'account_compensation_id' => $salRule->id,
            'account_user_id' => $tenant['accountUser']->id,
            'compensationable_type' => AccountUser::class,
            'compensationable_id' => $emp['accountUser']->id,
            'amount' => 3000,
            'commission' => 0,
            'effective_date' => '2031-01-01',
            'statut' => 1,
        ]);

        $doc = $ledger->createDocument([
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $emp['accountUser']->id,
            'date_debut' => '2031-04-01',
            'date_end' => '2031-04-30',
        ]);
        $salaryLine = $ledger->ensureSalaryLine($doc, $emp['accountUser']->id, null);
        $this->assertEquals(3000.0, (float) $salaryLine->base_amount);
        $this->assertFalse((bool) $salaryLine->is_manual_override);

        $doc = $ledger->calculate($doc->fresh());
        $this->assertEquals(1000.0, $ledger->totalAmount($doc));

        // 2. Date change re-proration: shrink period to 2031-04-16..2031-04-20 (5 days -> 500.00), NOT compounded on 1000!
        $doc = $ledger->updateDocument($doc, ['date_debut' => '2031-04-16', 'date_end' => '2031-04-20']);
        $doc = $ledger->calculate($doc->fresh());
        $this->assertEquals(500.0, $ledger->totalAmount($doc));

        // 3. Completely outside hired_at..terminated_at (2031-04-01..2031-04-10) -> clamped to 0.00 (>= 0)
        $doc = $ledger->updateDocument($doc, ['date_debut' => '2031-04-01', 'date_end' => '2031-04-10']);
        $doc = $ledger->calculate($doc->fresh());
        $this->assertEquals(0.0, $ledger->totalAmount($doc));

        // 4. Manual salary override is preserved across date changes and calculate()
        $manualEmp = $this->createTeammate($tenant, 'Manual');
        $manualDoc = $ledger->createDocument([
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $manualEmp['accountUser']->id,
            'date_debut' => '2031-04-01',
            'date_end' => '2031-04-15',
        ]);
        $manualLine = $ledger->ensureSalaryLine($manualDoc, $manualEmp['accountUser']->id, 1750.0);
        $this->assertTrue((bool) $manualLine->is_manual_override);
        $manualDoc = $ledger->calculate($manualDoc->fresh());
        $this->assertEquals(1750.0, $ledger->totalAmount($manualDoc));

        // 5. Legacy row with base_amount = null safely resolves base from compensationable and backfills base_amount
        $legacyEmp = $this->createTeammate($tenant, 'Legacy');
        $legacyComp = Compensationable::create([
            'account_compensation_id' => $salRule->id,
            'account_user_id' => $tenant['accountUser']->id,
            'compensationable_type' => AccountUser::class,
            'compensationable_id' => $legacyEmp['accountUser']->id,
            'amount' => 3000,
            'commission' => 0,
            'effective_date' => '2031-01-01',
            'statut' => 1,
        ]);
        $legacyDoc = $ledger->createDocument([
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $legacyEmp['accountUser']->id,
            'date_debut' => '2031-04-01',
            'date_end' => '2031-04-15', // 15/30 days = 1500
        ]);
        $legacyLine = Paymentable::create([
            'account_user_id' => $legacyEmp['accountUser']->id,
            'payment_id' => $legacyDoc->id,
            'paymentable_type' => AccountUser::class,
            'paymentable_id' => $legacyEmp['accountUser']->id,
            'compensationable_id' => $legacyComp->id,
            'line_type' => 'salary',
            'amount' => 3000,
            'base_amount' => null,
            'is_manual_override' => false,
            'commission' => 1234, // stale value
            'statut' => 1,
        ]);
        $legacyDoc = $ledger->calculate($legacyDoc->fresh());
        $this->assertEquals(1500.0, $ledger->totalAmount($legacyDoc));
        $this->assertEquals(3000.0, (float) $legacyLine->fresh()->base_amount);
    }

    public function test_fcw4_prepare_normalizes_casablanca_timezone_boundaries(): void
    {
        $tenant = $this->createTenant('Tz');
        $agent = $this->createTeammate($tenant, 'TzAgent');
        $this->actAsUser($tenant['user']);

        // Unallocated commission at 2031-05-10 23:30 Africa/Casablanca (inside 2031-05-10)
        $insideUtc = Carbon::parse('2031-05-10 23:30:00', 'Africa/Casablanca')->setTimezone(config('app.timezone'));
        // Unallocated commission at 2031-05-11 00:30 Africa/Casablanca (outside 2031-05-10)
        $outsideUtc = Carbon::parse('2031-05-11 00:30:00', 'Africa/Casablanca')->setTimezone(config('app.timezone'));

        $lineIn = Paymentable::create([
            'account_user_id' => $agent['accountUser']->id,
            'payment_id' => null,
            'paymentable_type' => AccountUser::class,
            'paymentable_id' => $agent['accountUser']->id,
            'line_type' => 'commission',
            'amount' => 45,
            'commission' => 45,
            'statut' => 1,
        ]);
        DB::table('paymentables')->where('id', $lineIn->id)->update(['created_at' => $insideUtc->toDateTimeString()]);

        $lineOut = Paymentable::create([
            'account_user_id' => $agent['accountUser']->id,
            'payment_id' => null,
            'paymentable_type' => AccountUser::class,
            'paymentable_id' => $agent['accountUser']->id,
            'line_type' => 'commission',
            'amount' => 99,
            'commission' => 99,
            'statut' => 1,
        ]);
        DB::table('paymentables')->where('id', $lineOut->id)->update(['created_at' => $outsideUtc->toDateTimeString()]);

        $res = $this->postJson('/api/payments/workspace/prepare', [
            'user_ids' => [$agent['accountUser']->id],
            'date_debut' => '2031-05-10',
            'date_end' => '2031-05-10',
            'batch_code' => 'TZ-BATCH-' . uniqid(),
            'include_salary' => false,
            'include_commissions' => true,
        ])->assertOk()->json('data.0');

        $this->assertEquals(45.0, (float) $res['total_amount']);
        $this->assertNotNull($lineIn->fresh()->payment_id);
        $this->assertNull($lineOut->fresh()->payment_id);
    }

    public function test_fcw4_order_commission_clawbacks_preview_create_idempotency_and_guards(): void
    {
        $tenant = $this->createTenant('Cb');
        $agent = $this->createTeammate($tenant, 'CbAgent');
        $this->actAsUser($tenant['user']);
        $customer = $this->createCustomer($tenant);

        // 1. Create 2 orders delivered in Jan 2033 and remunerate them at 10 DH each
        $o1 = $this->createOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED]);
        $o2 = $this->createOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED]);
        foreach ([$o1, $o2] as $ord) {
            $this->recordOrderEvent($ord->id, OrderStatus::CONFIRMED, $agent['accountUser']->id, '2033-01-05 10:00:00');
            $this->recordOrderEvent($ord->id, OrderStatus::DELIVERED, $tenant['accountUser']->id, '2033-01-10 12:00:00');
        }

        $janCriteria = [
            'agent_id' => $agent['accountUser']->id,
            'basis' => 'delivered',
            'rate' => 10,
            'date_debut' => '2033-01-01',
            'date_end' => '2033-01-31',
        ];
        $janPreview = $this->postJson('/api/payments/workspace/order-commissions/preview', $janCriteria)
            ->assertOk()->json('data');
        $this->assertSame(2, $janPreview['count']);
        $this->assertSame(0, $janPreview['clawback_count']);
        $this->postJson('/api/payments/workspace/order-commissions', $janCriteria + [
            'preview_hash' => $janPreview['preview_hash'],
            'reference' => 'CB-JAN-' . uniqid(),
        ])->assertOk()->assertJsonPath('data.total_amount', 20);

        // 2. Now o1 becomes RETURNED and o2 becomes CANCELLED -> both become eligible clawbacks (10 DH each)
        DB::table('orders')->where('id', $o1->id)->update(['order_status_id' => OrderStatus::RETURNED]);
        DB::table('orders')->where('id', $o2->id)->update(['order_status_id' => OrderStatus::CANCELLED]);

        // 3. New order o3 delivered in Feb 2033 at rate 15 DH (gross 15 DH)
        $o3 = $this->createOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED]);
        $this->recordOrderEvent($o3->id, OrderStatus::CONFIRMED, $agent['accountUser']->id, '2033-02-05 10:00:00');
        $this->recordOrderEvent($o3->id, OrderStatus::DELIVERED, $tenant['accountUser']->id, '2033-02-10 12:00:00');

        $febCriteria = [
            'agent_id' => $agent['accountUser']->id,
            'basis' => 'delivered',
            'rate' => 15,
            'date_debut' => '2033-02-01',
            'date_end' => '2033-02-28',
        ];
        $febPreview = $this->postJson('/api/payments/workspace/order-commissions/preview', $febCriteria)
            ->assertOk()->json('data');
        $this->assertSame(1, $febPreview['count']);
        $this->assertEquals(15.0, (float) $febPreview['total']);
        $this->assertSame(2, $febPreview['clawback_count']);
        $this->assertEquals(20.0, (float) $febPreview['clawback_total']);
        $clawbackIds = collect($febPreview['clawbacks'])->pluck('order_id')->sort()->values()->all();
        $this->assertSame([$o1->id, $o2->id], $clawbackIds);

        // Reject duplicate clawback_order_ids (422)
        $this->postJson('/api/payments/workspace/order-commissions', $febCriteria + [
            'preview_hash' => $febPreview['preview_hash'],
            'reference' => 'CB-DUP-' . uniqid(),
            'clawback_order_ids' => [$o1->id, $o1->id],
        ])->assertStatus(422);

        // Reject net <= 0 (gross 15 - clawbacks 20 = -5 <= 0 -> 422)
        $this->postJson('/api/payments/workspace/order-commissions', $febCriteria + [
            'preview_hash' => $febPreview['preview_hash'],
            'reference' => 'CB-NEG-' . uniqid(),
            'clawback_order_ids' => [$o1->id, $o2->id],
        ])->assertStatus(422)->assertJsonValidationErrors('clawback_order_ids');

        // Accept valid clawback keeping net > 0 (gross 15 - 10 = 5)
        $febPayment = $this->postJson('/api/payments/workspace/order-commissions', $febCriteria + [
            'preview_hash' => $febPreview['preview_hash'],
            'reference' => 'CB-FEB-' . uniqid(),
            'clawback_order_ids' => [$o1->id],
        ])->assertOk()->assertJsonPath('data.total_amount', 5)->json('data');

        $deductionLines = collect($febPayment['paymentables'])->where('line_type', 'deduction')->values();
        $this->assertCount(1, $deductionLines);
        $this->assertSame($o1->id, $deductionLines[0]['paymentable_id']);
        $this->assertEquals(-10.0, (float) $deductionLines[0]['line_amount']);

        // Subsequent preview must NOT list o1 as clawback anymore (only o2 remains)
        $o4 = $this->createOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED]);
        $this->recordOrderEvent($o4->id, OrderStatus::CONFIRMED, $agent['accountUser']->id, '2033-03-01 10:00:00');
        $this->recordOrderEvent($o4->id, OrderStatus::DELIVERED, $tenant['accountUser']->id, '2033-03-05 12:00:00');
        $marCriteria = [
            'agent_id' => $agent['accountUser']->id,
            'basis' => 'delivered',
            'rate' => 15,
            'date_debut' => '2033-03-01',
            'date_end' => '2033-03-31',
        ];
        $marPreview = $this->postJson('/api/payments/workspace/order-commissions/preview', $marCriteria)
            ->assertOk()->json('data');
        $this->assertSame(1, $marPreview['clawback_count']);
        $this->assertSame($o2->id, $marPreview['clawbacks'][0]['order_id']);

        // Re-submitting already clawed-back o1 must be rejected with 422
        $this->postJson('/api/payments/workspace/order-commissions', $marCriteria + [
            'preview_hash' => $marPreview['preview_hash'],
            'reference' => 'CB-REUSE-' . uniqid(),
            'clawback_order_ids' => [$o1->id],
        ])->assertStatus(422)->assertJsonValidationErrors('clawback_order_ids');
    }

    // =========================================================================
    // F-CW-5: Carrier Tariff Variance & Credit Adjustments
    // =========================================================================

    public function test_fcw5_carrier_tariff_variance_precedence_status_aware_and_adjustment_consistency(): void
    {
        $tenant = $this->createTenant('ShipTar');
        $this->actAsUser($tenant['user']);
        $shipmentTypeId = $this->ensureShipmentType(1);
        $product = $this->createProductAndPva($tenant);
        $customer = $this->createCustomer($tenant);

        $cityAccount = $tenant['city'];
        $cityDefault = City::create(['title' => 'City-Default-' . uniqid()]);
        $cityNoTariff = City::create(['title' => 'City-NoTariff-' . uniqid()]);

        $accountCarrierId = (int) DB::table('account_carrier')->insertGetId([
            'carrier_id' => $tenant['carrier']->id,
            'account_id' => $tenant['account']->id,
            'autocode' => 0,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // City A: BOTH account_carrier_city (price=25, return=12) AND default_carriers (price=40, return=20)
        // Account override MUST win!
        DB::table('account_carrier_city')->insert([
            'account_carrier_id' => $accountCarrierId,
            'city_id' => $cityAccount->id,
            'price' => 25,
            'return' => 12,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('default_carriers')->insert([
            'carrier_id' => $tenant['carrier']->id,
            'city_id' => $cityAccount->id,
            'name' => $cityAccount->title,
            'price' => 40,
            'return' => 20,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // City B: ONLY default_carriers (price=30, return=15)
        DB::table('default_carriers')->insert([
            'carrier_id' => $tenant['carrier']->id,
            'city_id' => $cityDefault->id,
            'name' => $cityDefault->title,
            'price' => 30,
            'return' => 15,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pickup = Pickup::create([
            'code' => 'PKP-' . uniqid(),
            'account_user_id' => $tenant['accountUser']->id,
            'carrier_id' => $tenant['carrier']->id,
            'warehouse_id' => $tenant['warehouseId'],
            'statut' => 1,
        ]);

        // Delivered order in City A billed 32 vs expected 25 -> over (+7.00, source='account')
        $ordOver = $this->createOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'city_id' => $cityAccount->id,
            'pickup_id' => $pickup->id,
            'carrier_price' => 32,
            'real_carrier_price' => 32,
            'discount' => 10,
        ]);
        OrderPva::create([
            'order_id' => $ordOver->id,
            'product_variation_attribute_id' => $product['pva_id'],
            'account_user_id' => $tenant['accountUser']->id,
            'price' => 200,
            'quantity' => 1,
            'order_status_id' => OrderStatus::DELIVERED,
        ]);

        // Delivered order in City B billed 28 vs expected 30 -> under (-2.00, source='default')
        $ordUnder = $this->createOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'city_id' => $cityDefault->id,
            'pickup_id' => $pickup->id,
            'carrier_price' => 28,
            'real_carrier_price' => 28,
        ]);
        OrderPva::create([
            'order_id' => $ordUnder->id,
            'product_variation_attribute_id' => $product['pva_id'],
            'account_user_id' => $tenant['accountUser']->id,
            'price' => 100,
            'quantity' => 1,
            'order_status_id' => OrderStatus::DELIVERED,
        ]);

        // Delivered order in City C (no tariff) -> no_tariff
        $ordNoTariff = $this->createOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'city_id' => $cityNoTariff->id,
            'pickup_id' => $pickup->id,
            'carrier_price' => 20,
            'real_carrier_price' => 20,
        ]);
        OrderPva::create([
            'order_id' => $ordNoTariff->id,
            'product_variation_attribute_id' => $product['pva_id'],
            'account_user_id' => $tenant['accountUser']->id,
            'price' => 100,
            'quantity' => 1,
            'order_status_id' => OrderStatus::DELIVERED,
        ]);

        // 1. create() returns batch tariff variance metadata
        $createRes = $this->getJson('/api/shipments/create?' . http_build_query([
            'orders' => [
                'inactive' => [
                    'carrier' => $tenant['carrier']->id,
                    'shipment_type_id' => 1,
                    'pagination' => ['per_page' => 20, 'current_page' => 0],
                ],
            ],
        ]))->assertOk()->json('data.orders.inactive.data');
        $byId = collect($createRes)->keyBy('id');

        $this->assertEquals(25.0, $byId[$ordOver->id]['expected_tariff']);
        $this->assertEquals(7.0, $byId[$ordOver->id]['tariff_variance']);
        $this->assertSame('over', $byId[$ordOver->id]['tariff_status']);
        $this->assertSame('account', $byId[$ordOver->id]['tariff_source']);
        $this->assertSame($cityAccount->title, $byId[$ordOver->id]['city_title']);

        $this->assertEquals(30.0, $byId[$ordUnder->id]['expected_tariff']);
        $this->assertEquals(-2.0, $byId[$ordUnder->id]['tariff_variance']);
        $this->assertSame('under', $byId[$ordUnder->id]['tariff_status']);
        $this->assertSame('default', $byId[$ordUnder->id]['tariff_source']);

        $this->assertNull($byId[$ordNoTariff->id]['expected_tariff']);
        $this->assertNull($byId[$ordNoTariff->id]['tariff_variance']);
        $this->assertSame('no_tariff', $byId[$ordNoTariff->id]['tariff_status']);
        $this->assertNull($byId[$ordNoTariff->id]['tariff_source']);

        // Also verify status-aware RETURN tariff lookup on a RETURNED order in City A (return=12 vs price=25)
        $ordRet = $this->createOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::RETURNED,
            'city_id' => $cityAccount->id,
            'pickup_id' => $pickup->id,
            'carrier_price' => 12,
            'real_carrier_price' => 12,
        ]);
        $retCreateRes = $this->getJson('/api/shipments/create?' . http_build_query([
            'orders' => [
                'inactive' => [
                    'carrier' => $tenant['carrier']->id,
                    'shipment_type_id' => 2,
                    'pagination' => ['per_page' => 20, 'current_page' => 0],
                ],
            ],
        ]))->assertOk()->json('data.orders.inactive.data');
        $retRow = collect($retCreateRes)->firstWhere('id', $ordRet->id);
        $this->assertEquals(12.0, $retRow['expected_tariff']);
        $this->assertEquals(0.0, $retRow['tariff_variance']);
        $this->assertSame('ok', $retRow['tariff_status']);
        $this->assertSame('account', $retRow['tariff_source']);

        // 2. store() rejects non-zero adjustment_amount when adjustment_reason is missing or empty
        $this->postJson('/api/shipments', [[
            'carrier_id' => $tenant['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'warehouse_id' => $tenant['warehouseId'],
            'title' => 'Missing reason test',
            'statut' => 1,
            'adjustment_amount' => -50,
            'orders' => [],
        ]])->assertStatus(422);

        $this->postJson('/api/shipments', [[
            'carrier_id' => $tenant['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'warehouse_id' => $tenant['warehouseId'],
            'title' => 'Blank reason test',
            'statut' => 1,
            'adjustment_amount' => 25,
            'adjustment_reason' => '   ',
            'orders' => [],
        ]])->assertStatus(422);

        // 3. Create shipment directly with adjustment_amount = 0 first -> preserves F-QW-1 math
        // Order ordOver: gross=200, discount=10, real_carrier_price=32 => orders_net_expected = 200 - 10 - 32 = 158.00
        $parentShipment = Shipment::create([
            'code' => 'SHP-ADJ-' . substr(uniqid(), -5),
            'title' => 'Adjustment Slip',
            'warehouse_id' => $tenant['warehouseId'],
            'carrier_id' => $tenant['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'account_user_id' => $tenant['accountUser']->id,
            'statut' => 1,
            'adjustment_amount' => 0,
            'adjustment_reason' => null,
        ]);
        $childShipment = Shipment::create([
            'code' => $parentShipment->code . '-C',
            'shipment_id' => $parentShipment->id,
            'warehouse_id' => $tenant['warehouseId'],
            'carrier_id' => $tenant['carrier']->id,
            'shipment_type_id' => $shipmentTypeId,
            'account_user_id' => $tenant['accountUser']->id,
            'statut' => 1,
        ]);
        $ordOver->update(['shipment_id' => $childShipment->id]);

        // Cash inflow 100 DH + carrier_fee outflow 32 DH => cash_received = 100, remaining = 158 - 100 = 58
        Transaction::create([
            'code' => 'TX-IN-' . uniqid(),
            'account_user_id' => $tenant['accountUser']->id,
            'transaction_type' => Shipment::class,
            'transaction_id' => $parentShipment->id,
            'amount' => 100,
            'direction' => 'in',
            'category' => 'shipment',
            'transaction_type_id' => 1,
            'statut' => 1,
        ]);
        Transaction::create([
            'code' => 'TX-FEE-' . uniqid(),
            'account_user_id' => $tenant['accountUser']->id,
            'transaction_type' => Shipment::class,
            'transaction_id' => $parentShipment->id,
            'amount' => 32,
            'direction' => 'out',
            'category' => 'carrier_fee',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // Baseline (adjustment_amount == 0) preserves F-QW-1 math
        $printZero = $this->getJson("/api/shipments/print/{$parentShipment->id}")->assertOk()->json('data');
        $this->assertEquals(0.0, (float) $printZero['totals']['adjustment_amount']);
        $this->assertEquals(158.0, (float) $printZero['totals']['orders_net_total']);
        $this->assertEquals(58.0, (float) $printZero['totals']['total_amount']);

        // 4. update() rejects non-zero adjustment_amount without reason
        $this->putJson("/api/shipments/{$parentShipment->id}", [[
            'id' => $parentShipment->id,
            'carrier_id' => $tenant['carrier']->id,
            'warehouse_id' => $tenant['warehouseId'],
            'adjustment_amount' => -20,
        ]])->assertStatus(422);

        // 5. update() with negative adjustment (-20 DH, deduction) reduces orders_net_expected to 138 and remaining to 38
        $this->putJson("/api/shipments/{$parentShipment->id}", [[
            'id' => $parentShipment->id,
            'carrier_id' => $tenant['carrier']->id,
            'warehouse_id' => $tenant['warehouseId'],
            'adjustment_amount' => -20,
            'adjustment_reason' => 'Lost parcel deduction',
        ]])->assertOk();

        // Check consistent sign across index, edit, printShipment, printShipmentPdf
        $idxRow = collect($this->getJson('/api/shipments?search=' . urlencode($parentShipment->code))->assertOk()->json('data'))
            ->firstWhere('id', $parentShipment->id);
        $this->assertEquals(-20.0, (float) $idxRow['adjustment_amount']);
        $this->assertSame('Lost parcel deduction', $idxRow['adjustment_reason']);
        $this->assertEquals(38.0, (float) $idxRow['remaining_balance']);

        $editRes = $this->getJson("/api/shipments/{$parentShipment->id}/edit?" . http_build_query([
            'shipmentInfo' => 1,
            'transactions' => ['active' => ['per_page' => 10, 'current_page' => 0]],
        ]))->assertOk()->json('data');
        $this->assertEquals(-20.0, (float) $editRes['shipmentInfo']['data']['adjustment_amount']);
        $this->assertSame('Lost parcel deduction', $editRes['shipmentInfo']['data']['adjustment_reason']);
        $this->assertEquals(25.0, (float) $editRes['shipmentInfo']['data']['orders'][0]['expected_tariff']);
        $this->assertEquals(7.0, (float) $editRes['shipmentInfo']['data']['orders'][0]['tariff_variance']);
        $this->assertEquals(-20.0, (float) $editRes['transactions']['active']['summary']['adjustment_amount']);
        $this->assertEquals(138.0, (float) $editRes['transactions']['active']['summary']['orders_net_expected']);
        $this->assertEquals(38.0, (float) $editRes['transactions']['active']['summary']['remaining_balance']);

        $printNeg = $this->getJson("/api/shipments/print/{$parentShipment->id}")->assertOk()->json('data');
        $this->assertEquals(-20.0, (float) $printNeg['shipment']['adjustment_amount']);
        $this->assertSame('Lost parcel deduction', $printNeg['shipment']['adjustment_reason']);
        $this->assertEquals(138.0, (float) $printNeg['totals']['orders_net_total']);
        $this->assertEquals(38.0, (float) $printNeg['totals']['total_amount']);

        $pdfRes = $this->getJson("/api/shipments/print/{$parentShipment->id}/pdf")->assertOk()->json();
        $this->assertSame(1, $pdfRes['statut']);
        $this->assertNotEmpty(base64_decode($pdfRes['data'], true));
    }

    // =========================================================================
    // F-CW-6: Payment Workspace Meta Split & Expense Edit/Void/Private Receipt
    // =========================================================================

    public function test_fcw6_workspace_meta_split_reduces_queries_and_preserves_default(): void
    {
        $tenant = $this->createTenant('Meta');
        $this->actAsUser($tenant['user']);

        // 1. Dedicated meta endpoint returns options, rules, unallocated_lines
        $metaRes = $this->getJson('/api/payments/workspace/meta')
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonStructure([
                'data' => [
                    'options' => ['users', 'suppliers', 'carriers', 'payment_methods', 'expense_types', 'compensations', 'goals', 'operators'],
                    'rules',
                    'unallocated_lines',
                ],
            ]);
        $this->assertNotEmpty($metaRes->json('data.options.users'));

        // 2. Default GET /api/payments/workspace (include_meta omitted) keeps backward-compatible full payload
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fullRes = $this->getJson('/api/payments/workspace?per_page=10&page=1')->assertOk();
        $fullQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $fullData = $fullRes->json('data');
        $this->assertArrayHasKey('options', $fullData);
        $this->assertArrayHasKey('rules', $fullData);
        $this->assertArrayHasKey('unallocated_lines', $fullData);

        // 3. GET /api/payments/workspace?include_meta=0 omits meta keys and runs strictly fewer SQL queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $slimRes = $this->getJson('/api/payments/workspace?include_meta=0&per_page=10&page=1')->assertOk();
        $slimQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $slimData = $slimRes->json('data');
        $this->assertArrayHasKey('summary', $slimData);
        $this->assertArrayHasKey('payments', $slimData);
        $this->assertArrayNotHasKey('options', $slimData);
        $this->assertArrayNotHasKey('rules', $slimData);
        $this->assertArrayNotHasKey('unallocated_lines', $slimData);
        $this->assertLessThan(
            $fullQueryCount,
            $slimQueryCount,
            "Expected include_meta=0 ({$slimQueryCount} queries) to run strictly fewer queries than full workspace ({$fullQueryCount} queries)."
        );
    }

    public function test_fcw6_expense_edit_sync_paid_block_void_reason_and_private_receipt_lifecycle(): void
    {
        Storage::fake('local');

        $tenantA = $this->createTenant('ExpA');
        $tenantB = $this->createTenant('ExpB');
        $typeA = $this->createExpenseType($tenantA['accountUser']->id, 'Carburant');

        $this->actAsUser($tenantA['user']);

        // 1. Create unpaid expense -> creates linked root Payment + Paymentable
        $created = $this->postJson('/api/expenses', [
            'amount' => 250,
            'expense_type_id' => $typeA->id,
            'description' => 'Diesel initial',
            'date' => '2031-07-01',
        ])->assertOk()->json('data.0');
        $expenseId = $created['id'];
        $paymentId = $created['payment']['id'];
        $this->assertFalse($created['has_receipt']);
        $this->assertNull($created['void_reason']);

        // 2. Edit unpaid expense -> syncs linked root Payment + Paymentable + appends updated audit
        $updated = $this->putJson("/api/expenses/{$expenseId}", [
            'amount' => 315.5,
            'description' => 'Diesel maj',
            'date' => '2031-07-05',
            'expense_type_id' => $typeA->id,
        ])->assertOk()->json('data');

        $this->assertEquals(315.5, (float) $updated['amount']);
        $this->assertEquals(315.5, (float) $updated['payment']['total_amount']);
        $this->assertSame('2031-07-05', $updated['payment']['date_debut']);
        $this->assertSame('2031-07-05', $updated['payment']['date_end']);
        $this->assertSame('Diesel maj', $updated['payment']['description']);

        $linkedLine = Paymentable::where('payment_id', $paymentId)
            ->where('paymentable_type', Expense::class)
            ->where('paymentable_id', $expenseId)
            ->firstOrFail();
        $this->assertEquals(315.5, (float) $linkedLine->amount);
        $this->assertEquals(315.5, (float) $linkedLine->commission);
        $this->assertTrue(
            Payment::where('payment_id', $paymentId)
                ->where('payment_type', 'audit')
                ->where('event_type', 'updated')
                ->exists()
        );

        // 3. Receipt upload on private local disk, replace cleans up old file, inline download works
        $file1 = UploadedFile::fake()->create('receipt1.pdf', 12, 'application/pdf');
        $up1 = $this->post("/api/expenses/{$expenseId}/receipt", ['file' => $file1], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.has_receipt', true)
            ->json('data');
        $path1 = $up1['receipt_path'];
        $this->assertStringStartsWith('expenses/receipts/' . $tenantA['account']->id . '/', $path1);
        Storage::disk('local')->assertExists($path1);

        // Replace with image receipt -> old file deleted from local disk
        $file2 = UploadedFile::fake()->image('receipt2.png', 100, 100);
        $up2 = $this->post("/api/expenses/{$expenseId}/receipt", ['file' => $file2], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('data');
        $path2 = $up2['receipt_path'];
        $this->assertNotSame($path1, $path2);
        Storage::disk('local')->assertMissing($path1);
        Storage::disk('local')->assertExists($path2);

        // Inline download by owner succeeds
        $dl = $this->get("/api/expenses/{$expenseId}/receipt")->assertOk();
        $this->assertStringContainsString('inline;', (string) $dl->headers->get('Content-Disposition'));

        // Cross-tenant download & upload must return 404
        $this->actAsUser($tenantB['user']);
        $this->get("/api/expenses/{$expenseId}/receipt")->assertStatus(404);
        $this->post("/api/expenses/{$expenseId}/receipt", [
            'file' => UploadedFile::fake()->create('steal.pdf', 5, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(404);

        // 4. Switch back to Tenant A: void unpaid expense with reason
        $this->actAsUser($tenantA['user']);
        $this->deleteJson("/api/expenses/{$expenseId}", ['reason' => 'Duplicate vendor invoice'])
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $voidedExpense = Expense::withTrashed()->findOrFail($expenseId);
        $this->assertNotNull($voidedExpense->deleted_at);
        $this->assertSame('Duplicate vendor invoice', $voidedExpense->void_reason);
        $this->assertSame(PaymentLedgerService::STATUS_CANCELLED, (int) Payment::findOrFail($paymentId)->statut);
        $cancelAudit = Payment::where('payment_id', $paymentId)
            ->where('payment_type', 'audit')
            ->where('event_type', 'cancelled')
            ->latest('id')
            ->first();
        $this->assertNotNull($cancelAudit);
        $this->assertStringContainsString('Duplicate vendor invoice', (string) $cancelAudit->description);

        // 5. Paid expense cannot be edited (422)
        $paidExpense = $this->postJson('/api/expenses', [
            'amount' => 120,
            'expense_type_id' => $typeA->id,
            'description' => 'Paid toll',
            'date' => '2031-07-02',
            'paid_now' => true,
            'payment_method_id' => $tenantA['paymentMethodId'],
            'settlement_reference' => 'EXP-PAID-' . uniqid(),
        ])->assertOk()->json('data.0');

        $this->putJson("/api/expenses/{$paidExpense['id']}", [
            'amount' => 999,
            'description' => 'Tamper paid expense',
        ])->assertStatus(422);
    }
}

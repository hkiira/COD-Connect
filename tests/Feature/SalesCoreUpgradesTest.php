<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Address;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\City;
use App\Models\Customer;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderComment;
use App\Models\OrderPva;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Permission;
use App\Models\Phone;
use App\Models\Role;
use App\Models\Source;
use App\Models\User;
use App\Services\AccessPermissionService;
use App\Services\Notifications\OrderNotificationContext;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class SalesCoreUpgradesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';
        AccountContext::flush();
        OrderNotificationContext::flush();
    }

    protected function tearDown(): void
    {
        OrderNotificationContext::flush();
        AccountContext::flush();
        parent::tearDown();
    }

    /**
     * @return array{
     *   account: Account,
     *   user: User,
     *   accountUser: AccountUser,
     *   brand: Brand,
     *   source: Source,
     *   brandSourceId: int,
     *   cityId: int,
     *   otherCityId: int,
     *   paymentTypeId: int,
     *   paymentMethodId: int,
     *   warehouseId: int
     * }
     */
    private function createTenant(string $label = 'A'): array
    {
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'SCW',
            'lastname' => $label,
            'name' => 'SCW ' . $label,
            'email' => "scw-{$suffix}@example.test",
            'password' => bcrypt('password'),
            'statut' => 1,
        ]);

        $account = Account::create([
            'title' => 'SCW Account ' . $suffix,
            'name' => 'SCW Account ' . $suffix,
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

        $cities = City::orderBy('id')->limit(2)->pluck('id')->all();
        if (count($cities) < 2) {
            $regionId = DB::table('regions')->value('id');
            while (count($cities) < 2) {
                $cities[] = City::create([
                    'title' => 'SCW City ' . uniqid(),
                    'region_id' => $regionId,
                    'statut' => 1,
                ])->id;
            }
        }

        return [
            'account' => $account,
            'user' => $user,
            'accountUser' => $accountUser,
            'brand' => $brand,
            'source' => $source,
            'brandSourceId' => (int) $brandSource->id,
            'cityId' => (int) $cities[0],
            'otherCityId' => (int) $cities[1],
            'paymentTypeId' => $paymentTypeId,
            'paymentMethodId' => $paymentMethodId,
            'warehouseId' => (int) $warehouseId,
        ];
    }

    private function createAccountUserWithPermissions(Account $account, array $permissions, string $label): array
    {
        app(AccessPermissionService::class)->ensureCatalog();
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'Agent',
            'lastname' => $label,
            'name' => 'Agent ' . $label,
            'email' => "scw-agent-{$suffix}@example.test",
            'password' => bcrypt('password'),
            'statut' => 1,
        ]);

        $accountUser = AccountUser::create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        foreach ($permissions as $permName) {
            $perm = Permission::where('name', $permName)->where('guard_name', 'api')->first();
            if ($perm) {
                DB::table('model_has_permissions')->updateOrInsert([
                    'permission_id' => $perm->id,
                    'model_type' => AccountUser::class,
                    'model_id' => $accountUser->id,
                ], []);
            }
        }

        return ['user' => $user, 'accountUser' => $accountUser];
    }

    private function actAsUser(User $user): void
    {
        AccountContext::flush();
        Passport::actingAs($user, [], 'api');
        $this->actingAs($user, 'api');
    }

    private function makeOrder(array $tenant, Customer $customer, array $overrides = []): Order
    {
        return AccountContext::run($tenant['account']->id, function () use ($tenant, $customer, $overrides) {
            return Order::create(array_merge([
                'code' => 'SCW-' . strtoupper(uniqid()),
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
                'carrier_price' => 25,
            ], $overrides));
        });
    }

    private function addLine(Order $order, int $accountUserId, int $pvaId, float $price, int $qty, int $statusId = OrderStatus::PENDING): OrderPva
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

    /**
     * @return array<int, object{id: int, product_id: int}>
     */
    private function getSamplePvas(int $count = 2): array
    {
        $rows = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->select('pva.id', 'pva.product_id')
            ->limit($count)
            ->get()
            ->all();

        if (count($rows) < 1) {
            $this->markTestSkipped('Database needs at least one product_variation_attribute row.');
        }

        return $rows;
    }

    private function findConfirmCommentId(): int
    {
        $commentId = DB::table('comments')
            ->whereNull('deleted_at')
            ->where('statut', 1)
            ->where(function ($q) {
                $q->where('new_statut', OrderStatus::CONFIRMED)
                    ->orWhere(function ($sub) {
                        $sub->whereNull('new_statut')
                            ->whereIn('comment_id', function ($inner) {
                                $inner->select('id')
                                    ->from('comments')
                                    ->where('current_statut', OrderStatus::CONFIRMED);
                            });
                    });
            })
            ->value('id');

        if (! $commentId) {
            $parentId = DB::table('comments')->insertGetId([
                'title' => 'Confirmée Parent',
                'current_statut' => OrderStatus::CONFIRMED,
                'statut' => 1,
                'is_change' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $commentId = DB::table('comments')->insertGetId([
                'title' => 'Confirmée',
                'comment_id' => $parentId,
                'new_statut' => OrderStatus::CONFIRMED,
                'statut' => 1,
                'is_change' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return (int) $commentId;
    }

    // ------------------------------------------------------------------
    // S-CW-2: Duplicates clustering, status_scope, dismiss, merge
    // ------------------------------------------------------------------

    public function test_scw2_cross_customer_phone_clustering_status_scope_dismiss_and_resurface(): void
    {
        $tenant = $this->createTenant('DUP1');
        $tenantForeign = $this->createTenant('DUPF');
        $this->actAsUser($tenant['user']);

        $baseTime = now()->subMinutes(15);

        // Cross-customer phone pair:
        // Customer A has phone attached to ORDER phoneable ('0612345678')
        // Customer B has same phone in international format attached to CUSTOMER phoneable ('+212 612-345-678')
        $custA = Customer::create(['name' => 'Cross Alice', 'account_id' => $tenant['account']->id]);
        $custB = Customer::create(['name' => 'Cross Bob', 'account_id' => $tenant['account']->id]);

        $phoneOrder = Phone::create(['title' => '0612345678', 'account_id' => $tenant['account']->id]);
        $phoneCustomer = Phone::create(['title' => '+212 612-345-678', 'account_id' => $tenant['account']->id]);
        $custB->phones()->attach($phoneCustomer->id);

        $orderA = $this->makeOrder($tenant, $custA, [
            'order_status_id' => OrderStatus::PENDING,
            'created_at' => $baseTime,
        ]);
        $orderA->phones()->attach($phoneOrder->id);

        $orderB = $this->makeOrder($tenant, $custB, [
            'order_status_id' => OrderStatus::CONFIRMED,
            'created_at' => $baseTime->copy()->addMinutes(2),
        ]);

        // All-terminal cluster (DELIVERED + CANCELLED) -> hidden under default status_scope=active, shown under status_scope=all
        $custTerm = Customer::create(['name' => 'Terminal Client', 'account_id' => $tenant['account']->id]);
        $term1 = $this->makeOrder($tenant, $custTerm, [
            'order_status_id' => OrderStatus::DELIVERED,
            'created_at' => $baseTime,
        ]);
        $term2 = $this->makeOrder($tenant, $custTerm, [
            'order_status_id' => OrderStatus::CANCELLED,
            'created_at' => $baseTime->copy()->addMinute(),
        ]);

        // Mixed cluster (1 DELIVERED + 1 PENDING) -> MUST remain visible under default status_scope=active
        $custMixed = Customer::create(['name' => 'Mixed Client', 'account_id' => $tenant['account']->id]);
        $mix1 = $this->makeOrder($tenant, $custMixed, [
            'order_status_id' => OrderStatus::DELIVERED,
            'created_at' => $baseTime,
        ]);
        $mix2 = $this->makeOrder($tenant, $custMixed, [
            'order_status_id' => OrderStatus::PENDING,
            'created_at' => $baseTime->copy()->addMinute(),
        ]);

        // 1. Default status_scope = active
        $resActive = $this->getJson('/api/orders/duplicates?window_hours=48')
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $activeGroups = collect($resActive->json('data.groups'));

        // Cross-customer phone cluster found
        $crossGroup = $activeGroups->firstWhere('group_key', 'phone:0612345678');
        $this->assertNotNull($crossGroup, 'Cross-customer cluster across Order and Customer phoneables must be detected');
        $this->assertSame('cross_customer_phone', $crossGroup['match_type']);
        $this->assertEqualsCanonicalizing([$custA->id, $custB->id], $crossGroup['customer_ids']);
        $this->assertSame($orderB->id, $crossGroup['recommended_keep_id']); // CONFIRMED outranks PENDING
        $this->assertTrue($crossGroup['can_merge_into_keep']);

        $rowA = collect($crossGroup['orders'])->firstWhere('id', $orderA->id);
        $this->assertSame('Cross Alice', $rowA['customer_name']);
        $this->assertSame($tenant['brand']->title, $rowA['brand']['title']);
        $this->assertSame($tenant['source']->title, $rowA['source']['title']);
        $this->assertTrue($rowA['can_merge']);

        // Mixed cluster present; all-terminal cluster excluded by default
        $this->assertNotNull($activeGroups->firstWhere('group_key', 'customer:' . $custMixed->id));
        $this->assertNull($activeGroups->firstWhere('group_key', 'customer:' . $custTerm->id));

        // 2. status_scope = all includes all-terminal cluster
        $resAll = $this->getJson('/api/orders/duplicates?window_hours=48&status_scope=all')->assertOk();
        $allGroups = collect($resAll->json('data.groups'));
        $this->assertNotNull($allGroups->firstWhere('group_key', 'customer:' . $custTerm->id));

        // 3. Search by normalized phone finds cross-customer group
        $resSearch = $this->getJson('/api/orders/duplicates?window_hours=48&search=0612345678')->assertOk();
        $searchGroups = collect($resSearch->json('data.groups'));
        $this->assertNotNull($searchGroups->firstWhere('group_key', 'phone:0612345678'));
        $this->assertNull($searchGroups->firstWhere('group_key', 'customer:' . $custMixed->id));

        // 4. Dismiss rejects foreign tenant order IDs with 422
        $foreignCust = Customer::create(['name' => 'Foreign Dup', 'account_id' => $tenantForeign['account']->id]);
        $foreignOrder = $this->makeOrder($tenantForeign, $foreignCust);

        $this->postJson('/api/orders/duplicates/dismiss', [
            'group_key' => 'phone:0612345678',
            'order_ids' => [$orderA->id, $foreignOrder->id],
        ])->assertStatus(422);

        // 5. Dismiss cross-customer cluster -> disappears from index
        $this->postJson('/api/orders/duplicates/dismiss', [
            'group_key' => $crossGroup['group_key'],
            'order_ids' => [$orderA->id, $orderB->id],
            'reason' => 'Deux membres de la même famille',
        ])->assertOk()->assertJsonPath('statut', 1);

        $this->assertDatabaseHas('duplicate_group_dismissals', [
            'account_id' => $tenant['account']->id,
            'order_signature' => $crossGroup['order_signature'],
            'reason' => 'Deux membres de la même famille',
        ]);

        $resAfterDismiss = $this->getJson('/api/orders/duplicates?window_hours=48')->assertOk();
        $this->assertNull(collect($resAfterDismiss->json('data.groups'))->firstWhere('group_key', 'phone:0612345678'));

        // 6. A 3rd order arrives with same phone -> new order_signature -> cluster re-surfaces!
        $orderC = $this->makeOrder($tenant, $custB, [
            'order_status_id' => OrderStatus::PENDING,
            'created_at' => $baseTime->copy()->addMinutes(5),
        ]);

        $resResurfaced = $this->getJson('/api/orders/duplicates?window_hours=48')->assertOk();
        $resurfaced = collect($resResurfaced->json('data.groups'))->firstWhere('group_key', 'phone:0612345678');
        $this->assertNotNull($resResurfaced);
        $this->assertNotNull($resurfaced, 'Cluster must re-surface when a new order alters order_signature');
        $this->assertSame(3, $resurfaced['orders_count']);
        $this->assertNotSame($crossGroup['order_signature'], $resurfaced['order_signature']);
    }

    public function test_scw2_merge_sums_quantities_preserves_notes_writes_audit_comments_and_rejects_invalid(): void
    {
        $tenant = $this->createTenant('MRG');
        $tenantForeign = $this->createTenant('MRGF');
        $this->actAsUser($tenant['user']);

        $pvas = $this->getSamplePvas(2);
        $pva1 = (int) $pvas[0]->id;
        $pva2 = (int) ($pvas[1]->id ?? $pvas[0]->id);
        $auId = (int) $tenant['accountUser']->id;

        $customer = Customer::create(['name' => 'Merge Client', 'account_id' => $tenant['account']->id]);

        $keepOrder = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::CONFIRMED,
            'note' => 'Original note',
        ]);
        $keepLine = $this->addLine($keepOrder, $auId, $pva1, 200.00, 1, OrderStatus::CONFIRMED);

        $childOrder = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::PENDING,
            'note' => 'Appeler apres 18h',
        ]);
        // Matching (pva1, 200) -> quantity must sum to 1 + 2 = 3
        $this->addLine($childOrder, $auId, $pva1, 200.00, 2, OrderStatus::PENDING);
        // Distinct price (or pva2) -> new line added on keepOrder
        $distinctPrice = ($pva2 === $pva1) ? 350.00 : 180.00;
        $this->addLine($childOrder, $auId, $pva2, $distinctPrice, 1, OrderStatus::PENDING);
        // Abandoned line (status 2) -> must NOT be merged into keepOrder
        $this->addLine($childOrder, $auId, $pva1, 999.00, 5, OrderStatus::ABANDONED);

        // 1. Reject merging order into itself (422)
        $this->postJson('/api/orders/duplicates/merge', [
            'keep_order_id' => $keepOrder->id,
            'merge_order_ids' => [$keepOrder->id],
        ])->assertStatus(422);

        // 2. Reject merging a foreign-tenant order (422)
        $foreignCust = Customer::create(['name' => 'Foreign Merge', 'account_id' => $tenantForeign['account']->id]);
        $foreignOrder = $this->makeOrder($tenantForeign, $foreignCust);

        $this->postJson('/api/orders/duplicates/merge', [
            'keep_order_id' => $keepOrder->id,
            'merge_order_ids' => [$foreignOrder->id],
        ])->assertStatus(422);

        // 3. Reject merging a shipped / delivered order (422)
        $deliveredOrder = $this->makeOrder($tenant, $customer, [
            'order_status_id' => OrderStatus::DELIVERED,
        ]);
        $this->postJson('/api/orders/duplicates/merge', [
            'keep_order_id' => $keepOrder->id,
            'merge_order_ids' => [$deliveredOrder->id],
        ])->assertStatus(422);

        $existingPickupId = DB::table('pickups')->value('id');
        if ($existingPickupId) {
            $pickupLinked = $this->makeOrder($tenant, $customer, [
                'order_status_id' => OrderStatus::CONFIRMED,
                'pickup_id' => $existingPickupId,
            ]);
            $this->postJson('/api/orders/duplicates/merge', [
                'keep_order_id' => $keepOrder->id,
                'merge_order_ids' => [$pickupLinked->id],
            ])->assertStatus(422);
        }

        // 4. Valid merge succeeds
        $res = $this->postJson('/api/orders/duplicates/merge', [
            'keep_order_id' => $keepOrder->id,
            'merge_order_ids' => [$childOrder->id],
        ])->assertOk()->assertJsonPath('statut', 1);

        $this->assertSame($keepOrder->id, $res->json('data.keep_order_id'));
        $this->assertSame([$childOrder->id], $res->json('data.merged_order_ids'));
        $this->assertSame(1, $res->json('data.items_merged'));
        $this->assertSame(1, $res->json('data.items_added'));

        // Quantities summed on matching line, distinct line added, abandoned line ignored
        $this->assertSame(3, (int) $keepLine->fresh()->quantity);
        $activeKeepLines = OrderPva::where('order_id', $keepOrder->id)->get();
        $this->assertCount(2, $activeKeepLines);
        $this->assertTrue($activeKeepLines->contains(fn ($l) => (float) $l->price === $distinctPrice && (int) $l->quantity === 1));
        $this->assertFalse($activeKeepLines->contains(fn ($l) => (float) $l->price === 999.00));

        // Note preserved with child code tag
        $keepFresh = $keepOrder->fresh();
        $this->assertStringContainsString('Original note', (string) $keepFresh->note);
        $this->assertStringContainsString("[{$childOrder->code}] Appeler apres 18h", (string) $keepFresh->note);

        // Audit comments written on kept & merged orders
        $keepComment = OrderComment::where('order_id', $keepOrder->id)->latest('id')->first();
        $this->assertNotNull($keepComment);
        $this->assertStringContainsString($childOrder->code, (string) $keepComment->title);

        $childComment = OrderComment::where('order_id', $childOrder->id)->latest('id')->first();
        $this->assertNotNull($childComment);
        $this->assertStringContainsString("Fusionnée dans la commande {$keepOrder->code}", (string) $childComment->title);

        // Child order & child lines soft-deleted
        $this->assertSoftDeleted('orders', ['id' => $childOrder->id]);
        $this->assertSame(0, OrderPva::where('order_id', $childOrder->id)->count());
    }

    // ------------------------------------------------------------------
    // S-CW-3: Bulk status, print labels, streaming CSV exports
    // ------------------------------------------------------------------

    public function test_scw3_bulk_status_partial_failure_and_single_batched_notification(): void
    {
        Http::fake();
        config(['orders.enforce_transitions' => 'enforce']);

        $tenant = $this->createTenant('BULK');
        $tenantForeign = $this->createTenant('BULKF');

        // Teammate with orders.prepare receives CONFIRMED notifications; acting admin does not self-notify
        $teammate = $this->createAccountUserWithPermissions(
            $tenant['account'],
            ['workspace.view', 'orders.view', 'orders.prepare'],
            'PrepTeammate'
        );

        $this->actAsUser($tenant['user']);

        $customer = Customer::create(['name' => 'Bulk Client', 'account_id' => $tenant['account']->id]);
        $pending1 = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::PENDING]);
        $pending2 = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::PENDING]);
        $delivered = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::DELIVERED]);

        $foreignCust = Customer::create(['name' => 'Foreign Bulk', 'account_id' => $tenantForeign['account']->id]);
        $foreignOrder = $this->makeOrder($tenantForeign, $foreignCust, ['order_status_id' => OrderStatus::PENDING]);

        $confirmCommentId = $this->findConfirmCommentId();

        $res = $this->postJson('/api/orders/bulk-status', [
            'order_ids' => [$pending1->id, $pending2->id, $delivered->id, $foreignOrder->id],
            'comment_id' => $confirmCommentId,
            'title' => 'Confirmation en masse',
        ])->assertOk()->assertJsonPath('statut', 1);

        $succeededIds = collect($res->json('data.succeeded'))->pluck('order_id')->all();
        $failedIds = collect($res->json('data.failed'))->pluck('order_id')->all();

        $this->assertEqualsCanonicalizing([$pending1->id, $pending2->id], $succeededIds);
        $this->assertEqualsCanonicalizing([$delivered->id, $foreignOrder->id], $failedIds);

        $this->assertSame(OrderStatus::CONFIRMED, (int) $pending1->fresh()->order_status_id);
        $this->assertSame(OrderStatus::CONFIRMED, (int) $pending2->fresh()->order_status_id);
        $this->assertSame(OrderStatus::DELIVERED, (int) $delivered->fresh()->order_status_id);
        $this->assertSame(OrderStatus::PENDING, (int) $foreignOrder->fresh()->order_status_id);

        // Single batched notification for teammate, zero self-notifications for actor
        $this->assertSame(0, $tenant['accountUser']->notifications()->count(), 'Actor must not receive self-notifications');
        $this->assertSame(1, $teammate['accountUser']->notifications()->count(), 'Teammate must receive exactly 1 batched notification');
    }

    public function test_scw3_print_labels_returns_valid_base64_pdf_and_cleans_temp_qr(): void
    {
        $tenant = $this->createTenant('PDF');
        $this->actAsUser($tenant['user']);

        $pvas = $this->getSamplePvas(1);
        $auId = (int) $tenant['accountUser']->id;

        $customer = Customer::create(['name' => 'Label Client', 'account_id' => $tenant['account']->id]);
        $phone = Phone::create(['title' => '0655443322', 'account_id' => $tenant['account']->id]);
        $address = Address::create([
            'title' => '12 Rue Liberté',
            'city_id' => $tenant['cityId'],
            'account_id' => $tenant['account']->id,
        ]);

        $order1 = $this->makeOrder($tenant, $customer, ['discount' => 20]);
        $order1->phones()->attach($phone->id);
        $order1->addresses()->attach($address->id);
        $this->addLine($order1, $auId, (int) $pvas[0]->id, 250, 1);

        $order2 = $this->makeOrder($tenant, $customer, ['discount' => 0]);
        $this->addLine($order2, $auId, (int) $pvas[0]->id, 150, 2);

        $res = $this->postJson('/api/orders/print-labels', [
            'order_ids' => [$order1->id, $order2->id],
        ])->assertOk()->assertJsonPath('statut', 1);

        $base64 = (string) $res->json('data');
        $this->assertNotEmpty($base64);

        $decoded = base64_decode($base64, true);
        $this->assertNotFalse($decoded);
        $this->assertStringStartsWith('%PDF-', $decoded);

        // Temp QR files must be cleaned up
        $safeCode1 = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $order1->code);
        $this->assertFileDoesNotExist(public_path("qrcodes/{$safeCode1}-{$order1->id}.png"));
    }

    public function test_scw3_orders_and_customers_streaming_csv_exports_bom_filters_and_formula_escaping(): void
    {
        $tenant = $this->createTenant('CSV');
        $this->actAsUser($tenant['user']);

        $pvas = $this->getSamplePvas(1);
        $auId = (int) $tenant['accountUser']->id;

        // Customer with formula-injection payloads across name, address, and note + known return rate (40%)
        $evilCustomer = Customer::create([
            'name' => '=SUM(A1:A5)',
            'note' => "\t@cmd('calc')",
            'account_id' => $tenant['account']->id,
        ]);
        $evilPhone = Phone::create(['title' => '+212611223344', 'account_id' => $tenant['account']->id]);
        $evilAddr = Address::create([
            'title' => '-2+3|addr',
            'city_id' => $tenant['cityId'],
            'account_id' => $tenant['account']->id,
        ]);
        $evilCustomer->phones()->attach($evilPhone->id);
        $evilCustomer->addresses()->attach($evilAddr->id);

        $normalCustomer = Customer::create([
            'name' => 'Normal Export Client',
            'note' => 'Safe note',
            'account_id' => $tenant['account']->id,
        ]);

        // 3 delivered + 2 returned => delivery_rate = 60.0%, return_rate = 40.0%
        $o1 = $this->makeOrder($tenant, $evilCustomer, [
            'order_status_id' => OrderStatus::DELIVERED,
            'note' => "\r=HYPERLINK(\"http://evil\")",
        ]);
        $this->addLine($o1, $auId, (int) $pvas[0]->id, 100, 1, OrderStatus::DELIVERED);
        for ($i = 0; $i < 2; $i++) {
            $od = $this->makeOrder($tenant, $evilCustomer, ['order_status_id' => OrderStatus::DELIVERED]);
            $this->addLine($od, $auId, (int) $pvas[0]->id, 100, 1, OrderStatus::DELIVERED);
            $or = $this->makeOrder($tenant, $evilCustomer, ['order_status_id' => OrderStatus::RETURNED]);
            $this->addLine($or, $auId, (int) $pvas[0]->id, 100, 1, OrderStatus::RETURNED);
        }

        $oNormal = $this->makeOrder($tenant, $normalCustomer, ['note' => '@mention']);
        $this->addLine($oNormal, $auId, (int) $pvas[0]->id, 120, 1);

        // 1. Orders CSV export filtered by ids[]
        $orderCsvRes = $this->get("/api/orders/export?ids[]={$o1->id}&ids[]={$oNormal->id}");
        $orderCsvRes->assertOk();
        $this->assertStringContainsString('text/csv', (string) $orderCsvRes->headers->get('Content-Type'));
        $orderCsv = $orderCsvRes->streamedContent();

        // UTF-8 BOM
        $this->assertStringStartsWith("\xEF\xBB\xBF", $orderCsv);

        $orderRows = $this->parseCsv($orderCsv);
        $this->assertCount(3, $orderRows); // header + 2 filtered orders

        $rowO1 = collect(array_slice($orderRows, 1))->first(fn ($r) => (int) $r[0] === $o1->id);
        $this->assertNotNull($rowO1);
        $this->assertSame("'=SUM(A1:A5)", $rowO1[5]);       // '=' escaped
        $this->assertSame("'+212611223344", $rowO1[6]);     // '+' escaped
        $this->assertSame("'-2+3|addr", $rowO1[8]);         // '-' escaped
        $this->assertSame("'\r=HYPERLINK(\"http://evil\")", $rowO1[19]); // "\r" escaped

        $rowNormal = collect(array_slice($orderRows, 1))->first(fn ($r) => (int) $r[0] === $oNormal->id);
        $this->assertNotNull($rowNormal);
        $this->assertSame("'@mention", $rowNormal[19]);      // '@' escaped

        // 2. Customers CSV export filtered by search
        $custCsvRes = $this->get('/api/customers/export?search=' . urlencode('=SUM(A1:A5)'));
        $custCsvRes->assertOk();
        $this->assertStringContainsString('text/csv', (string) $custCsvRes->headers->get('Content-Type'));
        $custCsv = $custCsvRes->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $custCsv);

        $custRows = $this->parseCsv($custCsv);
        $this->assertCount(2, $custRows); // header + 1 matching customer
        $evilRow = $custRows[1];
        $this->assertSame((string) $evilCustomer->id, $evilRow[0]);
        $this->assertSame("'=SUM(A1:A5)", $evilRow[2]);
        $this->assertSame("'+212611223344", $evilRow[3]);
        $this->assertSame("'-2+3|addr", $evilRow[5]);
        $this->assertSame("'\t@cmd('calc')", $evilRow[21]); // "\t" escaped
        $this->assertEquals(60.0, (float) $evilRow[15]);    // Taux de livraison (%) = 60
        $this->assertEquals(40.0, (float) $evilRow[16]);    // Taux de retour (%) = 40 (NOT 4000!)
    }

    // ------------------------------------------------------------------
    // S-CW-4: Customer update syncing unshipped order city_id
    // ------------------------------------------------------------------

    public function test_scw4_customer_update_syncs_unshipped_order_city_and_skips_shipped_or_foreign(): void
    {
        $tenant = $this->createTenant('CITY');
        $tenantForeign = $this->createTenant('CITYF');
        $this->actAsUser($tenant['user']);

        $customer = Customer::create(['name' => 'City Sync Client', 'account_id' => $tenant['account']->id]);
        $address = Address::create([
            'title' => 'Old Street 1',
            'city_id' => $tenant['cityId'],
            'account_id' => $tenant['account']->id,
        ]);
        $customer->addresses()->attach($address->id);

        $unshippedOrder = $this->makeOrder($tenant, $customer, [
            'city_id' => $tenant['cityId'],
            'pickup_id' => null,
            'shipment_id' => null,
        ]);

        // 1. Syncs city_id on unshipped order owned by current account
        $this->putJson("/api/customers/{$customer->id}", [
            [
                'name' => 'City Sync Client',
                'order_id' => $unshippedOrder->id,
                'addresses' => [
                    ['id' => $address->id, 'title' => 'New Street 2', 'city_id' => $tenant['otherCityId']],
                ],
            ],
        ])->assertOk()->assertJsonPath('statut', 1);

        $this->assertSame($tenant['otherCityId'], (int) $unshippedOrder->fresh()->city_id);

        // 2. Does NOT sync when order is already linked to a pickup or shipment
        $existingPickupId = DB::table('pickups')->value('id');
        if ($existingPickupId) {
            $shippedOrder = $this->makeOrder($tenant, $customer, [
                'city_id' => $tenant['cityId'],
                'pickup_id' => $existingPickupId,
            ]);

            $this->putJson("/api/customers/{$customer->id}", [
                [
                    'name' => 'City Sync Client',
                    'order_id' => $shippedOrder->id,
                    'addresses' => [
                        ['id' => $address->id, 'title' => 'New Street 3', 'city_id' => $tenant['otherCityId']],
                    ],
                ],
            ])->assertOk();

            $this->assertSame($tenant['cityId'], (int) $shippedOrder->fresh()->city_id);
        }

        // 3. Does NOT sync when order belongs to a foreign tenant
        $foreignCust = Customer::create(['name' => 'Foreign City', 'account_id' => $tenantForeign['account']->id]);
        $foreignOrder = $this->makeOrder($tenantForeign, $foreignCust, [
            'city_id' => $tenant['cityId'],
            'pickup_id' => null,
            'shipment_id' => null,
        ]);

        $this->putJson("/api/customers/{$customer->id}", [
            [
                'name' => 'City Sync Client',
                'order_id' => $foreignOrder->id,
                'addresses' => [
                    ['id' => $address->id, 'title' => 'New Street 4', 'city_id' => $tenant['otherCityId']],
                ],
            ],
        ])->assertOk();

        $this->assertSame($tenant['cityId'], (int) $foreignOrder->fresh()->city_id);
    }

    // ------------------------------------------------------------------
    // S-CW-7: Eligible offers engine, RBAC, and idempotent attachment
    // ------------------------------------------------------------------

    public function test_scw7_eligible_offers_filtering_rbac_and_idempotent_order_attachment(): void
    {
        $tenant = $this->createTenant('OFF');
        $tenantForeign = $this->createTenant('OFFF');

        $pvas = $this->getSamplePvas(2);
        $pva1 = $pvas[0];
        $product1Id = (int) $pva1->product_id;
        $product2Id = (int) ($pvas[1]->product_id ?? $product1Id);
        $auId = (int) $tenant['accountUser']->id;

        $customer = Customer::create(['name' => 'Offer Client', 'account_id' => $tenant['account']->id]);

        // Helper to insert an offer
        $createOffer = function (array $attrs, int $accountId): Offer {
            return Offer::withoutGlobalScopes()->create(array_merge([
                'code' => 'OF-' . strtoupper(uniqid()),
                'title' => 'Offer ' . uniqid(),
                'offer_type_id' => 2,
                'price' => 0,
                'discount' => 25,
                'shipping_price' => null,
                'statut' => 1,
                'started' => now()->subDay(),
                'expired' => now()->addDays(5),
                'account_id' => $accountId,
            ], $attrs));
        };

        // 1. DFP base-price offer (offer_type_id = 1) -> MUST be excluded
        $dfpOffer = $createOffer([
            'title' => 'DFP Base Price',
            'offer_type_id' => 1,
            'price' => 199,
            'discount' => 0,
            'shipping_price' => 0,
        ], $tenant['account']->id);
        $dfpOffer->products()->attach($product1Id, ['account_user_id' => $auId, 'statut' => 1]);

        // 2. Expired promotional offer -> MUST be excluded
        $expiredOffer = $createOffer([
            'title' => 'Expired Promo',
            'offer_type_id' => 2,
            'discount' => 50,
            'expired' => now()->subHour(),
        ], $tenant['account']->id);
        $expiredOffer->products()->attach($product1Id, ['account_user_id' => $auId, 'statut' => 1]);

        // 3. Foreign-tenant promotional offer -> MUST be excluded
        $foreignOffer = $createOffer([
            'title' => 'Foreign Tenant Promo',
            'offer_type_id' => 2,
            'discount' => 40,
        ], $tenantForeign['account']->id);

        // 4. Matching multi-dimension percent offer (product + city + brandSource + customer + subtotal >= 200) + free shipping + gift
        $matchingOffer = $createOffer([
            'title' => 'VIP 15% + Free Ship',
            'offer_type_id' => 3, // percent
            'price' => 200,       // subtotal threshold
            'discount' => 15,
            'shipping_price' => 0,
        ], $tenant['account']->id);
        $matchingOffer->products()->attach($product1Id, ['account_user_id' => $auId, 'statut' => 1]);
        $matchingOffer->cities()->attach($tenant['cityId'], ['account_user_id' => $auId, 'statut' => 1]);
        $matchingOffer->brandSources()->attach($tenant['brandSourceId'], ['account_user_id' => $auId, 'statut' => 1]);
        $matchingOffer->customers()->attach($customer->id, ['account_user_id' => $auId, 'statut' => 1]);
        // Gift item
        DB::table('offerables')->insert([
            'offer_id' => $matchingOffer->id,
            'offerable_type' => \App\Models\Product::class,
            'offerable_id' => $product2Id,
            'product_id' => $product2Id,
            'gift' => 1,
            'statut' => 1,
            'account_user_id' => $auId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 5. High-threshold fixed offer (requires subtotal >= 1000) -> excluded when subtotal=300, included when subtotal=1200
        $highThresholdOffer = $createOffer([
            'title' => 'Big Cart -100',
            'offer_type_id' => 2,
            'price' => 1000,
            'discount' => 100,
        ], $tenant['account']->id);

        // 6. RBAC: Confirmation agent (orders.view + orders.confirm, NO catalog.view) CAN query GET api/offers/eligible
        $confirmAgent = $this->createAccountUserWithPermissions(
            $tenant['account'],
            ['orders.view', 'orders.confirm'],
            'ConfirmOffer'
        );
        $this->actAsUser($confirmAgent['user']);

        $query = http_build_query([
            'product_ids' => (string) $product1Id,
            'city_id' => $tenant['cityId'],
            'brand_source_id' => $tenant['brandSourceId'],
            'customer_id' => $customer->id,
            'subtotal' => 300,
        ]);

        $resEligible = $this->getJson("/api/offers/eligible?{$query}")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $eligibleList = collect($resEligible->json('data'));
        $eligibleIds = $eligibleList->pluck('id')->all();

        $this->assertContains($matchingOffer->id, $eligibleIds);
        $this->assertNotContains($dfpOffer->id, $eligibleIds);
        $this->assertNotContains($expiredOffer->id, $eligibleIds);
        $this->assertNotContains($foreignOffer->id, $eligibleIds);
        $this->assertNotContains($highThresholdOffer->id, $eligibleIds);

        $matchedPayload = $eligibleList->firstWhere('id', $matchingOffer->id);
        $this->assertSame('percent', $matchedPayload['discount_mode']);
        $this->assertEquals(45.0, (float) $matchedPayload['computed_discount']); // 15% of 300
        $this->assertTrue($matchedPayload['free_shipping']);
        $this->assertNotNull($matchedPayload['offerable_id']);
        $this->assertContains($product1Id, $matchedPayload['matched_product_ids']);
        $this->assertCount(1, $matchedPayload['gifts']);

        // When subtotal rises to 1200, high-threshold fixed offer becomes eligible
        $resHigh = $this->getJson('/api/offers/eligible?' . http_build_query([
            'product_ids' => (string) $product1Id,
            'city_id' => $tenant['cityId'],
            'brand_source_id' => $tenant['brandSourceId'],
            'customer_id' => $customer->id,
            'subtotal' => 1200,
        ]))->assertOk();
        $this->assertContains($highThresholdOffer->id, collect($resHigh->json('data'))->pluck('id')->all());

        // RBAC: User with only payments.view (no orders.view/create/confirm or catalog.view) is denied (403)
        $paymentsOnly = $this->createAccountUserWithPermissions(
            $tenant['account'],
            ['payments.view'],
            'PaymentsOnly'
        );
        $this->actAsUser($paymentsOnly['user']);
        $this->getJson("/api/offers/eligible?{$query}")->assertStatus(403);

        // 7. Idempotent PUT api/orders/{id} attaching productsToUpdate.*.offers + edit() exposing applied_offer_ids
        $this->actAsUser($tenant['user']);
        $order = $this->makeOrder($tenant, $customer, ['order_status_id' => OrderStatus::PENDING]);
        $orderLine = $this->addLine($order, $auId, (int) $pva1->id, 300, 1, OrderStatus::PENDING);

        $auditCommentId = DB::table('comments')->where('id', 45)->whereNull('deleted_at')->value('id')
            ?? DB::table('comments')->where('statut', 2)->whereNull('deleted_at')->value('id')
            ?? $this->findConfirmCommentId();

        $updatePayload = [[
            'id' => $order->id,
            'discount' => 45,
            'carrier_price' => 0,
            'comment' => [
                'id' => $auditCommentId,
                'title' => 'Application offre VIP 15%',
            ],
            'productsToUpdate' => [[
                'id' => $orderLine->id,
                'quantity' => 1,
                'price' => 300,
                'offers' => [$matchingOffer->id],
            ]],
        ]];

        // First attach
        $this->putJson("/api/orders/{$order->id}", $updatePayload)
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $firstVariationId = $orderLine->fresh()->offerable_variation_id;
        $this->assertNotNull($firstVariationId, 'Offer must be attached to order_pva.offerable_variation_id');
        $variationsCountAfterFirst = DB::table('offerable_variations')->where('account_id', $tenant['account']->id)->count();

        // Second identical attach -> MUST be idempotent (no duplicate offerable_variations created, same link)
        $this->putJson("/api/orders/{$order->id}", $updatePayload)
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $this->assertSame($firstVariationId, $orderLine->fresh()->offerable_variation_id);
        $this->assertSame(
            $variationsCountAfterFirst,
            DB::table('offerable_variations')->where('account_id', $tenant['account']->id)->count(),
            'Re-applying the same offer must not create duplicate offerable_variations rows'
        );

        // edit() exposes applied_offer_ids at both orderInfo and line level
        $editRes = $this->getJson("/api/orders/{$order->id}/edit?orderInfo=1&products[active][search]=")
            ->assertOk();
        $this->assertSame([$matchingOffer->id], $editRes->json('data.orderInfo.applied_offer_ids'));
    }

    /**
     * Parse a UTF-8 CSV string (stripping BOM) into rows.
     *
     * @return array<int, array<int, string|null>>
     */
    private function parseCsv(string $csv): array
    {
        $clean = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $clean);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }
}

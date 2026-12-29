<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\City;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentType;
use App\Models\Paymentable;
use App\Models\Permission;
use App\Models\PermissionType;
use App\Models\Role;
use App\Models\RoleType;
use App\Models\Source;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccessMutationService;
use App\Services\AccessPermissionService;
use App\Services\PaymentLedgerService;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FinanceBatch3TeamRbacTest extends TestCase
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
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        AccountContext::flush();
        app(AccessPermissionService::class)->forgetRequestCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actAs(AccountUser $accountUser): void
    {
        AccountContext::flush();
        app(AccessPermissionService::class)->forgetRequestCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Passport::actingAs($accountUser->user, [], 'api');
        $this->withHeader('X-Account-Id', (string) $accountUser->account_id);
    }

    private function createTenant(string $label = 'A', bool $asAdmin = true): array
    {
        $suffix = $label . '-' . uniqid();

        $user = User::create([
            'firstname' => 'Fin3',
            'lastname' => $label,
            'name' => 'Fin3_' . $suffix,
            'email' => "fcw3-{$suffix}@example.test",
            'password' => bcrypt('password123'),
            'statut' => 1,
        ]);

        $account = Account::create([
            'code' => 'FCW3-' . substr(uniqid(), -6),
            'title' => 'FCW3 Account ' . $suffix,
            'name' => 'FCW3 Account ' . $suffix,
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
                ['statut' => 1, 'access_profile' => 'admin', 'auto_sync_permissions' => true]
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
            'code' => 'WHR-' . substr(uniqid(), -6),
            'title' => 'Root WH ' . $suffix,
            'account_id' => $account->id,
            'warehouse_id' => null,
            'warehouse_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $childWarehouseId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'WHC-' . substr(uniqid(), -6),
            'title' => 'Sub WH ' . $suffix,
            'account_id' => $account->id,
            'warehouse_id' => $rootWarehouseId,
            'warehouse_type_id' => 2,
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
        $roleTypeId = (int) (RoleType::value('id') ?? RoleType::create(['title' => 'Standard', 'statut' => 1])->id);
        $permissionTypeId = (int) (PermissionType::value('id') ?? PermissionType::create(['title' => 'General', 'statut' => 1])->id);
        $city = City::create(['title' => 'City-' . $suffix]);

        return [
            'account' => $account,
            'user' => $user,
            'accountUser' => $accountUser,
            'brandSourceId' => (int) $brandSource->id,
            'warehouseId' => $rootWarehouseId,
            'childWarehouseId' => $childWarehouseId,
            'supplier' => $supplier,
            'city' => $city,
            'paymentTypeId' => $paymentTypeId,
            'paymentMethodId' => $paymentMethodId,
            'roleTypeId' => $roleTypeId,
            'permissionTypeId' => $permissionTypeId,
        ];
    }

    private function createTeammate(array $tenant, string $label, ?string $roleName = null): AccountUser
    {
        $suffix = $label . '-' . uniqid();
        $user = User::create([
            'firstname' => 'Member',
            'lastname' => $label,
            'name' => 'Member_' . $suffix,
            'email' => "member-{$suffix}@example.test",
            'password' => bcrypt('password123'),
            'statut' => 1,
        ]);

        $au = AccountUser::create([
            'account_id' => $tenant['account']->id,
            'user_id' => $user->id,
            'statut' => 1,
        ]);

        if ($roleName !== null) {
            $role = Role::where('guard_name', 'api')
                ->where(fn ($q) => $q->where('name', $roleName)->orWhere('access_profile', $roleName))
                ->first();
            if (!$role) {
                $role = Role::create([
                    'name' => $roleName,
                    'guard_name' => 'api',
                    'statut' => 1,
                    'access_profile' => $roleName,
                    'auto_sync_permissions' => true,
                ]);
            }
            DB::table('model_has_roles')->updateOrInsert([
                'role_id' => $role->id,
                'model_type' => AccountUser::class,
                'model_id' => $au->id,
            ], []);
        }

        $au->setRelation('user', $user);

        return $au;
    }

    private function createCustomRole(array $tenant, string $name, array $permissionNames = []): Role
    {
        $role = Role::create([
            'name' => $name . '-' . substr(uniqid(), -5),
            'guard_name' => 'api',
            'statut' => 1,
            'role_type_id' => $tenant['roleTypeId'],
            'access_profile' => null,
            'auto_sync_permissions' => false,
            'template_key' => null,
        ]);

        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $role->id,
            'model_type' => Account::class,
            'model_id' => $tenant['account']->id,
        ], []);

        if ($permissionNames !== []) {
            $permIds = Permission::where('guard_name', 'api')->whereIn('name', $permissionNames)->pluck('id')->all();
            foreach ($permIds as $permId) {
                DB::table('role_has_permissions')->updateOrInsert([
                    'role_id' => $role->id,
                    'permission_id' => $permId,
                ], []);
            }
        }

        return $role;
    }

    // =========================================================================
    // F-CW-2: PAYMENT VOUCHER PDF
    // =========================================================================

    public function test_payment_voucher_pdf_streams_for_all_types_and_isolates_invalid_or_foreign_ids(): void
    {
        $tenantA = $this->createTenant('PdfA');
        $tenantB = $this->createTenant('PdfB');
        $agent = $this->createTeammate($tenantA, 'Agent', 'confirmation_agent');

        $this->actAs($tenantA['accountUser']);

        // 1. Payroll payment
        $payroll = Payment::create([
            'code' => 'PAY-PR-' . uniqid(),
            'description' => 'Salaire Décembre 2026',
            'payment_id' => null,
            'date_debut' => '2026-12-01',
            'date_end' => '2026-12-31',
            'account_user_id' => $agent->id,
            'statut' => PaymentLedgerService::STATUS_APPROVED,
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $agent->id,
            'event_type' => 'approved',
        ]);
        Paymentable::create([
            'account_user_id' => $agent->id,
            'paymentable_type' => AccountUser::class,
            'paymentable_id' => $agent->id,
            'payment_id' => $payroll->id,
            'amount' => 3500,
            'commission' => 3500,
            'statut' => 1,
            'line_type' => 'salary',
        ]);

        // Settle once to also create a child settlement ID
        $this->postJson("/api/payments/{$payroll->id}/settlements", [
            'payment_method_id' => $tenantA['paymentMethodId'],
            'settlement_amount' => 1500,
            'settlement_reference' => 'PDF-SET-' . uniqid(),
        ])->assertOk();
        $childSettlement = Payment::where('payment_id', $payroll->id)->where('payment_type', 'settlement')->firstOrFail();

        // 2. Order Commission payment with order code & negative clawback deduction
        $customer = Customer::create([
            'code' => 'CUST-' . uniqid(),
            'name' => 'Client PDF',
            'account_id' => $tenantA['account']->id,
            'statut' => 1,
        ]);
        $order = Order::create([
            'code' => 'ORD-PDF-' . substr(uniqid(), -5),
            'account_id' => $tenantA['account']->id,
            'customer_id' => $customer->id,
            'city_id' => $tenantA['city']->id,
            'brand_source_id' => $tenantA['brandSourceId'],
            'payment_type_id' => $tenantA['paymentTypeId'],
            'payment_method_id' => $tenantA['paymentMethodId'],
            'order_status_id' => OrderStatus::DELIVERED,
            'type' => 'sale',
        ]);
        $commissionPayment = Payment::create([
            'code' => 'PAY-COM-' . uniqid(),
            'description' => 'Commissions par commande',
            'payment_id' => null,
            'date_debut' => '2026-12-01',
            'date_end' => '2026-12-31',
            'account_user_id' => $agent->id,
            'statut' => PaymentLedgerService::STATUS_APPROVED,
            'payment_type' => 'payroll',
            'payee_type' => AccountUser::class,
            'payee_id' => $agent->id,
            'event_type' => 'created',
        ]);
        Paymentable::create([
            'account_user_id' => $agent->id,
            'paymentable_type' => Order::class,
            'paymentable_id' => $order->id,
            'payment_id' => $commissionPayment->id,
            'amount' => 10,
            'commission' => 10,
            'statut' => 1,
            'line_type' => 'commission',
        ]);
        Paymentable::create([
            'account_user_id' => $agent->id,
            'paymentable_type' => AccountUser::class,
            'paymentable_id' => $agent->id,
            'payment_id' => $commissionPayment->id,
            'amount' => 4,
            'commission' => -4,
            'statut' => 1,
            'line_type' => 'deduction',
        ]);

        // 3. Expense payment
        $expenseType = ExpenseType::create([
            'code' => 'ET-' . substr(uniqid(), -5),
            'title' => 'Loyer Bureau',
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);
        $expense = Expense::create([
            'code' => 'EXP-PDF-' . substr(uniqid(), -5),
            'description' => 'Loyer Décembre',
            'amount' => 4000,
            'date' => '2026-12-05',
            'expense_type_id' => $expenseType->id,
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);
        $expensePayment = Payment::create([
            'code' => 'PAY-EXP-' . uniqid(),
            'description' => 'Charge Loyer',
            'payment_id' => null,
            'date_debut' => '2026-12-05',
            'date_end' => '2026-12-05',
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => PaymentLedgerService::STATUS_APPROVED,
            'payment_type' => 'expense',
            'event_type' => 'created',
        ]);
        Paymentable::create([
            'account_user_id' => $tenantA['accountUser']->id,
            'paymentable_type' => Expense::class,
            'paymentable_id' => $expense->id,
            'payment_id' => $expensePayment->id,
            'amount' => 4000,
            'commission' => 4000,
            'statut' => 1,
            'line_type' => 'expense',
        ]);

        // 4. Supplier payment
        $supplierPayment = Payment::create([
            'code' => 'PAY-SUP-' . uniqid(),
            'description' => 'Règlement Fournisseur',
            'payment_id' => null,
            'date_debut' => '2026-12-01',
            'date_end' => '2026-12-15',
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => PaymentLedgerService::STATUS_APPROVED,
            'payment_type' => 'supplier',
            'payee_type' => Supplier::class,
            'payee_id' => $tenantA['supplier']->id,
            'event_type' => 'created',
        ]);
        Paymentable::create([
            'account_user_id' => $tenantA['accountUser']->id,
            'paymentable_type' => Supplier::class,
            'paymentable_id' => $tenantA['supplier']->id,
            'payment_id' => $supplierPayment->id,
            'amount' => 2500,
            'commission' => 2500,
            'statut' => 1,
            'line_type' => 'supplier',
        ]);

        foreach ([$payroll, $commissionPayment, $expensePayment, $supplierPayment] as $doc) {
            $resp = $this->get("/api/payments/{$doc->id}/print");
            $resp->assertOk();
            $this->assertStringContainsString('application/pdf', (string) $resp->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF-', (string) $resp->getContent());
        }

        // Negative / virtual ID -> 404
        $this->getJson('/api/payments/-5/print')->assertStatus(404)->assertJsonPath('statut', 0);
        // Non-numeric ID -> 404
        $this->getJson('/api/payments/not-an-id/print')->assertStatus(404)->assertJsonPath('statut', 0);
        // Child settlement ID -> 404
        $this->getJson("/api/payments/{$childSettlement->id}/print")->assertStatus(404)->assertJsonPath('statut', 0);

        // Cross-tenant isolation -> 404
        $this->actAs($tenantB['accountUser']);
        $this->getJson("/api/payments/{$payroll->id}/print")->assertStatus(404)->assertJsonPath('statut', 0);
    }

    // =========================================================================
    // F-CW-2: HISTORICAL EXPENSE LINKING & CARRY-OVER SAFEGUARD
    // =========================================================================

    public function test_historical_expense_link_is_idempotent_carries_over_legacy_balance_and_guards_reversal(): void
    {
        $tenantA = $this->createTenant('HistA');
        $tenantB = $this->createTenant('HistB');
        $this->actAs($tenantA['accountUser']);

        $expenseType = ExpenseType::create([
            'code' => 'ETH-' . substr(uniqid(), -5),
            'title' => 'Publicité Ads',
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);

        // Unpaid historical expense
        $unpaidExpense = Expense::create([
            'code' => 'EXP-UNP-' . substr(uniqid(), -5),
            'description' => 'Campagne Facebook',
            'amount' => 800,
            'date' => now()->toDateString(),
            'expense_type_id' => $expenseType->id,
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);

        // Partially paid historical expense with legacy Transaction (400 out of 1000)
        $partialExpense = Expense::create([
            'code' => 'EXP-PRT-' . substr(uniqid(), -5),
            'description' => 'Stock Emballage',
            'amount' => 1000,
            'date' => now()->toDateString(),
            'expense_type_id' => $expenseType->id,
            'account_user_id' => $tenantA['accountUser']->id,
            'statut' => 1,
        ]);

        Transaction::create([
            'code' => 'TRX-LEG-' . substr(uniqid(), -5),
            'title' => 'Legacy partial expense payment',
            'account_user_id' => $tenantA['accountUser']->id,
            'transaction_type' => Expense::class,
            'transaction_id' => $partialExpense->id,
            'amount' => 400,
            'direction' => 'out',
            'category' => 'expense',
            'transaction_type_id' => 2,
            'statut' => 1,
        ]);

        // GET /api/payments/workspace MUST remain strictly read-only (zero auto-created Payment rows)
        $paymentsBeforeGet = Payment::count();
        $workspaceResp = $this->getJson('/api/payments/workspace?payment_type=expense')->assertOk();
        $this->assertSame($paymentsBeforeGet, Payment::count(), 'GET workspace must never auto-create Payment rows.');
        $workspaceRows = collect($workspaceResp->json('data.payments.data'));
        $this->assertTrue($workspaceRows->contains(fn ($r) => (int) $r['id'] === -$unpaidExpense->id && !empty($r['read_only'])));

        // Link unpaid historical expense atomically + verify idempotency
        $link1 = $this->postJson("/api/payments/workspace/expenses/{$unpaidExpense->id}/link")
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.payment_type', 'expense')
            ->assertJsonPath('data.total_amount', 800)
            ->assertJsonPath('data.paid_amount', 0)
            ->assertJsonPath('data.remaining_amount', 800)
            ->json('data');

        $this->assertGreaterThan(0, (int) $link1['id']);
        $link2 = $this->postJson("/api/payments/workspace/expenses/{$unpaidExpense->id}/link")
            ->assertOk()
            ->json('data');
        $this->assertSame((int) $link1['id'], (int) $link2['id'], 'Repeat link must be idempotent.');
        $this->assertSame(
            1,
            Paymentable::where('paymentable_type', Expense::class)->where('paymentable_id', $unpaidExpense->id)->count()
        );

        // Link partially paid historical expense -> carries over 400 without creating duplicate Transaction rows
        $trxCountBeforeLink = Transaction::count();
        $linkedPartial = $this->postJson("/api/payments/workspace/expenses/{$partialExpense->id}/link")
            ->assertOk()
            ->assertJsonPath('data.total_amount', 1000)
            ->assertJsonPath('data.paid_amount', 400)
            ->assertJsonPath('data.remaining_amount', 600)
            ->assertJsonPath('data.statut', PaymentLedgerService::STATUS_PARTIAL)
            ->json('data');

        $this->assertSame($trxCountBeforeLink, Transaction::count(), 'Linking carry-over must not duplicate Transaction rows.');
        $this->assertCount(1, $linkedPartial['settlements']);
        $legacySettlement = $linkedPartial['settlements'][0];
        $this->assertTrue($legacySettlement['is_legacy_carryover']);
        $this->assertSame('LEGACY-EXPENSE-' . $partialExpense->id, $legacySettlement['reference']);

        // Reject reversing legacy carry-over with 422
        $this->postJson("/api/payments/{$linkedPartial['id']}/reverse", [
            'settlement_id' => $legacySettlement['id'],
            'description' => 'Try reversing legacy',
        ])->assertStatus(422);

        // Settle an additional 250 MAD -> paid = 650, remaining = 350, Transaction count +1
        $afterNewSettle = $this->postJson("/api/payments/{$linkedPartial['id']}/settlements", [
            'payment_method_id' => $tenantA['paymentMethodId'],
            'settlement_amount' => 250,
            'settlement_reference' => 'EXP-NEW-SET-' . uniqid(),
        ])
            ->assertOk()
            ->assertJsonPath('data.paid_amount', 650)
            ->assertJsonPath('data.remaining_amount', 350)
            ->assertJsonPath('data.statut', PaymentLedgerService::STATUS_PARTIAL)
            ->json('data');

        $this->assertSame($trxCountBeforeLink + 1, Transaction::count());
        $newSettlement = collect($afterNewSettle['settlements'])
            ->first(fn ($s) => empty($s['is_legacy_carryover']));
        $this->assertNotNull($newSettlement);

        // Reversing the NEW settlement succeeds and restores paid_amount=400, remaining_amount=600
        $this->postJson("/api/payments/{$linkedPartial['id']}/reverse", [
            'settlement_id' => $newSettlement['id'],
            'description' => 'Reverse new settlement',
        ])
            ->assertOk()
            ->assertJsonPath('data.paid_amount', 400)
            ->assertJsonPath('data.remaining_amount', 600)
            ->assertJsonPath('data.statut', PaymentLedgerService::STATUS_PARTIAL);

        // Negative ID -> 404
        $this->postJson('/api/payments/workspace/expenses/0/link')->assertStatus(404);

        // Cross-tenant isolation -> 404
        $this->actAs($tenantB['accountUser']);
        $this->postJson("/api/payments/workspace/expenses/{$unpaidExpense->id}/link")->assertStatus(404);
    }

    // =========================================================================
    // F-CW-3: AUDIT TRAIL, REDACTION, FILTERS & CSV EXPORT
    // =========================================================================

    public function test_access_audit_trail_enriches_redacts_filters_isolates_and_exports_safe_csv(): void
    {
        $tenantA = $this->createTenant('AuditA');
        $tenantB = $this->createTenant('AuditB');
        $targetUser = $this->createTeammate($tenantA, 'AuditTarget', 'cashier');

        $this->actAs($tenantA['accountUser']);

        // Trigger a real mutation (role create) and also insert a raw audit row containing secrets & CSV injection
        $this->postJson('/api/access-control/roles', [
            'name' => 'Audit Custom Role ' . uniqid(),
            'role_type_id' => $tenantA['roleTypeId'],
            'permission_ids' => [],
        ])->assertStatus(201);

        $oldDate = now()->subDays(10)->toDateTimeString();
        DB::table('access_audit_logs')->insert([
            [
                'account_id' => $tenantA['account']->id,
                'actor_account_user_id' => $tenantA['accountUser']->id,
                'action' => 'user.updated',
                'subject_type' => 'AccountUser',
                'subject_id' => $targetUser->id,
                'before' => json_encode([
                    'email' => 'old@example.test',
                    'password' => 'super-secret-old',
                    'api_token' => 'tok-123',
                    'nested' => ['client_secret' => 'sec-abc'],
                ]),
                'after' => json_encode([
                    'email' => 'new@example.test',
                    'password' => 'super-secret-new',
                    'api_token' => 'tok-456',
                    'nested' => ['client_secret' => 'sec-xyz'],
                ]),
                'reason' => '=cmd|\' /C calc\'!A0',
                'ip_address' => '127.0.0.1',
                'created_at' => now()->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
            ],
            [
                'account_id' => $tenantA['account']->id,
                'actor_account_user_id' => $tenantA['accountUser']->id,
                'action' => 'scope.updated',
                'subject_type' => 'AccountUser',
                'subject_id' => $targetUser->id,
                'before' => json_encode(['scope_type' => 'account']),
                'after' => json_encode(['scope_type' => 'self']),
                'reason' => 'Old scope change',
                'ip_address' => '127.0.0.1',
                'created_at' => $oldDate,
                'updated_at' => $oldDate,
            ],
            [
                'account_id' => $tenantB['account']->id,
                'actor_account_user_id' => $tenantB['accountUser']->id,
                'action' => 'user.updated',
                'subject_type' => 'AccountUser',
                'subject_id' => $tenantB['accountUser']->id,
                'before' => null,
                'after' => json_encode(['name' => 'Foreign']),
                'reason' => 'Foreign tenant secret',
                'ip_address' => '127.0.0.1',
                'created_at' => now()->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
            ],
        ]);

        // Index with filters + enrichment + redaction
        $index = $this->getJson('/api/access-control/audit?action=user.updated&actor_id=' . $tenantA['accountUser']->id . '&subject_type=AccountUser&per_page=10')
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->json('data');

        $this->assertSame(1, (int) $index['total']);
        $entry = $index['data'][0];
        $this->assertSame($tenantA['user']->email, $entry['actor']['email']);
        $this->assertNotEmpty($entry['actor']['name']);
        $this->assertStringContainsString($targetUser->user->email, (string) $entry['subject_label']);
        $this->assertSame('[REDACTED]', $entry['before']['password']);
        $this->assertSame('[REDACTED]', $entry['before']['api_token']);
        $this->assertSame('[REDACTED]', $entry['before']['nested']['client_secret']);
        $this->assertSame('[REDACTED]', $entry['after']['password']);
        $this->assertTrue(collect($entry['changes'])->contains(fn ($c) => $c['field'] === 'email' && $c['before'] === 'old@example.test' && $c['after'] === 'new@example.test'));

        // Date range filter excludes 10-day-old row when filtering today
        $today = now()->toDateString();
        $todayLogs = $this->getJson("/api/access-control/audit?start_date={$today}&end_date={$today}")
            ->assertOk()
            ->json('data.data');
        $this->assertFalse(collect($todayLogs)->contains(fn ($r) => ($r['reason'] ?? '') === 'Old scope change'));

        // Search filter
        $searched = $this->getJson('/api/access-control/audit?search=Old+scope+change')
            ->assertOk()
            ->json('data.data');
        $this->assertCount(1, $searched);
        $this->assertSame('scope.updated', $searched[0]['action']);

        // CSV Export: UTF-8 BOM, formula-injection escaping, redaction, tenant isolation
        $csvResp = $this->get('/api/access-control/audit/export?action=user.updated');
        $csvResp->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvResp->headers->get('Content-Type'));
        $csv = $csvResp->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'CSV must begin with UTF-8 BOM.');
        $this->assertStringContainsString("'=cmd|", $csv, 'Formula injection cell must be escaped.');
        $this->assertStringNotContainsString('super-secret-old', $csv);
        $this->assertStringNotContainsString('Foreign tenant secret', $csv);

        // Tenant B isolation check
        $this->actAs($tenantB['accountUser']);
        $bLogs = $this->getJson('/api/access-control/audit')->assertOk()->json('data.data');
        $this->assertFalse(collect($bLogs)->contains(fn ($r) => (int) $r['account_id'] === (int) $tenantA['account']->id));
    }

    // =========================================================================
    // F-CW-3: TIME-BOXED OVERRIDES & WAREHOUSE SCOPES
    // =========================================================================

    public function test_overrides_enforce_time_windows_and_warehouse_scopes_validate_root_account_warehouses(): void
    {
        $tenantA = $this->createTenant('OvA');
        $tenantB = $this->createTenant('OvB');
        $cashier = $this->createTeammate($tenantA, 'Cashier', 'cashier');

        $this->actAs($tenantA['accountUser']);

        $perm = Permission::where('guard_name', 'api')->where('name', 'reports.view')->firstOrFail();
        $accessService = app(AccessPermissionService::class);

        // Cashier does not have reports.view initially
        $this->assertFalse($accessService->can($cashier->fresh(), 'reports.view'));

        // 1. Reject ends_at < starts_at with 422
        $this->postJson("/api/access-control/users/{$cashier->id}/overrides", [
            'permission_id' => $perm->id,
            'effect' => 'allow',
            'reason' => 'Invalid window',
            'starts_at' => now()->addHours(4)->toIso8601String(),
            'ends_at' => now()->addHours(1)->toIso8601String(),
        ])->assertStatus(422);

        // 2. Future starts_at -> NOT active yet
        $this->postJson("/api/access-control/users/{$cashier->id}/overrides", [
            'permission_id' => $perm->id,
            'effect' => 'allow',
            'reason' => 'Scheduled access',
            'starts_at' => now()->addHours(2)->toIso8601String(),
            'ends_at' => now()->addHours(6)->toIso8601String(),
        ])->assertOk();
        $accessService->forgetRequestCache();
        $this->assertFalse($accessService->can($cashier->fresh(), 'reports.view'));

        // 3. Past ends_at -> expired, NOT active
        $this->postJson("/api/access-control/users/{$cashier->id}/overrides", [
            'permission_id' => $perm->id,
            'effect' => 'allow',
            'reason' => 'Expired access',
            'starts_at' => now()->subHours(5)->toIso8601String(),
            'ends_at' => now()->subHours(1)->toIso8601String(),
        ])->assertOk();
        $accessService->forgetRequestCache();
        $this->assertFalse($accessService->can($cashier->fresh(), 'reports.view'));

        // 4. Active window -> ENFORCED
        $this->postJson("/api/access-control/users/{$cashier->id}/overrides", [
            'permission_id' => $perm->id,
            'effect' => 'allow',
            'reason' => 'Active window',
            'starts_at' => now()->subHour()->toIso8601String(),
            'ends_at' => now()->addHour()->toIso8601String(),
        ])->assertOk();
        $accessService->forgetRequestCache();
        $this->assertTrue($accessService->can($cashier->fresh(), 'reports.view'));

        // Verify before/after audit diff was recorded for override update
        $overrideAudit = DB::table('access_audit_logs')
            ->where('account_id', $tenantA['account']->id)
            ->where('action', 'permission.override.updated')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($overrideAudit);
        $this->assertNotNull($overrideAudit->before);
        $this->assertNotNull($overrideAudit->after);
        $this->assertSame('Expired access', json_decode((string) $overrideAudit->before, true)['reason']);
        $this->assertSame('Active window', json_decode((string) $overrideAudit->after, true)['reason']);

        // 5. Expiry-only ends_at (starts_at null/omitted) -> accepted & enforced
        $this->postJson("/api/access-control/users/{$cashier->id}/overrides", [
            'permission_id' => $perm->id,
            'effect' => 'allow',
            'reason' => 'Expiry only',
            'starts_at' => null,
            'ends_at' => now()->addHours(3)->toIso8601String(),
        ])->assertOk();
        $accessService->forgetRequestCache();
        $this->assertTrue($accessService->can($cashier->fresh(), 'reports.view'));

        // 6. GET /api/access-control returns account active root warehouses only
        $acIndex = $this->getJson('/api/access-control')->assertOk()->json('data');
        $warehouseIds = collect($acIndex['warehouses'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains($tenantA['warehouseId'], $warehouseIds);
        $this->assertNotContains($tenantA['childWarehouseId'], $warehouseIds);
        $this->assertNotContains($tenantB['warehouseId'], $warehouseIds);

        // 7. PUT /api/access-control/users/{id}/scope accepts active root warehouses
        $this->putJson("/api/access-control/users/{$cashier->id}/scope", [
            'module' => 'inventory',
            'scope_type' => 'warehouses',
            'scope_value' => [$tenantA['warehouseId']],
        ])->assertOk();

        // Rejects non-root warehouse (422)
        $this->putJson("/api/access-control/users/{$cashier->id}/scope", [
            'module' => 'inventory',
            'scope_type' => 'warehouses',
            'scope_value' => [$tenantA['childWarehouseId']],
        ])->assertStatus(422);

        // Rejects foreign-tenant warehouse (422)
        $this->putJson("/api/access-control/users/{$cashier->id}/scope", [
            'module' => 'inventory',
            'scope_type' => 'warehouses',
            'scope_value' => [$tenantB['warehouseId']],
        ])->assertStatus(422);

        // Rejects invalid/non-positive warehouse ID (422)
        $this->putJson("/api/access-control/users/{$cashier->id}/scope", [
            'module' => 'inventory',
            'scope_type' => 'warehouses',
            'scope_value' => [-10],
        ])->assertStatus(422);
    }

    // =========================================================================
    // F-CW-7: UNIFIED RBAC MUTATIONS & ANTI-LOCKOUT SAFEGUARD #4
    // =========================================================================

    public function test_role_and_permission_controllers_enforce_unified_rbac_audit_and_guards(): void
    {
        $tenantA = $this->createTenant('RbacA');
        $tenantB = $this->createTenant('RbacB');
        $this->actAs($tenantA['accountUser']);

        // --- RoleController ---
        $versionBefore = (int) $tenantA['accountUser']->fresh()->access_version;

        // Reserved admin name blocked (422)
        $this->postJson('/api/roles', [[
            'name' => 'super-admin',
            'role_type_id' => $tenantA['roleTypeId'],
        ]])->assertStatus(422);

        // Reserved admin profile blocked (422)
        $this->postJson('/api/roles', [[
            'name' => 'Fake Boss ' . uniqid(),
            'access_profile' => 'admin',
            'role_type_id' => $tenantA['roleTypeId'],
        ]])->assertStatus(422);

        // Valid custom role creation bumps access_version and writes audit log
        $roleName = 'Auditor ' . substr(uniqid(), -5);
        $createdRole = $this->postJson('/api/roles', [[
            'name' => $roleName,
            'role_type_id' => $tenantA['roleTypeId'],
        ]])->assertOk()->assertJsonPath('statut', 1)->json('data.0');

        $this->assertGreaterThan($versionBefore, (int) $tenantA['accountUser']->fresh()->access_version);
        $this->assertTrue(DB::table('access_audit_logs')
            ->where('account_id', $tenantA['account']->id)
            ->where('action', 'role.created')
            ->where('subject_id', $createdRole['id'])
            ->exists());

        // Update custom role writes audit log
        $this->putJson("/api/roles/{$createdRole['id']}", [[
            'id' => $createdRole['id'],
            'name' => $roleName . ' v2',
            'role_type_id' => $tenantA['roleTypeId'],
        ]])->assertOk()->assertJsonPath('statut', 1);
        $this->assertTrue(DB::table('access_audit_logs')
            ->where('account_id', $tenantA['account']->id)
            ->where('action', 'role.updated')
            ->where('subject_id', $createdRole['id'])
            ->exists());

        // Delete template role -> 422
        $templateRole = Role::where('guard_name', 'api')->whereNotNull('template_key')->firstOrFail();
        $this->deleteJson("/api/roles/{$templateRole->id}")->assertStatus(422);

        // Delete foreign role -> 404
        $foreignRole = $this->createCustomRole($tenantB, 'ForeignRole');
        $this->deleteJson("/api/roles/{$foreignRole->id}")->assertStatus(404);

        // Delete own custom role -> 200 + audit
        $this->deleteJson("/api/roles/{$createdRole['id']}")->assertOk()->assertJsonPath('statut', 1);
        $this->assertTrue(DB::table('access_audit_logs')
            ->where('account_id', $tenantA['account']->id)
            ->where('action', 'role.deleted')
            ->where('subject_id', $createdRole['id'])
            ->exists());

        // --- PermissionController ---
        $versionBeforePerm = (int) $tenantA['accountUser']->fresh()->access_version;
        $customPermName = 'custom.action.' . substr(uniqid(), -5);

        $permCreated = $this->postJson('/api/permissions', [[
            'name' => $customPermName,
            'permission_type_id' => $tenantA['permissionTypeId'],
        ]])->assertOk()->assertJsonPath('statut', 1)->json('data.0');

        $this->assertGreaterThan($versionBeforePerm, (int) $tenantA['accountUser']->fresh()->access_version);
        $this->assertTrue(DB::table('access_audit_logs')
            ->where('account_id', $tenantA['account']->id)
            ->where('action', 'permission.created')
            ->where('subject_id', $permCreated['id'])
            ->exists());

        // Built-in catalog permission deletion -> 422
        $catalogPerm = Permission::where('guard_name', 'api')->where('name', 'orders.view')->firstOrFail();
        $this->deleteJson("/api/permissions/{$catalogPerm->id}")->assertStatus(422);

        // Missing permission deletion -> 404
        $this->deleteJson('/api/permissions/99999999')->assertStatus(404);

        // Custom permission deletion -> 200 with exact 'data' key (no trailing space) + audit
        $delPermResp = $this->deleteJson("/api/permissions/{$permCreated['id']}")->assertOk();
        $delPermJson = $delPermResp->json();
        $this->assertArrayHasKey('data', $delPermJson);
        $this->assertArrayNotHasKey('data ', $delPermJson);
        $this->assertTrue(DB::table('access_audit_logs')
            ->where('account_id', $tenantA['account']->id)
            ->where('action', 'permission.deleted')
            ->where('subject_id', $permCreated['id'])
            ->exists());
    }

    public function test_anti_lockout_and_admin_protection_safeguard_4(): void
    {
        $tenantA = $this->createTenant('LockA');
        $tenantB = $this->createTenant('LockB');
        $manager = $this->createTeammate($tenantA, 'Mgr', 'manager');
        $cashier = $this->createTeammate($tenantA, 'Cash', 'cashier');

        $adminAu = $tenantA['accountUser'];

        // 1. Admin cannot self-deactivate via UserController::destroy (422)
        $this->actAs($adminAu);
        $this->deleteJson("/api/users/{$adminAu->id}")->assertStatus(422);

        // 2. Admin cannot self-deactivate via UserController::update (422)
        $this->putJson("/api/users/{$adminAu->id}", [[
            'id' => $adminAu->id,
            'statut' => 0,
        ]])->assertStatus(422);

        // 3. Admin cannot self-deactivate via AccessControlController::updateUser (422)
        $this->putJson("/api/access-control/users/{$adminAu->id}", [
            'name' => $adminAu->user->name,
            'firstname' => $adminAu->user->firstname,
            'lastname' => $adminAu->user->lastname,
            'email' => $adminAu->user->email,
            'statut' => 0,
        ])->assertStatus(422);

        // 4. Non-admin manager (with users.manage & permissions.manage) cannot modify/deactivate an admin (403)
        $this->actAs($manager);
        $this->deleteJson("/api/users/{$adminAu->id}")->assertStatus(403);
        $this->putJson("/api/users/{$adminAu->id}", [[
            'id' => $adminAu->id,
            'firstname' => 'Hacked',
        ]])->assertStatus(403);
        $this->putJson("/api/access-control/users/{$adminAu->id}", [
            'name' => $adminAu->user->name,
            'firstname' => 'Hacked',
            'lastname' => $adminAu->user->lastname,
            'email' => $adminAu->user->email,
            'statut' => 1,
            'role_ids' => [],
        ])->assertStatus(403);

        $perm = Permission::where('guard_name', 'api')->where('name', 'orders.view')->firstOrFail();
        $this->postJson("/api/access-control/users/{$adminAu->id}/overrides", [
            'permission_id' => $perm->id,
            'effect' => 'deny',
            'reason' => 'Attempt deny admin',
        ])->assertStatus(403);

        $this->putJson("/api/access-control/users/{$adminAu->id}/scope", [
            'module' => 'orders',
            'scope_type' => 'self',
            'scope_value' => [],
        ])->assertStatus(403);

        // 5. Foreign user access -> 404
        $this->deleteJson("/api/users/{$tenantB['accountUser']->id}")->assertStatus(404);
        $this->putJson("/api/users/{$tenantB['accountUser']->id}", [[
            'id' => $tenantB['accountUser']->id,
            'firstname' => 'ForeignHack',
        ]])->assertStatus(404);

        // 6. Last active admin protection: even if a second admin exists and gets deactivated first,
        // the remaining sole active admin cannot have their admin role stripped or be deactivated
        $admin2 = $this->createTeammate($tenantA, 'Admin2', 'admin');
        $this->actAs($adminAu);

        // Deactivating admin2 succeeds because adminAu remains active
        $admin2VersionBefore = (int) $admin2->fresh()->access_version;
        $this->deleteJson("/api/users/{$admin2->id}")->assertOk()->assertJsonPath('statut', 1);
        $this->assertSame(0, (int) $admin2->fresh()->statut);
        $this->assertGreaterThan($admin2VersionBefore, (int) $admin2->fresh()->access_version);
        $this->assertTrue(DB::table('access_audit_logs')
            ->where('account_id', $tenantA['account']->id)
            ->where('action', 'user.deactivated')
            ->where('subject_id', $admin2->id)
            ->exists());

        // Re-activate admin2, then test stripping admin role from sole active admin via AccessMutationService
        $admin2->update(['statut' => 1]);
        $adminRoleId = (int) Role::where('guard_name', 'api')->where('name', 'admin')->value('id');

        // Admin1 strips admin role from admin2 (succeeds because admin1 is still active admin)
        $this->putJson("/api/users/{$admin2->id}", [[
            'id' => $admin2->id,
            'rolesToInactive' => [$adminRoleId],
        ]])->assertOk();

        // Now admin1 is the SOLE active admin. Attempting to strip admin role from admin1 -> 422!
        $this->putJson("/api/users/{$adminAu->id}", [[
            'id' => $adminAu->id,
            'rolesToInactive' => [$adminRoleId],
        ]])->assertStatus(422);

        // Normal deactivation of a non-admin cashier succeeds and writes audit log
        $this->deleteJson("/api/users/{$cashier->id}")->assertOk();
        $this->assertSame(0, (int) $cashier->fresh()->statut);
    }

    // =========================================================================
    // F-CW-7: ADMIN SECURITY HEALTH ENDPOINT
    // =========================================================================

    public function test_security_health_endpoint_returns_coverage_and_drift_for_admin_and_403_for_non_admins(): void
    {
        $tenantA = $this->createTenant('HealthA');
        $manager = $this->createTeammate($tenantA, 'HealthMgr', 'manager');
        $accountant = $this->createTeammate($tenantA, 'HealthAcc', 'accountant');

        // Admin -> 200 with full route coverage & defaults drift
        $this->actAs($tenantA['accountUser']);
        $health = $this->getJson('/api/access-control/health')
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->json('data');

        $this->assertContains($health['status'], ['healthy', 'warning', 'critical']);
        $this->assertNotEmpty($health['checked_at']);
        $this->assertSame(0, (int) $health['route_coverage']['unclassified_count']);
        $this->assertSame('deny', $health['route_coverage']['route_fallback']);
        $this->assertGreaterThan(0, (int) $health['route_coverage']['total_authenticated_routes']);
        $this->assertSame(
            (int) $health['route_coverage']['total_authenticated_routes'],
            (int) $health['route_coverage']['protected_routes']
        );
        $this->assertArrayHasKey('missing_templates', $health['defaults_drift']);
        $this->assertArrayHasKey('roles_with_missing_permissions', $health['defaults_drift']);
        $this->assertArrayHasKey('missing_permission_pairs', $health['defaults_drift']);

        // Manager (has roles.manage, NOT admin) -> 403
        $this->actAs($manager);
        $this->getJson('/api/access-control/health')->assertStatus(403);

        // Accountant (not admin, no roles.manage) -> 403
        $this->actAs($accountant);
        $this->getJson('/api/access-control/health')->assertStatus(403);
    }
}

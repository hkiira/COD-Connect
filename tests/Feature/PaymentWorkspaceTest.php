<?php

namespace Tests\Feature;

use App\Models\{AccountCompensation, AccountUser, Compensation, ExpenseType, Payment, PaymentMethod, Role, Supplier, Transaction};
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PaymentWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private AccountUser $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = AccountUser::with('user')->whereHas('user')->where('statut', 1)->firstOrFail();
        $this->actor->assignRole(Role::where('guard_name', 'api')->where('access_profile', 'accountant')->firstOrFail());
        Passport::actingAs($this->actor->user, [], 'api');
        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';
        AccountContext::flush();
    }

    private function draft(): int
    {
        return $this->postJson('/api/payments/workspace/prepare', [
            'user_ids' => [$this->actor->id], 'date_debut' => '2026-12-01', 'date_end' => '2026-12-31',
            'batch_code' => 'TEST-' . uniqid(), 'include_salary' => true, 'salary_amount' => 100,
            'include_commissions' => false, 'bonus' => 20, 'deduction' => 5,
        ])->assertOk()->assertJsonPath('data.0.total_amount', 115)->json('data.0.id');
    }

    public function test_workspace_contains_documents_rules_and_account_options(): void
    {
        $this->getJson('/api/payments/workspace')->assertOk()->assertJsonStructure([
            'data' => ['summary' => ['remaining', 'paid', 'draft_count'], 'payments' => ['data', 'total'],
                'rules', 'options' => ['users', 'suppliers', 'carriers', 'payment_methods', 'expense_types'], 'unallocated_lines'],
        ]);
    }

    public function test_historical_charges_remain_visible_without_replacement_records(): void
    {
        $count = Payment::count();
        $rows = $this->getJson('/api/payments/workspace?payment_type=expense&per_page=100')->assertOk()->json('data.payments.data');
        $expenses = \App\Models\Expense::whereIn('account_user_id', AccountUser::where('account_id', $this->actor->account_id)->pluck('id'))->get();
        foreach ($expenses as $expense) {
            $root = \App\Models\Paymentable::where('paymentable_type', \App\Models\Expense::class)->where('paymentable_id', $expense->id)->whereNotNull('payment_id')->value('payment_id');
            $this->assertTrue(collect($rows)->contains('id', $root ?: -$expense->id), 'Each charge appears in the central workspace.');
        }
        $this->assertSame($count, Payment::count());
    }

    public function test_preparation_validation_and_batch_payment_are_idempotent(): void
    {
        $id = $this->draft();
        $this->postJson('/api/payments/workspace/bulk', ['action' => 'approve', 'payment_ids' => [$id]])->assertOk();
        $request = ['action' => 'settle', 'payment_ids' => [$id], 'payment_method_id' => PaymentMethod::value('id'), 'reference' => 'TEST-' . uniqid()];
        $this->postJson('/api/payments/workspace/bulk', $request)->assertOk()->assertJsonPath('data.0.remaining_amount', 0);
        $this->postJson('/api/payments/workspace/bulk', $request)->assertOk();
        $settlement = Payment::where('payment_id', $id)->where('payment_type', 'settlement')->sole();
        $this->assertSame(1, Transaction::where('transaction_type', Payment::class)->where('transaction_id', $settlement->id)->count());
        $this->postJson("/api/payments/{$id}/lines", ['line_type' => 'bonus', 'line_amount' => 1])->assertStatus(422);
    }

    public function test_partial_settlement_reversal_and_history_stay_in_sync(): void
    {
        $id = $this->draft();
        $this->postJson("/api/payments/{$id}/approve")->assertOk();
        $this->postJson("/api/payments/{$id}/settlements", [
            'payment_method_id' => PaymentMethod::value('id'), 'settlement_reference' => 'TEST-' . uniqid(), 'settlement_amount' => 40,
        ])->assertOk()->assertJsonPath('data.statut', 3)->assertJsonPath('data.remaining_amount', 75);
        $settlementId = Payment::where('payment_id', $id)->where('payment_type', 'settlement')->value('id');
        $this->postJson("/api/payments/{$id}/reverse", ['settlement_id' => $settlementId, 'description' => 'Correction test'])
            ->assertOk()->assertJsonPath('data.paid_amount', 0)->assertJsonPath('data.statut', 1);
        $this->getJson("/api/payments/{$id}/history")->assertOk();
    }

    public function test_invalid_batch_is_atomic_and_draft_cannot_be_paid(): void
    {
        $id = $this->draft();
        $this->postJson("/api/payments/{$id}/settlements", [
            'payment_method_id' => PaymentMethod::value('id'), 'settlement_reference' => 'TEST-' . uniqid(), 'settlement_amount' => 40,
        ])->assertStatus(422);
        $this->postJson('/api/payments/workspace/bulk', ['action' => 'approve', 'payment_ids' => [$id, 999999999]])->assertStatus(422);
        $this->assertSame(0, (int) Payment::find($id)->statut);
    }

    public function test_rules_are_saved_in_existing_tables_and_scoped(): void
    {
        $compensation = Compensation::whereHas('compensationType', fn ($q) => $q->where('code', 'SAL'))->firstOrFail();
        $rule = $this->postJson('/api/payments/workspace/rules', [
            'title' => 'Test salaire central', 'compensation_id' => $compensation->id, 'amount' => 2500,
            'effective_date' => '2026-01-01', 'user_ids' => [$this->actor->id], 'statut' => 1,
        ])->assertOk()->json('data.id');
        $this->assertTrue(AccountCompensation::whereKey($rule)->where('account_user_id', $this->actor->id)->exists());
        $this->assertSame(2, DB::table('compensationables')->where('account_compensation_id', $rule)->count());
        $this->putJson('/api/payments/workspace/rules/999999999', [
            'title' => 'Invalid', 'compensation_id' => $compensation->id, 'amount' => 1, 'effective_date' => '2026-01-01', 'statut' => 1,
        ])->assertNotFound();
    }

    public function test_legacy_posted_movements_are_included_once_in_remaining_balance(): void
    {
        $id = $this->draft();
        Transaction::create([
            'code' => 'TEST-' . uniqid(), 'account_user_id' => $this->actor->id, 'transaction_type' => Payment::class,
            'transaction_id' => $id, 'amount' => 115, 'direction' => 'out', 'category' => 'payment', 'transaction_type_id' => 2, 'statut' => 1,
        ]);
        Transaction::create([
            'code' => 'TEST-' . uniqid(), 'account_user_id' => $this->actor->id, 'transaction_type' => Payment::class,
            'transaction_id' => $id, 'amount' => 115, 'direction' => 'out', 'category' => 'legacy_duplicate', 'transaction_type_id' => 2, 'statut' => 0,
        ]);
        $this->getJson("/api/payments/{$id}")->assertOk()->assertJsonPath('data.paid_amount', 115)->assertJsonPath('data.remaining_amount', 0)->assertJsonPath('data.statut', 2);
    }

    public function test_manual_supplier_payment_uses_the_json_composer_contract(): void
    {
        $supplier = Supplier::where('account_id', $this->actor->account_id)->first();
        if (!$supplier) $this->markTestSkipped('Requires an existing supplier.');
        $response = $this->postJson('/api/payments', [
            'payment_type' => 'supplier', 'payee_type' => 'Supplier', 'payee_id' => $supplier->id,
            'description' => 'Test paiement central', 'date_debut' => '2026-12-01', 'date_end' => '2026-12-31', 'statut' => 1,
            'lines' => [['line_type' => 'supplier', 'line_amount' => 70]],
        ])->assertOk()->assertJsonPath('data.0.total_amount', 70)->assertJsonPath('data.0.statut', 1);
        $this->assertSame($supplier->id, $response->json('data.0.payee_id'));
    }

    public function test_expense_can_be_prepared_and_paid_from_the_workspace(): void
    {
        $type = ExpenseType::whereIn('account_user_id', AccountUser::where('account_id', $this->actor->account_id)->pluck('id'))->first();
        if (!$type) $this->markTestSkipped('Requires an expense type.');
        $this->postJson('/api/expenses', [
            'amount' => 75, 'expense_type_id' => $type->id, 'description' => 'Test charge centralisée', 'date' => '2026-12-13',
            'paid_now' => true, 'payment_method_id' => PaymentMethod::value('id'), 'settlement_reference' => 'EXP-TEST-' . uniqid(),
        ])->assertOk()->assertJsonPath('data.0.payment.remaining_amount', 0)->assertJsonPath('data.0.payment.statut', 2);
    }

    public function test_standalone_commission_does_not_add_an_implicit_salary(): void
    {
        $this->postJson('/api/payments', [
            'payment_type' => 'payroll', 'payee_type' => 'AccountUser', 'payee_id' => $this->actor->id,
            'description' => 'Commission directe', 'date_debut' => '2026-12-14', 'date_end' => '2026-12-14',
            'statut' => 1, 'include_salary' => false, 'lines' => [['line_type' => 'commission', 'line_amount' => 150]],
        ])->assertOk()->assertJsonPath('data.0.total_amount', 150)->assertJsonCount(1, 'data.0.paymentables')
            ->assertJsonPath('data.0.paymentables.0.line_type', 'commission');
    }
}

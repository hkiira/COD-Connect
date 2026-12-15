<?php

namespace Tests\Feature;

use App\Models\{Account, AccountUser, AccountUserOrderStatus, Order, OrderComment, Payment, Paymentable, PaymentMethod, Role, Transaction};
use App\Services\PaymentLedgerService;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus as S;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class OrderCommissionTest extends TestCase
{
    use DatabaseTransactions;

    private AccountUser $actor;
    private AccountUser $agent;
    private const PREVIEW = '/api/payments/workspace/order-commissions/preview';
    private const CREATE = '/api/payments/workspace/order-commissions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = AccountUser::with('user')->whereHas('user')->where('statut', 1)->firstOrFail();
        $this->agent = AccountUser::where('account_id', $this->actor->account_id)->where('id', '!=', $this->actor->id)->firstOrFail();
        $this->actor->assignRole(Role::where('guard_name', 'api')->where('access_profile', 'accountant')->firstOrFail());
        Passport::actingAs($this->actor->user, [], 'api');
        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';
        AccountContext::flush();
    }

    private function criteria(array $overrides = []): array
    {
        return $overrides + ['agent_id' => $this->agent->id, 'basis' => 'delivered', 'rate' => 8,
            'date_debut' => '2032-01-10', 'date_end' => '2032-01-12'];
    }

    private function event(int $orderId, int $status, int $agentId, string $date, bool $legacy = false): int
    {
        $date = Carbon::parse($date, 'Africa/Casablanca')->setTimezone(config('app.timezone'))->toDateTimeString();
        return DB::table($legacy ? 'account_user_order_status' : 'order_comment')->insertGetId([
            'order_id' => $orderId, 'order_status_id' => $status, 'account_user_id' => $agentId,
            'created_at' => $date, 'updated_at' => $date,
        ]);
    }

    private function order(int $status = S::DELIVERED, ?string $delivered = '2032-01-11 12:00:00', bool $legacy = false, ?int $confirmer = null): int
    {
        $row = (array) DB::table('orders')->where('account_id', $this->actor->account_id)->first();
        unset($row['id']);
        $row = array_replace($row, ['code' => 'TEST-COM-' . uniqid(), 'order_status_id' => $status,
            'account_id' => $this->actor->account_id, 'type' => 'sale', 'deleted_at' => null, 'order_id' => null,
            'created_at' => '2031-12-01 00:00:00', 'updated_at' => '2032-01-13 00:00:00', 'shipping_code' => null,
            'assigned_to' => $this->actor->id]);
        $id = DB::table('orders')->insertGetId($row);
        $this->event($id, S::CONFIRMED, $confirmer ?? $this->agent->id, '2031-12-20 10:00:00', $legacy);
        if ($delivered) $this->event($id, S::DELIVERED, $this->actor->id, $delivered, $legacy);
        return $id;
    }

    private function preview(array $overrides = []): array
    {
        return $this->postJson(self::PREVIEW, $this->criteria($overrides))->assertOk()->json('data');
    }

    private function create(array $preview, ?string $reference = null, array $overrides = [])
    {
        return $this->postJson(self::CREATE, $overrides + $this->criteria() + [
            'preview_hash' => $preview['preview_hash'], 'reference' => $reference ?? 'TEST-' . uniqid(),
        ]);
    }

    public function test_eighty_delivered_orders_at_eight_dh_are_traceable_and_settle_once(): void
    {
        for ($i = 0; $i < 80; $i++) $this->order($i % 2 ? S::PAID : S::DELIVERED);
        $before = [Payment::count(), Paymentable::count(), Transaction::count()];
        $preview = $this->preview();
        $this->assertSame(80, $preview['count']);
        $this->assertEquals(640, $preview['total']);
        $this->assertSame($before, [Payment::count(), Paymentable::count(), Transaction::count()], 'Preview never writes.');
        $reference = 'TEST-' . uniqid();
        $created = $this->create($preview, $reference)->assertOk()->assertJsonPath('data.total_amount', 640)
            ->assertJsonPath('data.statut', 1)->assertJsonPath('data.payee_id', $this->agent->id)
            ->assertJsonCount(80, 'data.paymentables')->assertJsonPath('data.commission_calculation.rate', '8.00')->json('data');
        $this->assertNotEmpty($created['paymentables'][0]['order']['code']);
        $history = $this->getJson('/api/payments/' . $created['id'] . '/history')->assertOk()->json('data');
        $this->assertTrue(collect($history)->contains(fn ($event) => str_starts_with($event['description'] ?? '', 'Commission par commande livrée')));
        $this->assertFalse(str_contains(json_encode($history), $preview['preview_hash']), 'Technical calculation snapshots are displayed as readable history.');
        $this->assertSame(80, Paymentable::where('payment_id', $created['id'])->where('account_user_id', $this->agent->id)->count());
        $this->assertSame($before[2], Transaction::count(), 'Preparation is not a money movement.');
        $this->postJson('/api/payments', [
            'payment_type' => 'payroll', 'payee_type' => AccountUser::class, 'payee_id' => $this->agent->id, 'include_salary' => false,
            'date_debut' => '2032-01-10', 'date_end' => '2032-01-12',
            'lines' => [['line_type' => 'commission', 'paymentable_type' => Order::class, 'paymentable_id' => $preview['orders'][0]['id'], 'line_amount' => 8]],
        ])->assertStatus(422);
        $this->create($preview, $reference)->assertOk()->assertJsonPath('data.id', $created['id']);
        $this->assertSame(0, $this->preview()['count']);
        $settlement = ['payment_method_id' => PaymentMethod::value('id'), 'settlement_amount' => 640, 'settlement_reference' => 'TEST-' . uniqid()];
        $this->postJson('/api/payments/' . $created['id'] . '/settlements', $settlement)->assertOk()->assertJsonPath('data.remaining_amount', 0);
        $this->postJson('/api/payments/' . $created['id'] . '/settlements', $settlement)->assertOk();
        $this->assertSame($before[2] + 1, Transaction::count());
        $this->assertSame(0, $this->preview()['count']);
    }

    public function test_attribution_dates_current_status_and_unique_order_are_respected(): void
    {
        $eligible = $this->order();
        $this->event($eligible, S::CONFIRMED, $this->actor->id, '2032-01-10 09:00:00');
        $this->event($eligible, S::DELIVERED, $this->actor->id, '2032-01-12 10:00:00');
        $this->event($eligible, S::DELIVERED, $this->actor->id, '2032-01-11 12:00:00', true);
        $this->order(S::PAID, '2032-01-10 00:00:00');
        $this->order(S::DELIVERED, '2032-01-12 23:59:59');
        $this->order(S::DELIVERED, '2032-01-09 23:59:59');
        $this->order(S::DELIVERED, '2032-01-13 00:00:00');
        $earlierDelivery = $this->order(S::DELIVERED, '2032-01-09 12:00:00');
        $this->event($earlierDelivery, S::DELIVERED, $this->actor->id, '2032-01-11 12:00:00');
        $this->order(S::RETURNED);
        $this->order(S::CANCELLED);
        $this->order(S::PAID, null);
        $this->order(S::DELIVERED, '2032-01-11 12:00:00', false, $this->actor->id);
        $excludedReturn = $this->order();
        DB::table('orders')->where('id', $excludedReturn)->update(['type' => 'return']);
        $preview = $this->preview();
        $this->assertSame(3, $preview['count']);
        $this->assertEquals(24, $preview['total']);
        $this->assertSame(2, $preview['excluded_count']);
        $this->assertStringStartsWith('2032-01-11T12:00:00', collect($preview['orders'])->firstWhere('id', $eligible)['eligible_at']);
    }

    public function test_old_status_history_and_confirmed_basis_are_supported(): void
    {
        $this->order(S::DELIVERED, '2032-01-11 12:00:00', true);
        $preview = $this->preview();
        $this->assertSame(1, $preview['count']);
        $this->assertSame(AccountUserOrderStatus::class, $preview['orders'][0]['source_type']);
        $this->create($preview)->assertOk();
        $id = $this->order(S::CONFIRMED, null);
        DB::table('order_comment')->where('order_id', $id)->delete();
        $this->event($id, S::CONFIRMED, $this->agent->id, '2032-01-11 14:00:00');
        $confirmed = $this->preview(['basis' => 'confirmed', 'rate' => 2.5]);
        $this->assertSame(1, $confirmed['count']);
        $this->assertEquals(2.5, $confirmed['total']);
        $this->create($confirmed, null, ['basis' => 'confirmed', 'rate' => 2.5])->assertOk()->assertJsonPath('data.total_amount', 2.5);
    }

    public function test_reservations_across_source_types_prevent_duplicates_and_cancel_releases_them(): void
    {
        $id = $this->order();
        $legacyEvent = $this->event($id, S::DELIVERED, $this->actor->id, '2032-01-11 12:00:00', true);
        $ledger = app(PaymentLedgerService::class);
        $payment = $ledger->createDocument(['payment_type' => 'payroll', 'payee_type' => AccountUser::class, 'payee_id' => $this->agent->id,
            'date_debut' => '2032-01-10', 'date_end' => '2032-01-12']);
        $line = Paymentable::create(['account_user_id' => $this->agent->id, 'payment_id' => $payment->id,
            'paymentable_type' => AccountUserOrderStatus::class, 'paymentable_id' => $legacyEvent, 'amount' => 8, 'commission' => 8, 'statut' => 1]);
        $preview = $this->preview();
        $this->assertSame(0, $preview['count']);
        $this->assertSame($payment->id, $preview['excluded_orders'][0]['payment_id']);
        $line->update(['paymentable_type' => Order::class, 'paymentable_id' => $id, 'line_type' => 'commission']);
        $this->assertSame(0, $this->preview()['count']);
        $this->deleteJson('/api/payments/' . $payment->id)->assertOk();
        $released = $this->preview();
        $this->assertSame(1, $released['count']);
        $this->create($released)->assertOk();
    }

    public function test_stale_preview_changed_rate_and_idempotency_reference_are_checked(): void
    {
        $this->order();
        $preview = $this->preview();
        $this->create($preview, null, ['rate' => 9])->assertStatus(422)->assertJsonValidationErrors('preview_hash');
        $ref = 'TEST-' . uniqid();
        $created = $this->create($preview, $ref)->assertOk()->json('data.id');
        $this->create($preview)->assertStatus(422)->assertJsonValidationErrors('preview_hash');
        $this->create($preview, $ref, ['rate' => 9])->assertStatus(422)->assertJsonValidationErrors('reference');
        $this->create($preview, $ref)->assertOk()->assertJsonPath('data.id', $created);
        $new = $this->order();
        $fresh = $this->preview();
        DB::table('orders')->where('id', $new)->update(['order_status_id' => S::RETURNED]);
        $this->create($fresh)->assertStatus(422)->assertJsonValidationErrors('preview_hash');
    }

    public function test_preview_and_creation_are_account_scoped_and_validate_inputs(): void
    {
        $other = $this->agent->replicate();
        $other->account_id = Account::where('id', '!=', $this->actor->account_id)->value('id');
        $other->save();
        $id = $this->order();
        DB::table('orders')->where('id', $id)->update(['account_id' => $other->account_id]);
        $this->assertSame(0, $this->preview()['count']);
        $this->postJson(self::PREVIEW, $this->criteria(['agent_id' => $other->id]))->assertStatus(422)->assertJsonValidationErrors('agent_id');
        $this->postJson('/api/payments/workspace/order-commissions/orders', $this->criteria(['agent_id' => $other->id]))->assertStatus(422)->assertJsonValidationErrors('agent_id');
        $rows = $this->postJson('/api/payments/workspace/order-commissions/orders', $this->criteria())->assertOk()->json('data.data');
        $this->assertFalse(collect($rows)->contains('id', $id));
        $this->postJson(self::CREATE, $this->criteria(['agent_id' => $other->id]) + ['preview_hash' => str_repeat('a', 64), 'reference' => 'TEST-' . uniqid()])->assertStatus(422);
        foreach ([['rate' => 0], ['rate' => -8], ['rate' => 1.234], ['basis' => 'created'], ['date_end' => '2032-01-01']] as $invalid) {
            $this->postJson(self::PREVIEW, $this->criteria($invalid))->assertStatus(422);
        }
    }

    public function test_zero_results_explain_identity_activity_and_other_confirmation_accounts(): void
    {
        $this->order(S::DELIVERED, '2032-01-09 12:00:00');
        $this->order(S::DELIVERED, '2032-01-11 12:00:00', false, $this->actor->id);
        $unattributed = $this->order();
        DB::table('order_comment')->where('order_id', $unattributed)->where('order_status_id', S::CONFIRMED)->delete();
        $preview = $this->preview();
        $this->assertSame(0, $preview['count']);
        $this->assertSame($this->agent->id, $preview['diagnostics']['agent']['id']);
        $this->assertStringStartsWith('2031-12-20', $preview['diagnostics']['last_confirmation_at']);
        $this->assertNotEmpty($preview['diagnostics']['zero_reasons']);
        $this->assertSame(1, $preview['diagnostics']['missing_confirmation_count']);
        $other = collect($preview['diagnostics']['other_agents'])->firstWhere('agent_id', $this->actor->id);
        $this->assertSame(1, $other['eligible_count']);
        $this->assertTrue($other['selectable']);
    }

    public function test_linked_orders_show_exclusion_reasons_without_changing_payment_eligibility(): void
    {
        $before = $this->postJson('/api/payments/workspace/order-commissions/orders', $this->criteria())->assertOk()->json('data.total');
        $missing = $this->order(S::PAID, null);
        $outside = $this->order(S::DELIVERED, '2032-01-09 12:00:00');
        $returned = $this->order(S::RETURNED);
        $eligible = $this->order();
        $wrongAgent = $this->order(S::DELIVERED, '2032-01-11 12:00:00', false, $this->actor->id);
        $this->event($wrongAgent, S::CONFIRMED, $this->agent->id, '2032-01-10 10:00:00');
        $response = $this->postJson('/api/payments/workspace/order-commissions/orders', $this->criteria())->assertOk()->assertJsonPath('data.total', $before + 4);
        $rows = collect($response->json('data.data'))->keyBy('id');
        $this->assertSame('historique_manquant', $rows[$missing]['reason']);
        $this->assertNull($rows[$missing]['eligible_at']);
        $this->assertSame('hors_periode', $rows[$outside]['reason']);
        $this->assertSame('statut_non_eligible', $rows[$returned]['reason']);
        $this->assertSame('eligible', $rows[$eligible]['reason']);
        $this->assertSame(8.0, (float) $rows[$eligible]['amount']);
        $this->assertFalse($rows->has($wrongAgent));
        $preview = $this->preview();
        $this->create($preview)->assertOk();
        $rows = collect($this->postJson('/api/payments/workspace/order-commissions/orders', $this->criteria())->assertOk()->json('data.data'))->keyBy('id');
        $this->assertSame('deja_affectee', $rows[$eligible]['reason']);
        $this->assertNotNull($rows[$eligible]['payment_id']);
        $this->assertSame(0, $this->preview()['count']);
    }
}

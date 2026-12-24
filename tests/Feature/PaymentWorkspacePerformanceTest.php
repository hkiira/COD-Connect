<?php

namespace Tests\Feature;

use App\Models\AccountUser;
use App\Models\Payment;
use App\Models\Role;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PaymentWorkspacePerformanceTest extends TestCase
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

    public function test_workspace_paginates_in_sql_with_limit(): void
    {
        // Ensure at least 6 documents exist for pagination assertion.
        for ($i = 1; $i <= 6; $i++) {
            $batch = 'PERF-' . uniqid() . "-{$i}";
            $this->postJson('/api/payments/workspace/prepare', [
                'user_ids' => [$this->actor->id],
                'date_debut' => '2026-12-01',
                'date_end' => '2026-12-31',
                'batch_code' => $batch,
                'include_salary' => true,
                'salary_amount' => 100 + $i,
                'include_commissions' => false,
            ])->assertOk();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson('/api/payments/workspace?per_page=5&page=1');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk()->assertJsonPath('statut', 1);
        $this->assertLessThanOrEqual(5, count($response->json('data.payments.data')));
        $this->assertGreaterThanOrEqual(6, (int) $response->json('data.payments.total'));

        $hasSqlLimit = collect($queries)->contains(function (array $q) {
            $sql = strtolower($q['query']);
            return str_contains($sql, 'union all') && str_contains($sql, 'limit 5');
        });
        $this->assertTrue($hasSqlLimit, 'Expected SQL UNION ALL query with LIMIT 5 for workspace pagination.');
    }

    public function test_workspace_sql_filters_and_accented_search_work_without_collation_errors(): void
    {
        $marker = 'Café-Régl-' . uniqid();
        $createdId = $this->postJson('/api/payments', [
            'payment_type' => 'manual',
            'payee_type' => 'AccountUser',
            'payee_id' => $this->actor->id,
            'description' => $marker,
            'date_debut' => '2026-11-05',
            'date_end' => '2026-11-15',
            'statut' => 1,
            'lines' => [['line_type' => 'bonus', 'line_amount' => 50]],
        ])->assertOk()->json('data.0.id');

        $searchRes = $this->getJson('/api/payments/workspace?' . http_build_query([
            'search' => mb_strtolower($marker),
            'payment_type' => 'manual',
            'statut' => 1,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]))->assertOk();

        $ids = collect($searchRes->json('data.payments.data'))->pluck('id')->all();
        $this->assertSame([$createdId], $ids);
        $this->assertSame(1, (int) $searchRes->json('data.payments.total'));

        // Out-of-range date filter excludes the payment.
        $emptyRes = $this->getJson('/api/payments/workspace?' . http_build_query([
            'search' => $marker,
            'start_date' => '2025-01-01',
            'end_date' => '2025-01-31',
        ]))->assertOk();

        $this->assertSame([], $emptyRes->json('data.payments.data'));
        $this->assertSame(0, (int) $emptyRes->json('data.payments.total'));
        $this->assertNotNull(Payment::find($createdId));
    }
}

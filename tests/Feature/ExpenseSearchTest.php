<?php

namespace Tests\Feature;

use App\Models\AccountUser;
use App\Models\ExpenseType;
use App\Models\Role;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ExpenseSearchTest extends TestCase
{
    use DatabaseTransactions;

    private AccountUser $actor;
    private int $expenseTypeId;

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

        $type = ExpenseType::first();
        if (!$type) {
            $type = ExpenseType::create([
                'code' => 'EXPT-TEST',
                'title' => 'Logistique Test',
                'account_user_id' => $this->actor->id,
                'statut' => 1,
            ]);
        }
        $this->expenseTypeId = (int) $type->id;
    }

    public function test_expense_index_filters_by_search_term_and_supports_crud(): void
    {
        $token = 'M3SEARCH-' . uniqid();
        $created = $this->postJson('/api/expenses', [
            'description' => "Facture {$token} carburant",
            'amount' => 320.5,
            'date' => '2026-12-20',
            'expense_type_id' => $this->expenseTypeId,
        ])->assertOk()->assertJsonPath('statut', 1)->json('data.0');

        $other = $this->postJson('/api/expenses', [
            'description' => 'Fournitures bureau ' . uniqid(),
            'amount' => 95,
            'date' => '2026-12-20',
            'expense_type_id' => $this->expenseTypeId,
        ])->assertOk()->json('data.0');

        $searchRes = $this->getJson('/api/expenses?search=' . urlencode($token))
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->json('data.data');

        $ids = collect($searchRes)->pluck('id')->all();
        $this->assertContains($created['id'], $ids);
        $this->assertNotContains($other['id'], $ids);

        // Search by code also matches
        $codeRes = $this->getJson('/api/expenses?search=' . urlencode($created['code']))
            ->assertOk()
            ->json('data.data');
        $this->assertContains($created['id'], collect($codeRes)->pluck('id')->all());

        // Update unpaid expense
        $this->putJson("/api/expenses/{$created['id']}", [
            'description' => "Facture {$token} maj",
            'amount' => 410,
            'expense_type_id' => $this->expenseTypeId,
        ])->assertOk()->assertJsonPath('data.amount', 410);

        // Delete unpaid expense
        $this->deleteJson("/api/expenses/{$created['id']}")
            ->assertOk()
            ->assertJsonPath('statut', 1);
    }
}

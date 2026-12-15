<?php

namespace Tests\Feature;

use App\Models\AccountUser;
use App\Models\Permission;
use App\Models\Role;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use DatabaseTransactions;

    private AccountUser $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = AccountUser::with('user')->where('statut', 1)->whereHas('user')->firstOrFail();
        Passport::actingAs($this->actor->user, [], 'api');
        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        AccountContext::flush();

        $manager = Role::firstOrCreate(
            ['name' => 'manager', 'guard_name' => 'api'],
            ['statut' => 1]
        );
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $manager->id,
            'model_type' => AccountUser::class,
            'model_id' => $this->actor->id,
        ], []);
    }

    public function test_access_workspace_is_account_scoped_and_returns_effective_access(): void
    {
        $response = $this->getJson('/api/access-control')->assertOk()->assertJsonPath('statut', 1);
        $data = $response->json('data');

        $this->assertSame($this->actor->account_id, $data['account']['id']);
        $this->assertContains($this->actor->id, collect($data['users'])->pluck('id')->all());
        $this->assertArrayHasKey('permission_ids', $data['roles'][0] ?? ['permission_ids' => []]);
    }

    public function test_it_creates_user_role_and_direct_extra_permission_using_existing_pivots(): void
    {
        $permission = Permission::where('guard_name', 'api')->firstOrFail();
        $role = $this->postJson('/api/access-control/roles', [
            'name' => 'access-test-' . uniqid(),
            'statut' => 1,
            'permission_ids' => [$permission->id],
        ])->assertCreated()->json('data');

        $user = $this->postJson('/api/access-control/users', [
            'name' => 'access-user-' . uniqid(),
            'firstname' => 'Access',
            'lastname' => 'Test',
            'email' => 'access-' . uniqid() . '@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'statut' => 1,
            'role_ids' => [$role['id']],
            'permission_ids' => [$permission->id],
        ])->assertCreated()->json('data');

        $accountUser = AccountUser::findOrFail($user['id']);
        $this->assertSame($this->actor->account_id, $accountUser->account_id);
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $role['id'],
            'model_type' => AccountUser::class,
            'model_id' => $accountUser->id,
        ]);
        $this->assertDatabaseHas('model_has_permissions', [
            'permission_id' => $permission->id,
            'model_type' => AccountUser::class,
            'model_id' => $accountUser->id,
        ]);

        $this->putJson('/api/access-control/users/' . $accountUser->id, [
            'name' => $accountUser->user->name,
            'firstname' => 'Updated',
            'lastname' => 'Test',
            'email' => $accountUser->user->email,
            'statut' => 0,
            'role_ids' => [],
            'permission_ids' => [$permission->id],
        ])->assertOk()->assertJsonPath('data.statut', 0);
    }

    public function test_role_matrix_rejects_role_outside_current_account(): void
    {
        $role = Role::create(['name' => 'foreign-test-' . uniqid(), 'guard_name' => 'api', 'statut' => 1]);

        $this->putJson('/api/access-control/roles/' . $role->id, [
            'name' => $role->name,
            'permission_ids' => [],
        ])->assertNotFound();
    }

    public function test_profile_defaults_are_applied_and_new_actions_sync_to_selected_profiles(): void
    {
        $role = $this->postJson('/api/access-control/roles', [
            'name' => 'access-profile-' . uniqid(),
            'access_profile' => 'confirmation_agent',
            'auto_sync_permissions' => true,
        ])->assertCreated()->json('data');

        $confirmPermissionId = Permission::where('name', 'orders.confirm')->value('id');
        $this->assertNotNull($confirmPermissionId);
        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $role['id'],
            'permission_id' => $confirmPermissionId,
        ]);

        $customPermission = $this->postJson('/api/access-control/permissions', [
            'name' => 'orders.custom-' . uniqid(),
            'default_profiles' => ['confirmation_agent'],
        ])->assertCreated()->json('data');

        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $role['id'],
            'permission_id' => $customPermission['id'],
        ]);
    }

    public function test_manual_role_does_not_reinherit_profile_defaults(): void
    {
        $workspacePermission = Permission::where('name', 'workspace.view')->firstOrFail()->id;
        $role = $this->postJson('/api/access-control/roles', [
            'name' => 'manual-manager-' . uniqid(),
            'access_profile' => 'manager',
            'auto_sync_permissions' => false,
            'permission_ids' => [$workspacePermission],
        ])->assertCreated()->json('data');

        $user = $this->postJson('/api/access-control/users', [
            'name' => 'manual-role-user-' . uniqid(),
            'firstname' => 'Manual',
            'lastname' => 'Role',
            'email' => 'manual-role-' . uniqid() . '@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'statut' => 1,
            'role_ids' => [$role['id']],
            'permission_ids' => [],
        ])->assertCreated()->json('data');

        $target = AccountUser::findOrFail($user['id']);
        $names = app(\App\Services\AccessPermissionService::class)->permissionNamesFor($target);
        $this->assertContains('workspace.view', $names);
        $this->assertNotContains('orders.confirm', $names);
    }

    public function test_default_synchronization_preserves_existing_legacy_role_permissions(): void
    {
        $legacyPermission = Permission::where('name', 'city-edit')->firstOrFail();
        $role = $this->postJson('/api/access-control/roles', [
            'name' => 'access-preserve-' . uniqid(),
            'access_profile' => 'confirmation_agent',
            'auto_sync_permissions' => true,
        ])->assertCreated()->json('data');

        DB::table('role_has_permissions')->insertOrIgnore([
            'role_id' => $role['id'],
            'permission_id' => $legacyPermission->id,
        ]);

        $this->postJson('/api/access-control/sync-defaults')->assertOk();

        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $role['id'],
            'permission_id' => $legacyPermission->id,
        ]);
    }

    public function test_activation_scopes_and_deny_overrides_are_account_scoped(): void
    {
        $user = $this->postJson('/api/access-control/users', [
            'name' => 'activation-user-' . uniqid(),
            'firstname' => 'Activation',
            'lastname' => 'Test',
            'email' => 'activation-' . uniqid() . '@example.test',
            'statut' => 0,
            'role_ids' => [],
            'permission_ids' => [],
        ])->assertCreated()->json('data');

        $this->assertNotEmpty($user['activation_url']);
        $accountUser = AccountUser::findOrFail($user['id']);
        $token = parse_url($user['activation_url'], PHP_URL_QUERY);
        parse_str((string) $token, $query);
        $this->postJson('/api/auth/activate', [
            'token' => $query['token'],
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertOk();
        $this->assertSame(1, (int) $accountUser->fresh()->statut);

        $permission = Permission::where('name', 'orders.view')->firstOrFail();
        $override = $this->postJson('/api/access-control/users/' . $accountUser->id . '/overrides', [
            'permission_id' => $permission->id,
            'effect' => 'deny',
            'reason' => 'test denial',
        ])->assertOk();
        $this->assertNotContains('orders.view', $override->json('data.permission_names', []));

        $this->putJson('/api/access-control/users/' . $accountUser->id . '/scope', [
            'module' => 'orders',
            'scope_type' => 'self',
            'scope_value' => [],
        ])->assertOk();

        $this->assertDatabaseHas('access_user_scopes', [
            'account_user_id' => $accountUser->id,
            'module' => 'orders',
            'scope_type' => 'self',
        ]);
    }

    public function test_standard_role_templates_are_visible_without_being_assigned(): void
    {
        $beforeVersion = (int) $this->actor->fresh()->access_version;
        $data = $this->getJson('/api/access-control')->assertOk()->json('data');

        $templates = collect($data['roles'])->whereNotNull('template_key')->values();
        $this->assertCount(count(config('access_control.profiles')), $templates);
        $this->assertContains('manager', $templates->pluck('template_key')->all());
        $this->assertSame($beforeVersion, (int) $this->actor->fresh()->access_version);
    }

    public function test_customizing_a_standard_role_creates_an_account_owned_copy(): void
    {
        $data = $this->getJson('/api/access-control')->assertOk()->json('data');
        $template = collect($data['roles'])->firstWhere('template_key', 'manager');

        $copy = $this->postJson('/api/access-control/roles/' . $template['id'] . '/customize')
            ->assertCreated()
            ->json('data');

        $this->assertSame((int) $template['id'], (int) $copy['source_role_id']);
        $this->assertNull($copy['template_key']);
        $this->assertFalse((bool) $copy['auto_sync_permissions']);
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $copy['id'],
            'model_type' => 'App\\Models\\Account',
            'model_id' => $this->actor->account_id,
        ]);
        $this->assertSame(
            DB::table('role_has_permissions')->where('role_id', $template['id'])->count(),
            DB::table('role_has_permissions')->where('role_id', $copy['id'])->count()
        );
    }

    public function test_payment_routes_use_distinct_business_permissions(): void
    {
        $service = app(\App\Services\AccessPermissionService::class);

        $this->assertSame('payments.calculate', $service->routePermission('api/payments/{id}/calculate', 'POST'));
        $this->assertSame('payments.approve', $service->routePermission('api/payments/{id}/approve', 'POST'));
        $this->assertSame('payments.reverse', $service->routePermission('api/payments/{id}/reverse', 'POST'));
        $this->assertSame('payments.settle', $service->routePermission('api/payments/{id}/settlements', 'POST'));
        $this->assertSame('payments.reverse', $service->routePermission('api/payments/{id}', 'DELETE'));
    }
}

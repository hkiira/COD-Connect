<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Permission;
use App\Models\PermissionType;
use App\Models\Role;
use App\Models\RoleType;
use App\Models\User;
use App\Services\AccessPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Central account-scoped administration of users, roles and permissions.
 *
 * This controller deliberately uses the existing Spatie pivot tables. The
 * application has no need for a second ACL schema: account_user is the
 * tenant boundary, model_has_roles/model_has_permissions store assignments,
 * and role_has_permissions stores the action matrix.
 */
class AccessControlController extends Controller
{
    public function __construct(private readonly AccessPermissionService $accessPermissions)
    {
    }

    public function index(): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.view');

        $accountId = (int) $actor->account_id;
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id');
        $roleIds = $this->accountRoleIds($accountId, $accountUserIds->all());

        $roles = Role::query()
            ->whereIn('id', $roleIds)
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->orderBy('name')
            ->get(['id', 'name', 'guard_name', 'statut', 'role_type_id', 'access_profile', 'auto_sync_permissions', 'template_key', 'source_role_id', 'created_at', 'updated_at']);

        $permissions = Permission::query()
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->with('permissionType:id,title')
            ->orderBy('permission_type_id')
            ->orderBy('name')
            ->get(['id', 'name', 'guard_name', 'statut', 'permission_type_id', 'default_profiles', 'created_at', 'updated_at']);

        $rolePermissionIds = DB::table('role_has_permissions')
            ->whereIn('role_id', $roles->pluck('id'))
            ->get(['role_id', 'permission_id'])
            ->groupBy('role_id')
            ->map(fn ($rows) => $rows->pluck('permission_id')->map(fn ($id) => (int) $id)->values()->all());

        $rolePayload = $roles->map(function (Role $role) use ($rolePermissionIds) {
            $profileKey = $this->accessPermissions->profileKeyForRole($role);
            $profile = $profileKey ? ($this->accessPermissions->profiles()[$profileKey] ?? null) : null;
            return [
                'id' => (int) $role->id,
                'name' => $role->name,
                'statut' => (int) ($role->statut ?? 1),
                'role_type_id' => $role->role_type_id ? (int) $role->role_type_id : null,
                'access_profile' => $role->auto_sync_permissions
                    ? ($role->access_profile ?: $profileKey)
                    : null,
                'template_key' => $role->template_key,
                'source_role_id' => $role->source_role_id ? (int) $role->source_role_id : null,
                'is_template' => (bool) $role->template_key,
                'profile_label' => $profile['label'] ?? null,
                'auto_sync_permissions' => (bool) $role->auto_sync_permissions,
                'permission_ids' => $rolePermissionIds->get($role->id, []),
                'permissions_count' => count($rolePermissionIds->get($role->id, [])),
                'created_at' => $role->created_at,
            ];
        })->values();

        $permissionPayload = $permissions->map(function (Permission $permission) {
            $metadata = $this->accessPermissions->metadata($permission->name);
            return [
                'id' => (int) $permission->id,
                'name' => $permission->name,
                'label' => $metadata['label'],
                'module' => $metadata['module'],
                'is_catalog_action' => $metadata['is_catalog_action'],
                'statut' => (int) ($permission->statut ?? 1),
                'permission_type_id' => $permission->permission_type_id ? (int) $permission->permission_type_id : null,
                'permission_type' => $permission->permissionType?->title,
                'default_profiles' => $permission->default_profiles ?? [],
            ];
        })->values();

        $accountUsers = AccountUser::query()
            ->where('account_id', $accountId)
            ->with('user:id,code,name,firstname,lastname,email,cin,statut,created_at')
            ->orderByDesc('statut')
            ->orderBy('id')
            ->get();
        $users = $this->batchUserPayloads($accountId, $accountUsers, $roles, $permissions);

        $usedRoleIds = $users->flatMap(fn ($user) => collect($user['role_ids']))->unique()->values();

        return response()->json([
            'statut' => 1,
            'data' => [
                'account' => ['id' => $accountId],
                'current_account_user_id' => (int) $actor->id,
                'users' => $users->values(),
                'roles' => $rolePayload,
                'permissions' => $permissionPayload,
                'profiles' => $this->accessPermissions->profilePayload(),
                'role_types' => RoleType::query()->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))->orderBy('title')->get(['id', 'title']),
                'permission_types' => PermissionType::query()->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))->orderBy('title')->get(['id', 'title']),
                'summary' => [
                    'users' => $users->count(),
                    'active_users' => $users->where('statut', 1)->count(),
                    'roles' => $roles->count(),
                    'used_roles' => $usedRoleIds->count(),
                    'permissions' => $permissions->count(),
                ],
            ],
        ]);
    }

    public function storeUser(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.manage');

        $data = $this->validatedUserData($request, false);
        $accountId = (int) $actor->account_id;
        $roleIds = $this->allowedRoleIds($accountId, $this->ids($request->input('role_ids', $request->input('roles', []))));
        $permissionIds = $this->allowedPermissionIds($this->ids($request->input('permission_ids', $request->input('permissions', []))));
        $this->ensureAssignable($actor, $roleIds, $permissionIds);

        $hasPassword = filled($data['password'] ?? null);
        $accountUser = DB::transaction(function () use ($data, $accountId, $roleIds, $permissionIds, $hasPassword) {
            $user = User::create([
                'code' => $data['code'] ?? null,
                'name' => $data['name'],
                'firstname' => $data['firstname'],
                'lastname' => $data['lastname'],
                'email' => $data['email'],
                'cin' => $data['cin'] ?? null,
                'birthday' => $data['birthday'] ?? null,
                // A user created without a password is activated through the
                // one-time link returned below. Store an unusable random
                // secret because the legacy users table is non-nullable.
                'password' => Hash::make($data['password'] ?? Str::random(64)),
                'statut' => $hasPassword ? (int) ($data['statut'] ?? 1) : 0,
            ]);

            $accountUser = AccountUser::create([
                'code' => $data['cin'] ?? $user->code,
                'account_id' => $accountId,
                'user_id' => $user->id,
                'statut' => $hasPassword ? (int) ($data['statut'] ?? 1) : 0,
            ]);

            $this->syncUserRoles($accountUser, $roleIds);
            $this->syncUserPermissions($accountUser, $permissionIds);

            $this->bumpAccessVersion($accountUser);

            return $accountUser->load('user:id,code,name,firstname,lastname,email,cin,statut,created_at');
        });

        $this->audit($actor, 'user.created', 'AccountUser', $accountUser->id, null, $this->userPayload($accountUser, collect()));

        $payload = $this->userPayload($accountUser, collect());
        if (!$hasPassword) {
            $payload['activation_url'] = $this->createActivationToken($actor, $accountUser)['url'];
        }

        return response()->json(['statut' => 1, 'data' => $payload], 201);
    }

    public function updateUser(Request $request, int $accountUserId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.manage');

        $accountUser = $this->accountUser($accountUserId);
        $before = $this->userPayload($accountUser, collect());
        abort_if($accountUser->id === $actor->id && array_key_exists('role_ids', $request->all()), 422, 'You cannot change your own access assignments.');
        $data = $this->validatedUserData($request, true, $accountUser);
        $roleIds = $this->allowedRoleIds((int) $actor->account_id, $this->ids($request->input('role_ids', $request->input('roles', []))));
        $permissionIds = $this->allowedPermissionIds($this->ids($request->input('permission_ids', $request->input('permissions', []))));
        $this->ensureAssignable($actor, $roleIds, $permissionIds);

        $accountUser = DB::transaction(function () use ($accountUser, $data, $roleIds, $permissionIds) {
            $userData = collect($data)->only(['name', 'firstname', 'lastname', 'email', 'cin', 'birthday', 'statut'])->all();
            if (!empty($data['password'])) {
                $userData['password'] = Hash::make($data['password']);
            }
            $accountUser->user->update($userData);
            $accountUser->update(['statut' => (int) ($data['statut'] ?? $accountUser->statut)]);
            $this->syncUserRoles($accountUser, $roleIds);
            $this->syncUserPermissions($accountUser, $permissionIds);

            $this->bumpAccessVersion($accountUser);

            return $accountUser->fresh()->load('user:id,code,name,firstname,lastname,email,cin,statut,created_at');
        });

        $this->audit($actor, 'user.updated', 'AccountUser', $accountUser->id, $before, $this->userPayload($accountUser, collect()));

        return response()->json(['statut' => 1, 'data' => $this->userPayload($accountUser, collect())]);
    }

    public function storeRole(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'roles.manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:125', Rule::unique('roles', 'name')->where(fn ($query) => $query->where('guard_name', 'api'))],
            'statut' => ['nullable', 'integer', 'in:0,1'],
            'role_type_id' => ['nullable', 'integer', 'exists:role_types,id'],
            'access_profile' => ['nullable', 'string', Rule::in(array_keys($this->accessPermissions->profiles()))],
            'auto_sync_permissions' => ['nullable', 'boolean'],
            'permission_ids' => ['sometimes', 'array'],
            'permission_ids.*' => ['integer'],
        ]);

        $autoSync = array_key_exists('auto_sync_permissions', $data)
            ? (bool) $data['auto_sync_permissions']
            : !empty($data['access_profile']);
        $profileKey = $data['access_profile'] ?? null;
        $permissionIds = $autoSync && $profileKey
            ? $this->accessPermissions->permissionIdsForProfile($profileKey)
            : $this->allowedPermissionIds($this->ids($request->input('permission_ids', [])));
        $this->ensureAssignable($actor, [], $permissionIds);
        $role = DB::transaction(function () use ($data, $permissionIds, $actor, $autoSync) {
            $role = Role::create([
                'name' => $data['name'],
                'guard_name' => 'api',
                'statut' => (int) ($data['statut'] ?? 1),
                'role_type_id' => $data['role_type_id'] ?? null,
                'access_profile' => $autoSync ? ($data['access_profile'] ?? null) : null,
                'auto_sync_permissions' => $autoSync,
                'template_key' => null,
                'source_role_id' => null,
            ]);
            $this->attachRoleToAccount($role, (int) $actor->account_id);
            $this->syncRolePermissions($role, $permissionIds);
            return $role;
        });

        $this->audit($actor, 'role.created', 'Role', $role->id, null, $this->rolePayload($role));

        return response()->json(['statut' => 1, 'data' => $this->rolePayload($role)], 201);
    }

    public function updateRole(Request $request, int $roleId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'roles.manage');
        $role = $this->accountRole($roleId, (int) $actor->account_id);
        abort_if($role->template_key, 422, 'Standard roles must be customized before editing.');
        $before = $this->rolePayload($role);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:125', Rule::unique('roles', 'name')->where(fn ($query) => $query->where('guard_name', 'api'))->ignore($role->id)],
            'statut' => ['nullable', 'integer', 'in:0,1'],
            'role_type_id' => ['nullable', 'integer', 'exists:role_types,id'],
            'access_profile' => ['nullable', 'string', Rule::in(array_keys($this->accessPermissions->profiles()))],
            'auto_sync_permissions' => ['nullable', 'boolean'],
            'permission_ids' => ['sometimes', 'array'],
            'permission_ids.*' => ['integer'],
        ]);

        $profileKey = $data['access_profile'] ?? $this->accessPermissions->profileKeyForRole($role);
        $autoSync = array_key_exists('auto_sync_permissions', $data)
            ? (bool) $data['auto_sync_permissions']
            : (bool) $role->auto_sync_permissions;
        $permissionIds = $autoSync && $profileKey
            ? $this->accessPermissions->permissionIdsForProfile($profileKey)
            : $this->allowedPermissionIds($this->ids($request->input('permission_ids', [])));
        $this->ensureAssignable($actor, [], $permissionIds);
        $role->update([
            'name' => $data['name'],
            'statut' => (int) ($data['statut'] ?? $role->statut ?? 1),
            'role_type_id' => $data['role_type_id'] ?? null,
            'access_profile' => $autoSync ? $profileKey : null,
            'auto_sync_permissions' => $autoSync,
        ]);
        $this->syncRolePermissions($role, $permissionIds);

        $this->bumpRoleUsers($role);
        $this->audit($actor, 'role.updated', 'Role', $role->id, $before, $this->rolePayload($role->fresh()));

        return response()->json(['statut' => 1, 'data' => $this->rolePayload($role->fresh())]);
    }

    public function customizeRole(Request $request, int $roleId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'roles.manage');
        $template = Role::query()
            ->where('guard_name', 'api')
            ->whereNotNull('template_key')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->findOrFail($roleId);

        $existing = Role::query()
            ->where('source_role_id', $template->id)
            ->whereIn('id', $this->accountRoleIds((int) $actor->account_id))
            ->first();
        if ($existing) {
            return response()->json(['statut' => 1, 'data' => $this->rolePayload($existing)]);
        }

        $baseName = trim($template->name . ' - ' . ($actor->account?->name ?: 'custom'));
        $name = $baseName;
        $suffix = 2;
        while (Role::where('name', $name)->where('guard_name', 'api')->exists()) {
            $name = $baseName . ' ' . $suffix++;
        }

        $permissionIds = DB::table('role_has_permissions')
            ->where('role_id', $template->id)
            ->pluck('permission_id')
            ->map(fn ($permissionId) => (int) $permissionId)
            ->all();
        $this->ensureAssignable($actor, [], $permissionIds);

        $role = DB::transaction(function () use ($template, $actor, $name, $permissionIds) {
            $role = Role::create([
                'name' => $name,
                'guard_name' => 'api',
                'statut' => 1,
                'role_type_id' => $template->role_type_id,
                'access_profile' => null,
                'auto_sync_permissions' => false,
                'template_key' => null,
                'source_role_id' => $template->id,
            ]);

            if ($permissionIds !== []) {
                DB::table('role_has_permissions')->insert(array_map(fn ($permissionId) => [
                    'role_id' => $role->id,
                    'permission_id' => $permissionId,
                ], $permissionIds));
            }

            $this->attachRoleToAccount($role, (int) $actor->account_id);
            return $role;
        });

        $this->bumpAccountAccessVersions((int) $actor->account_id);
        $this->audit($actor, 'role.customized', 'Role', $role->id, ['source_role_id' => $template->id], $this->rolePayload($role));

        return response()->json(['statut' => 1, 'data' => $this->rolePayload($role)], 201);
    }

    public function storePermission(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'permissions.manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:125', Rule::unique('permissions', 'name')->where(fn ($query) => $query->where('guard_name', 'api'))],
            'statut' => ['nullable', 'integer', 'in:0,1'],
            'permission_type_id' => ['nullable', 'integer', 'exists:permission_types,id'],
            'default_profiles' => ['sometimes', 'array'],
            'default_profiles.*' => ['string', Rule::in(array_keys($this->accessPermissions->profiles()))],
        ]);

        $permission = Permission::create([
            'name' => $data['name'],
            'guard_name' => 'api',
            'statut' => (int) ($data['statut'] ?? 1),
            'permission_type_id' => $data['permission_type_id'] ?? null,
            'default_profiles' => array_values(array_unique($data['default_profiles'] ?? [])),
        ]);

        $this->accessPermissions->syncNewPermission($permission, (int) $actor->account_id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->bumpAccountAccessVersions((int) $actor->account_id);
        $this->audit($actor, 'permission.created', 'Permission', $permission->id, null, $permission->only(['id', 'name', 'default_profiles']));

        return response()->json(['statut' => 1, 'data' => [
            'id' => (int) $permission->id,
            'name' => $permission->name,
            'permission_type_id' => $permission->permission_type_id,
            'default_profiles' => $permission->default_profiles ?? [],
        ]], 201);
    }

    public function syncDefaults(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'roles.manage');

        $roleId = $request->integer('role_id') ?: null;
        if ($roleId) {
            $this->accountRole($roleId, (int) $actor->account_id);
        }

        $count = $this->accessPermissions->syncAllRoles($roleId, (int) $actor->account_id);
        $this->bumpAccountAccessVersions((int) $actor->account_id);
        return response()->json(['statut' => 1, 'data' => ['synchronized_roles' => $count]]);
    }

    public function me(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $access = $this->accessPermissions->effectiveAccess($actor);
        $accounts = $actor->user?->accountUsers()
            ->where('statut', 1)
            ->with('account:id,name,statut')
            ->get()
            ->map(fn (AccountUser $membership) => [
                'account_user_id' => (int) $membership->id,
                'account_id' => (int) $membership->account_id,
                'name' => $membership->account?->name,
            ])->values() ?? collect();

        return response()->json([
            'statut' => 1,
            'user' => [
                'id' => (int) $actor->user_id,
                'account_user_id' => (int) $actor->id,
                'account_id' => (int) $actor->account_id,
                'accounts' => $accounts,
                'name' => $actor->user?->name,
                'firstname' => $actor->user?->firstname,
                'lastname' => $actor->user?->lastname,
                'email' => $actor->user?->email,
                'statut' => (int) $actor->statut,
                'roles' => $access['role_names'] ?? [],
                'access' => $access,
            ],
        ]);
    }

    public function storeOverride(Request $request, int $accountUserId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'permissions.manage');
        $target = $this->accountUser($accountUserId);
        $data = $request->validate([
            'permission_id' => ['required', 'integer', 'exists:permissions,id'],
            'effect' => ['required', Rule::in(['allow', 'deny'])],
            'reason' => ['nullable', 'string', 'max:500'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        $permission = Permission::query()->whereKey($data['permission_id'])->where('guard_name', 'api')->firstOrFail();
        if ($target->id === $actor->id
            && $data['effect'] === 'deny'
            && in_array((string) $permission->name, ['users.manage', 'roles.manage', 'permissions.manage'], true)) {
            abort(422, 'You cannot remove your own access-management capability.');
        }
        if (!$this->accessPermissions->isAdmin($actor)
            && $data['effect'] === 'allow'
            && !$this->accessPermissions->can($actor, (string) $permission->name)) {
            abort(403, 'You cannot grant a permission you do not possess.');
        }

        abort_unless($this->accessPermissions->hasTable('access_permission_overrides'), 503, 'Access override storage is not available.');
        DB::table('access_permission_overrides')->updateOrInsert(
            ['account_user_id' => $target->id, 'permission_id' => $permission->id],
            [
                'account_id' => $actor->account_id,
                'effect' => $data['effect'],
                'reason' => $data['reason'] ?? null,
                'created_by' => $actor->id,
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
        $this->bumpAccessVersion($target);
        $this->audit($actor, 'permission.override.updated', 'AccountUser', $target->id, null, $data, $data['reason'] ?? null);

        return response()->json(['statut' => 1, 'data' => $this->accessPermissions->effectiveAccess($target->fresh())]);
    }

    public function deleteOverride(Request $request, int $accountUserId, int $permissionId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'permissions.manage');
        $target = $this->accountUser($accountUserId);
        abort_unless($this->accessPermissions->hasTable('access_permission_overrides'), 503, 'Access override storage is not available.');
        DB::table('access_permission_overrides')->where('account_user_id', $target->id)->where('permission_id', $permissionId)->delete();
        $this->bumpAccessVersion($target);
        $this->audit($actor, 'permission.override.deleted', 'AccountUser', $target->id, ['permission_id' => $permissionId], null);

        return response()->json(['statut' => 1, 'data' => $this->accessPermissions->effectiveAccess($target->fresh())]);
    }

    public function updateScope(Request $request, int $accountUserId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.manage');
        $target = $this->accountUser($accountUserId);
        $data = $request->validate([
            'module' => ['required', 'string', 'max:80'],
            'scope_type' => ['required', Rule::in(['account', 'assigned', 'warehouses', 'self'])],
            'scope_value' => ['nullable', 'array'],
        ]);
        abort_unless($this->accessPermissions->hasTable('access_user_scopes'), 503, 'Access scope storage is not available.');
        DB::table('access_user_scopes')->updateOrInsert(
            ['account_user_id' => $target->id, 'module' => $data['module']],
            [
                'account_id' => $actor->account_id,
                'scope_type' => $data['scope_type'],
                'scope_value' => isset($data['scope_value']) ? json_encode($data['scope_value']) : null,
                'created_by' => $actor->id,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
        $this->bumpAccessVersion($target);
        $this->audit($actor, 'scope.updated', 'AccountUser', $target->id, null, $data);

        return response()->json(['statut' => 1, 'data' => $this->accessPermissions->effectiveAccess($target->fresh())]);
    }

    public function issueActivation(Request $request, int $accountUserId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.manage');
        $target = $this->accountUser($accountUserId);
        $activation = $this->createActivationToken($actor, $target);
        $url = $activation['url'];
        $this->audit($actor, 'user.activation.issued', 'AccountUser', $target->id, null, ['expires_at' => $activation['expires_at']->toIso8601String()]);

        return response()->json(['statut' => 1, 'data' => ['url' => $url, 'expires_at' => $activation['expires_at']]], 201);
    }

    public function activate(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        abort_unless($this->accessPermissions->hasTable('user_activation_tokens'), 422, 'Activation is not available.');
        $activation = DB::table('user_activation_tokens')
            ->where('token_hash', hash('sha256', $data['token']))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
        abort_unless($activation, 422, 'This activation link is invalid or expired.');

        DB::transaction(function () use ($activation, $data) {
            $accountUser = AccountUser::whereKey($activation->account_user_id)->with('user')->firstOrFail();
            $accountUser->user->update(['password' => Hash::make($data['password']), 'statut' => 1]);
            $accountUser->update(['statut' => 1]);
            $this->bumpAccessVersion($accountUser);
            DB::table('user_activation_tokens')->where('id', $activation->id)->update(['used_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['statut' => 1, 'message' => 'Account activated.']);
    }

    public function auditIndex(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.view');
        abort_unless($this->accessPermissions->hasTable('access_audit_logs'), 503, 'Access audit storage is not available.');
        $logs = DB::table('access_audit_logs')->where('account_id', $actor->account_id)->latest('id')->paginate(min($request->integer('per_page', 50), 100));

        return response()->json(['statut' => 1, 'data' => $logs]);
    }

    private function actor(): AccountUser
    {
        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');
        return $actor;
    }

    private function ensurePermission(AccountUser $actor, string $permission): void
    {
        $legacyManagerPermission = in_array($permission, ['users.view', 'users.manage', 'roles.manage', 'permissions.manage'], true)
            && $this->accessPermissions->can($actor, 'access.manage');

        abort_unless(
            $this->accessPermissions->can($actor, $permission) || $legacyManagerPermission,
            403,
            'You are not allowed to perform this access-control action.'
        );
    }

    private function bumpAccessVersion(AccountUser $accountUser): void
    {
        if ($this->accessPermissions->hasColumn('account_user', 'access_version')) {
            $accountUser->increment('access_version');
        }
        $this->accessPermissions->forgetRequestCache($accountUser);
    }

    private function bumpRoleUsers(Role $role): void
    {
        if ($this->accessPermissions->hasColumn('account_user', 'access_version')) {
            $directUserIds = DB::table('model_has_roles')
                ->where('model_type', AccountUser::class)
                ->where('role_id', $role->id)
                ->pluck('model_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($directUserIds !== []) {
                AccountUser::whereIn('id', $directUserIds)->increment('access_version');
            }

            // Roles attached to an Account are inherited by every active
            // membership in that tenant, so invalidate their access snapshots as
            // well when the role matrix changes.
            $accountIds = DB::table('model_has_roles')
                ->where('model_type', Account::class)
                ->where('role_id', $role->id)
                ->pluck('model_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($accountIds !== []) {
                AccountUser::whereIn('account_id', $accountIds)->increment('access_version');
            }
        }

        $this->accessPermissions->forgetRequestCache();
    }

    private function bumpAccountAccessVersions(int $accountId): void
    {
        if ($this->accessPermissions->hasColumn('account_user', 'access_version')) {
            AccountUser::where('account_id', $accountId)->increment('access_version');
        }
        $this->accessPermissions->forgetRequestCache();
    }

    private function audit(AccountUser $actor, string $action, ?string $subjectType, ?int $subjectId, ?array $before, ?array $after, ?string $reason = null): void
    {
        if (! $this->accessPermissions->hasTable('access_audit_logs')) {
            return;
        }

        DB::table('access_audit_logs')->insert([
            'account_id' => $actor->account_id,
            'actor_account_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'before' => $before ? json_encode($before) : null,
            'after' => $after ? json_encode($after) : null,
            'reason' => $reason,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function accountUser(int $id): AccountUser
    {
        $actor = getAccountUser();
        return AccountUser::query()
            ->whereKey($id)
            ->where('account_id', $actor?->account_id)
            ->with('user')
            ->firstOrFail();
    }

    private function accountRole(int $id, int $accountId): Role
    {
        abort_unless($this->accountRoleIds($accountId)->contains($id), 404, 'Role not found in this account.');
        return Role::whereKey($id)->where('guard_name', 'api')->firstOrFail();
    }

    private function accountRoleIds(int $accountId, array $accountUserIds = []): \Illuminate\Support\Collection
    {
        if ($accountUserIds === []) {
            $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id')->all();
        }

        $assigned = DB::table('model_has_roles')
            ->where(function ($query) use ($accountId, $accountUserIds) {
                $query->where(fn ($nested) => $nested->where('model_type', Account::class)->where('model_id', $accountId));
                if ($accountUserIds !== []) {
                    $query->orWhere(fn ($nested) => $nested->where('model_type', AccountUser::class)->whereIn('model_id', $accountUserIds));
                }
            })
            ->pluck('role_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $templates = $this->accessPermissions->hasColumn('roles', 'template_key')
            ? Role::whereNotNull('template_key')
                ->where('guard_name', 'api')
                ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        return collect($assigned)->merge($templates)->unique()->values();
    }

    private function allowedRoleIds(int $accountId, array $requested): array
    {
        if ($requested === []) {
            return [];
        }

        $allowed = $this->accountRoleIds($accountId);
        abort_unless(count($requested) === $allowed->intersect($requested)->count(), 422, 'One or more roles are not available in this account.');
        return array_values(array_unique(array_map('intval', $requested)));
    }

    private function allowedPermissionIds(array $requested): array
    {
        if ($requested === []) {
            return [];
        }

        $allowed = Permission::where('guard_name', 'api')
            ->whereIn('id', $requested)
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        abort_unless(count($requested) === count($allowed), 422, 'One or more permissions are invalid or inactive.');
        return array_values(array_unique($allowed));
    }

    private function ensureAssignable(AccountUser $actor, array $roleIds, array $permissionIds): void
    {
        if ($this->accessPermissions->isAdmin($actor)) {
            return;
        }

        $actorPermissions = collect($this->accessPermissions->permissionNamesFor($actor));
        $rolePermissions = DB::table('role_has_permissions as role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->whereIn('role_permission.role_id', $roleIds)
            ->pluck('permissions.name');
        $requestedPermissions = Permission::whereIn('id', $permissionIds)->pluck('name');
        $allRequested = $rolePermissions->merge($requestedPermissions)->unique()->values();
        abort_unless($allRequested->diff($actorPermissions)->isEmpty(), 403, 'You cannot grant permissions you do not possess.');

        $protectedRole = Role::whereIn('id', $roleIds)->get(['name'])->contains(function (Role $role) {
            return in_array($this->accessPermissions->profileKeyForName((string) $role->name), ['admin', 'super_admin'], true);
        });
        abort_unless(!$protectedRole, 403, 'Only an administrator can assign an administrator role.');
    }

    private function validatedUserData(Request $request, bool $update, ?AccountUser $accountUser = null): array
    {
        $userId = $accountUser?->user_id;
        $rules = [
            'name' => ['required', 'string', 'max:255', Rule::unique('users', 'name')->ignore($userId)],
            'firstname' => ['required', 'string', 'max:255'],
            'lastname' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'cin' => ['nullable', 'string', 'max:255'],
            'birthday' => ['nullable', 'date'],
            'statut' => ['nullable', 'integer', 'in:0,1'],
            'password' => ['nullable', 'string', 'min:8'],
            'password_confirmation' => ['nullable', 'same:password'],
        ];

        return Validator::make($request->all(), $rules)->validate();
    }

    /** @return array{url:string,expires_at:\Carbon\CarbonInterface} */
    private function createActivationToken(AccountUser $actor, AccountUser $target): array
    {
        abort_unless($this->accessPermissions->hasTable('user_activation_tokens'), 503, 'Activation storage is not available.');

        DB::table('user_activation_tokens')->where('account_user_id', $target->id)->whereNull('used_at')->update(['used_at' => now()]);
        $plainToken = Str::random(64);
        $expiresAt = now()->addHours((int) config('access_control.activation_hours', 72));
        DB::table('user_activation_tokens')->insert([
            'account_id' => $actor->account_id,
            'account_user_id' => $target->id,
            'token_hash' => hash('sha256', $plainToken),
            'created_by' => $actor->id,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $frontendUrl = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', config('app.url'))), '/');
        return [
            'url' => $frontendUrl . '/auth/activate?token=' . urlencode($plainToken),
            'expires_at' => $expiresAt,
        ];
    }

    private function ids(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return collect($value)->map(function ($item) {
            if (is_array($item)) {
                return $item['id'] ?? null;
            }
            if (is_object($item)) {
                return $item->id ?? null;
            }
            return $item;
        })->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function syncUserRoles(AccountUser $accountUser, array $roleIds): void
    {
        DB::table('model_has_roles')->where('model_type', AccountUser::class)->where('model_id', $accountUser->id)->delete();
        if ($roleIds !== []) {
            DB::table('model_has_roles')->insert(array_map(fn ($roleId) => [
                'role_id' => $roleId,
                'model_type' => AccountUser::class,
                'model_id' => $accountUser->id,
            ], $roleIds));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function syncUserPermissions(AccountUser $accountUser, array $permissionIds): void
    {
        DB::table('model_has_permissions')->where('model_type', AccountUser::class)->where('model_id', $accountUser->id)->delete();
        if ($permissionIds !== []) {
            DB::table('model_has_permissions')->insert(array_map(fn ($permissionId) => [
                'permission_id' => $permissionId,
                'model_type' => AccountUser::class,
                'model_id' => $accountUser->id,
            ], $permissionIds));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function syncRolePermissions(Role $role, array $permissionIds): void
    {
        DB::table('role_has_permissions')->where('role_id', $role->id)->delete();
        if ($permissionIds !== []) {
            DB::table('role_has_permissions')->insert(array_map(fn ($permissionId) => [
                'permission_id' => $permissionId,
                'role_id' => $role->id,
            ], $permissionIds));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function attachRoleToAccount(Role $role, int $accountId): void
    {
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $role->id,
            'model_type' => Account::class,
            'model_id' => $accountId,
        ], []);
    }

    private function rolePayload(Role $role): array
    {
        $profileKey = $this->accessPermissions->profileKeyForRole($role);
        $profile = $profileKey ? ($this->accessPermissions->profiles()[$profileKey] ?? null) : null;
        return [
            'id' => (int) $role->id,
            'name' => $role->name,
            'statut' => (int) ($role->statut ?? 1),
            'role_type_id' => $role->role_type_id ? (int) $role->role_type_id : null,
            'access_profile' => $role->access_profile ?: $profileKey,
            'template_key' => $role->template_key,
            'source_role_id' => $role->source_role_id ? (int) $role->source_role_id : null,
            'is_template' => (bool) $role->template_key,
            'profile_label' => $profile['label'] ?? null,
            'auto_sync_permissions' => (bool) $role->auto_sync_permissions,
            'permission_ids' => DB::table('role_has_permissions')->where('role_id', $role->id)->pluck('permission_id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    private function batchUserPayloads(
        int $accountId,
        \Illuminate\Support\Collection $accountUsers,
        \Illuminate\Support\Collection $roles,
        \Illuminate\Support\Collection $permissions
    ): \Illuminate\Support\Collection {
        if ($accountUsers->isEmpty()) {
            return collect();
        }

        $auIds = $accountUsers->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        // 1. Direct roles for all account users (1 query)
        $directRoleIdsByAu = DB::table('model_has_roles')
            ->where('model_type', AccountUser::class)
            ->whereIn('model_id', $auIds)
            ->get(['model_id', 'role_id'])
            ->groupBy('model_id')
            ->map(fn ($rows) => $rows->pluck('role_id')->map(fn ($id) => (int) $id)->values()->all());

        // 2. Inherited account-level admin roles (1 query shared across all users)
        $inheritedQuery = DB::table('model_has_roles as inherited_role')
            ->join('roles as inherited', 'inherited.id', '=', 'inherited_role.role_id')
            ->where('inherited_role.model_type', Account::class)
            ->where('inherited_role.model_id', $accountId)
            ->where(function ($query) {
                $query->whereIn('inherited.access_profile', ['admin', 'super_admin'])
                    ->orWhereIn(DB::raw('LOWER(inherited.name)'), ['admin', 'administrateur', 'adminss', 'super-admin', 'super admin', 'owner']);
            });
        if ($this->accessPermissions->hasColumn('roles', 'auto_sync_permissions')) {
            $inheritedQuery->where('inherited.auto_sync_permissions', 1);
        }
        $inheritedRoleIds = $inheritedQuery->pluck('inherited_role.role_id')->map(fn ($id) => (int) $id)->values()->all();

        // 3. Direct permissions for all account users (1 query)
        $directPermIdsByAu = DB::table('model_has_permissions')
            ->where('model_type', AccountUser::class)
            ->whereIn('model_id', $auIds)
            ->get(['model_id', 'permission_id'])
            ->groupBy('model_id')
            ->map(fn ($rows) => $rows->pluck('permission_id')->map(fn ($id) => (int) $id)->values()->all());

        // 4. Effective permissions in constant O(1) queries
        $batchAccess = $this->accessPermissions->batchAccessForAccountUsers($accountId, $accountUsers);

        // 5. Scopes for all account users (1 query)
        $scopesByAu = $this->accessPermissions->hasTable('access_user_scopes')
            ? DB::table('access_user_scopes')
                ->whereIn('account_user_id', $auIds)
                ->get(['account_user_id', 'module', 'scope_type', 'scope_value'])
                ->groupBy('account_user_id')
                ->map(fn ($rows) => $rows->map(function ($scope) {
                    $value = is_string($scope->scope_value) ? json_decode($scope->scope_value, true) : $scope->scope_value;
                    return [
                        'module' => $scope->module,
                        'scope_type' => $scope->scope_type,
                        'scope_value' => $value,
                    ];
                })->values()->all())
            : collect();

        // 6. Overrides for all account users (1 query)
        $overridesByAu = $this->accessPermissions->hasTable('access_permission_overrides')
            ? DB::table('access_permission_overrides as override')
                ->join('permissions', 'permissions.id', '=', 'override.permission_id')
                ->whereIn('override.account_user_id', $auIds)
                ->orderBy('override.id')
                ->get([
                    'override.account_user_id',
                    'override.permission_id',
                    'override.effect',
                    'override.reason',
                    'override.starts_at',
                    'override.ends_at',
                    'permissions.name as permission_name',
                ])
                ->groupBy('account_user_id')
                ->map(fn ($rows) => $rows->map(function ($override) {
                    $item = (array) $override;
                    unset($item['account_user_id']);
                    return $item;
                })->values()->all())
            : collect();

        // Reuse already-loaded roles & permissions maps, fetching any missing IDs/names in 1 batch max
        $rolesById = $roles->keyBy('id');
        $permsById = $permissions->keyBy('id');
        $permIdByName = $permissions->pluck('id', 'name');

        $allReferencedRoleIds = collect($directRoleIdsByAu->all())->flatten()->merge($inheritedRoleIds)->unique()->values();
        $missingRoleIds = $allReferencedRoleIds->diff($rolesById->keys())->values()->all();
        if ($missingRoleIds !== []) {
            Role::whereIn('id', $missingRoleIds)->get(['id', 'name'])->each(fn (Role $r) => $rolesById->put($r->id, $r));
        }

        $allDirectPermIds = collect($directPermIdsByAu->all())->flatten()->unique()->values();
        $missingPermIds = $allDirectPermIds->diff($permsById->keys())->values()->all();
        if ($missingPermIds !== []) {
            Permission::whereIn('id', $missingPermIds)->get(['id', 'name'])->each(function (Permission $p) use ($permsById, $permIdByName) {
                $permsById->put($p->id, $p);
                $permIdByName->put($p->name, $p->id);
            });
        }

        $allEffectiveNames = collect($batchAccess['permissions'])->flatten()->unique()->values();
        $missingPermNames = $allEffectiveNames->diff($permIdByName->keys())->values()->all();
        if ($missingPermNames !== []) {
            Permission::whereIn('name', $missingPermNames)->get(['id', 'name'])->each(fn (Permission $p) => $permIdByName->put($p->name, $p->id));
        }

        return $accountUsers->map(function (AccountUser $accountUser) use (
            $directRoleIdsByAu,
            $inheritedRoleIds,
            $directPermIdsByAu,
            $batchAccess,
            $scopesByAu,
            $overridesByAu,
            $rolesById,
            $permsById,
            $permIdByName
        ) {
            $auId = (int) $accountUser->id;
            $roleIds = collect($directRoleIdsByAu->get($auId, []))
                ->merge($inheritedRoleIds)
                ->unique()
                ->values();
            $directPermissionIds = collect($directPermIdsByAu->get($auId, []))->values();

            $userRoles = $roleIds
                ->map(fn ($id) => $rolesById->get($id))
                ->filter()
                ->map(fn ($role) => ['id' => (int) $role->id, 'name' => $role->name])
                ->values();

            $directPermissions = $directPermissionIds
                ->map(fn ($id) => $permsById->get($id))
                ->filter()
                ->map(fn ($perm) => ['id' => (int) $perm->id, 'name' => $perm->name])
                ->values();

            $effectiveNames = collect($batchAccess['permissions'][$auId] ?? []);
            $effectivePermissionIds = $effectiveNames
                ->map(fn ($name) => $permIdByName->get($name))
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values();
            $effectivePermissions = $effectiveNames->map(fn ($name) => [
                'name' => $name,
                'label' => $this->accessPermissions->metadata($name)['label'],
            ])->values();

            return [
                'id' => $auId,
                'user_id' => (int) $accountUser->user_id,
                'name' => $accountUser->user?->name ?: trim(($accountUser->user?->firstname ?? '') . ' ' . ($accountUser->user?->lastname ?? '')),
                'firstname' => $accountUser->user?->firstname,
                'lastname' => $accountUser->user?->lastname,
                'email' => $accountUser->user?->email,
                'cin' => $accountUser->user?->cin,
                'statut' => (int) $accountUser->statut,
                'roles' => $userRoles,
                'role_ids' => $roleIds->all(),
                'direct_permissions' => $directPermissions,
                'direct_permission_ids' => $directPermissionIds->all(),
                'effective_permissions' => $effectivePermissions,
                'effective_permission_ids' => $effectivePermissionIds->all(),
                'effective_permission_names' => $effectiveNames->all(),
                'scopes' => $scopesByAu->get($auId, []),
                'overrides' => $overridesByAu->get($auId, []),
                'access_version' => (int) ($accountUser->access_version ?? 1),
                'created_at' => $accountUser->user?->created_at,
            ];
        })->values();
    }

    private function userPayload(AccountUser $accountUser, \Illuminate\Support\Collection $rolePermissionIds): array
    {
        $roleIds = DB::table('model_has_roles')->where('model_type', AccountUser::class)->where('model_id', $accountUser->id)->pluck('role_id')->map(fn ($id) => (int) $id)->values();
        $inheritedRoleIds = DB::table('model_has_roles as inherited_role')
            ->join('roles as inherited', 'inherited.id', '=', 'inherited_role.role_id')
            ->where('inherited_role.model_type', Account::class)
            ->where('inherited_role.model_id', $accountUser->account_id)
            ->where(function ($query) {
                $query->whereIn('inherited.access_profile', ['admin', 'super_admin'])
                    ->orWhereIn(DB::raw('LOWER(inherited.name)'), ['admin', 'administrateur', 'adminss', 'super-admin', 'super admin', 'owner']);
            });
        if ($this->accessPermissions->hasColumn('roles', 'auto_sync_permissions')) {
            $inheritedRoleIds->where('inherited.auto_sync_permissions', 1);
        }
        $inheritedRoleIds = $inheritedRoleIds->pluck('inherited_role.role_id')
            ->map(fn ($id) => (int) $id);
        $roleIds = $roleIds->merge($inheritedRoleIds)->unique()->values();
        $directPermissionIds = DB::table('model_has_permissions')->where('model_type', AccountUser::class)->where('model_id', $accountUser->id)->pluck('permission_id')->map(fn ($id) => (int) $id)->values();

        $roles = Role::whereIn('id', $roleIds)->get(['id', 'name'])->map(fn (Role $role) => ['id' => (int) $role->id, 'name' => $role->name])->values();
        $directPermissions = Permission::whereIn('id', $directPermissionIds)->get(['id', 'name'])->map(fn (Permission $permission) => ['id' => (int) $permission->id, 'name' => $permission->name])->values();
        $effectiveAccess = $this->accessPermissions->effectiveAccess($accountUser);
        $effectiveNames = collect($effectiveAccess['permission_names'] ?? []);
        $effectivePermissionIds = Permission::whereIn('name', $effectiveNames)->pluck('id')->map(fn ($id) => (int) $id)->values();
        $effectivePermissions = $effectiveNames->map(fn ($name) => [
            'name' => $name,
            'label' => $this->accessPermissions->metadata($name)['label'],
        ])->values();
        $overrides = $this->accessPermissions->hasTable('access_permission_overrides')
            ? DB::table('access_permission_overrides as override')
                ->join('permissions', 'permissions.id', '=', 'override.permission_id')
                ->where('override.account_user_id', $accountUser->id)
                ->orderBy('override.id')
                ->get([
                    'override.permission_id',
                    'override.effect',
                    'override.reason',
                    'override.starts_at',
                    'override.ends_at',
                    'permissions.name as permission_name',
                ])->map(fn ($override) => (array) $override)->values()->all()
            : [];

        return [
            'id' => (int) $accountUser->id,
            'user_id' => (int) $accountUser->user_id,
            'name' => $accountUser->user?->name ?: trim(($accountUser->user?->firstname ?? '') . ' ' . ($accountUser->user?->lastname ?? '')),
            'firstname' => $accountUser->user?->firstname,
            'lastname' => $accountUser->user?->lastname,
            'email' => $accountUser->user?->email,
            'cin' => $accountUser->user?->cin,
            'statut' => (int) $accountUser->statut,
            'roles' => $roles,
            'role_ids' => $roleIds->all(),
            'direct_permissions' => $directPermissions,
            'direct_permission_ids' => $directPermissionIds->all(),
            'effective_permissions' => $effectivePermissions,
            'effective_permission_ids' => $effectivePermissionIds->all(),
            'effective_permission_names' => $effectiveNames->all(),
            'scopes' => $effectiveAccess['scopes'] ?? [],
            'overrides' => $overrides,
            'access_version' => $effectiveAccess['access_version'] ?? 1,
            'created_at' => $accountUser->user?->created_at,
        ];
    }
}

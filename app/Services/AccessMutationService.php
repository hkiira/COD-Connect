<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Single transactional authority for RBAC & membership mutations.
 *
 * Enforces tenant isolation, reserved admin protection, template immutability,
 * delegation bounds, anti-self-lockout, last-active-admin preservation,
 * access_version bumping, cache invalidation, and redacted audit logging.
 */
class AccessMutationService
{
    public const RESERVED_ADMIN_NAMES = [
        'admin',
        'administrateur',
        'adminss',
        'super-admin',
        'super admin',
        'owner',
    ];

    public const ADMIN_PROFILES = [
        'admin',
        'super_admin',
    ];

    public function __construct(private readonly AccessPermissionService $accessPermissions)
    {
    }

    public function normalizeRoleName(mixed $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    public function isReservedAdminName(mixed $name): bool
    {
        return in_array($this->normalizeRoleName($name), self::RESERVED_ADMIN_NAMES, true);
    }

    public function isAdminProfile(mixed $profile): bool
    {
        return in_array(mb_strtolower(trim((string) $profile)), self::ADMIN_PROFILES, true);
    }

    public function isAdminRole(Role $role): bool
    {
        return $this->isReservedAdminName($role->name)
            || $this->isAdminProfile($role->access_profile);
    }

    public function isProtectedCatalogPermission(string $permissionName): bool
    {
        foreach ($this->accessPermissions->catalog() as $definition) {
            if (($definition['name'] ?? null) === $permissionName) {
                return true;
            }
        }

        return false;
    }

    public function accountRoleIds(int $accountId, array $accountUserIds = []): Collection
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

    public function allowedRoleIds(int $accountId, array $requested): array
    {
        $requested = array_values(array_unique(array_map('intval', $requested)));
        if ($requested === []) {
            return [];
        }

        $allowed = $this->accountRoleIds($accountId);
        abort_unless(
            count($requested) === $allowed->intersect($requested)->count(),
            422,
            'One or more roles are not available in this account.'
        );

        return $requested;
    }

    public function allowedPermissionIds(array $requested): array
    {
        $requested = array_values(array_unique(array_map('intval', $requested)));
        if ($requested === []) {
            return [];
        }

        $allowed = Permission::where('guard_name', 'api')
            ->whereIn('id', $requested)
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        abort_unless(
            count($requested) === count($allowed),
            422,
            'One or more permissions are invalid or inactive.'
        );

        return array_values(array_unique($allowed));
    }

    public function ensureAssignable(AccountUser $actor, array $roleIds, array $permissionIds): void
    {
        if ($this->accessPermissions->isAdmin($actor)) {
            return;
        }

        $actorPermissions = collect($this->accessPermissions->permissionNamesFor($actor));
        $rolePermissions = $roleIds !== []
            ? DB::table('role_has_permissions as role_permission')
                ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                ->whereIn('role_permission.role_id', $roleIds)
                ->pluck('permissions.name')
            : collect();
        $requestedPermissions = $permissionIds !== []
            ? Permission::whereIn('id', $permissionIds)->pluck('name')
            : collect();
        $allRequested = $rolePermissions->merge($requestedPermissions)->unique()->values();
        abort_unless(
            $allRequested->diff($actorPermissions)->isEmpty(),
            403,
            'You cannot grant permissions you do not possess.'
        );

        if ($roleIds !== []) {
            $hasAdminRole = Role::whereIn('id', $roleIds)->get(['name', 'access_profile'])->contains(function (Role $role) {
                return $this->isReservedAdminName($role->name)
                    || $this->isAdminProfile($role->access_profile)
                    || $this->isAdminProfile($this->accessPermissions->profileKeyForName((string) $role->name));
            });
            abort_unless(!$hasAdminRole, 403, 'Only an administrator can assign an administrator role.');
        }
    }

    /**
     * Safeguard #4: A non-admin actor (even with users.manage) cannot modify,
     * change roles/permissions/overrides/scopes of, or deactivate an admin.
     */
    public function assertActorCanMutateTarget(AccountUser $actor, AccountUser $target): void
    {
        if ($this->accessPermissions->isAdmin($target) && !$this->accessPermissions->isAdmin($actor)) {
            abort(403, 'Only an administrator can modify an administrator account.');
        }
    }

    /**
     * Safeguard #4: An actor cannot deactivate their own membership.
     */
    public function assertNotSelfDeactivation(AccountUser $actor, AccountUser $target, ?int $newStatut): void
    {
        if ((int) $target->id === (int) $actor->id && $newStatut === 0) {
            abort(422, 'You cannot deactivate your own account.');
        }
    }

    /**
     * Safeguard #4: Ensure the account retains at least one active admin membership.
     *
     * @param  array<int, int>|null  $newDirectRoleIds  Null when roles are unchanged.
     */
    public function assertAccountKeepsActiveAdmin(
        int $accountId,
        AccountUser $target,
        ?int $newStatut = null,
        ?array $newDirectRoleIds = null,
    ): void {
        if ((int) $target->statut !== 1 || !$this->accessPermissions->isAdmin($target)) {
            return;
        }

        $effectiveNewStatut = $newStatut ?? (int) $target->statut;
        $targetStaysAdmin = true;

        if ($effectiveNewStatut !== 1) {
            $targetStaysAdmin = false;
        } elseif ($newDirectRoleIds !== null) {
            $targetStaysAdmin = $this->roleSetGrantsAdmin($accountId, $newDirectRoleIds);
        }

        if ($targetStaysAdmin) {
            return;
        }

        $otherActiveUsers = AccountUser::query()
            ->where('account_id', $accountId)
            ->where('statut', 1)
            ->where('id', '!=', $target->id)
            ->get();

        if ($otherActiveUsers->isEmpty()) {
            abort(422, 'Cannot remove or deactivate the last active administrator in this account.');
        }

        $batch = $this->accessPermissions->batchAccessForAccountUsers($accountId, $otherActiveUsers);
        $hasOtherAdmin = in_array(true, $batch['admins'], true);
        if (!$hasOtherAdmin) {
            abort(422, 'Cannot remove or deactivate the last active administrator in this account.');
        }
    }

    private function roleSetGrantsAdmin(int $accountId, array $directRoleIds): bool
    {
        $hasAutoSync = $this->accessPermissions->hasColumn('roles', 'auto_sync_permissions');
        $hasAccessProfile = $this->accessPermissions->hasColumn('roles', 'access_profile');

        $accountAdminExists = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', Account::class)
            ->where('model_has_roles.model_id', $accountId)
            ->where('roles.guard_name', 'api')
            ->where(fn ($q) => $q->whereNull('roles.statut')->orWhere('roles.statut', 1))
            ->when($hasAutoSync, fn ($q) => $q->where('roles.auto_sync_permissions', 1))
            ->where(function ($q) use ($hasAccessProfile) {
                $q->whereIn(DB::raw('LOWER(roles.name)'), self::RESERVED_ADMIN_NAMES);
                if ($hasAccessProfile) {
                    $q->orWhereIn('roles.access_profile', self::ADMIN_PROFILES);
                }
            })
            ->exists();

        if ($accountAdminExists) {
            return true;
        }

        if ($directRoleIds === []) {
            return false;
        }

        return Role::query()
            ->whereIn('id', $directRoleIds)
            ->where('guard_name', 'api')
            ->where(fn ($q) => $q->whereNull('statut')->orWhere('statut', 1))
            ->get()
            ->contains(function (Role $role) use ($hasAutoSync) {
                $autoSync = !$hasAutoSync || (bool) ($role->auto_sync_permissions ?? false);
                return $autoSync && $this->isAdminRole($role);
            });
    }

    // -------------------------------------------------------------------------
    // Role mutations
    // -------------------------------------------------------------------------

    public function createRole(
        AccountUser $actor,
        array $attributes,
        array $permissionIds,
        bool $attachToAccount = true,
        bool $syncDefaults = false,
        bool $blockAdminPromotion = true,
    ): Role {
        $accountId = (int) $actor->account_id;
        $name = trim((string) ($attributes['name'] ?? ''));
        $profile = isset($attributes['access_profile']) && is_string($attributes['access_profile']) && trim($attributes['access_profile']) !== ''
            ? mb_strtolower(trim($attributes['access_profile']))
            : null;
        $autoSync = (bool) ($attributes['auto_sync_permissions'] ?? false);

        if ($blockAdminPromotion) {
            if ($this->isReservedAdminName($name)) {
                throw ValidationException::withMessages(['name' => ['Reserved administrator role name cannot be used.']]);
            }
            if ($profile !== null && $this->isAdminProfile($profile)) {
                throw ValidationException::withMessages(['access_profile' => ['Cannot assign an administrator profile to a custom role.']]);
            }
        }

        if ($attachToAccount && $autoSync && ($this->isReservedAdminName($name) || ($profile !== null && $this->isAdminProfile($profile)))) {
            throw ValidationException::withMessages([
                'access_profile' => ['An auto-synced administrator role cannot be attached at the account level.'],
            ]);
        }

        $permissionIds = $this->allowedPermissionIds($permissionIds);
        $this->ensureAssignable($actor, [], $permissionIds);

        return DB::transaction(function () use ($actor, $accountId, $attributes, $name, $profile, $autoSync, $permissionIds, $attachToAccount, $syncDefaults) {
            $role = Role::create([
                'name' => $name,
                'guard_name' => 'api',
                'statut' => isset($attributes['statut']) ? (int) $attributes['statut'] : 1,
                'role_type_id' => $attributes['role_type_id'] ?? null,
                'access_profile' => $autoSync ? $profile : null,
                'auto_sync_permissions' => $autoSync,
                'template_key' => null,
                'source_role_id' => $attributes['source_role_id'] ?? null,
            ]);

            if ($attachToAccount) {
                $this->attachRoleToAccount($role, $accountId);
            }

            $this->syncRolePermissions($role, $permissionIds);

            if ($syncDefaults && $autoSync && $profile) {
                $this->accessPermissions->syncRoleDefaults($role);
            }

            $this->bumpAccountAccessVersions($accountId);
            $this->audit($actor, 'role.created', 'Role', (int) $role->id, null, $this->snapshotRole($role));

            return $role;
        });
    }

    public function updateRole(
        AccountUser $actor,
        Role $role,
        array $attributes,
        ?array $replacePermissionIds = null,
        array $grantPermissionIds = [],
        array $revokePermissionIds = [],
        bool $blockAdminRoleEdit = false,
        bool $blockAdminPromotion = true,
    ): Role {
        abort_if(!empty($role->template_key), 422, 'Standard roles must be customized before editing.');
        if ($blockAdminRoleEdit && $this->isAdminRole($role)) {
            abort(422, 'System administrator roles cannot be modified here.');
        }

        $newName = array_key_exists('name', $attributes) ? trim((string) $attributes['name']) : (string) $role->name;
        $newProfile = array_key_exists('access_profile', $attributes)
            ? (is_string($attributes['access_profile']) && trim($attributes['access_profile']) !== '' ? mb_strtolower(trim($attributes['access_profile'])) : null)
            : $role->access_profile;
        $newAutoSync = array_key_exists('auto_sync_permissions', $attributes)
            ? (bool) $attributes['auto_sync_permissions']
            : (bool) $role->auto_sync_permissions;

        if ($blockAdminPromotion) {
            if ($this->isReservedAdminName($newName)) {
                throw ValidationException::withMessages(['name' => ['Reserved administrator role name cannot be used.']]);
            }
            if ($newProfile !== null && $this->isAdminProfile($newProfile)) {
                throw ValidationException::withMessages(['access_profile' => ['Cannot assign an administrator profile to a custom role.']]);
            }
        }

        $isAttachedToAccount = DB::table('model_has_roles')
            ->where('model_type', Account::class)
            ->where('role_id', $role->id)
            ->exists();
        if ($isAttachedToAccount && $newAutoSync && ($this->isReservedAdminName($newName) || ($newProfile !== null && $this->isAdminProfile($newProfile)))) {
            throw ValidationException::withMessages([
                'access_profile' => ['An auto-synced administrator role cannot remain attached at the account level.'],
            ]);
        }

        if ($replacePermissionIds !== null) {
            $replacePermissionIds = $this->allowedPermissionIds($replacePermissionIds);
            $this->ensureAssignable($actor, [], $replacePermissionIds);
        }
        if ($grantPermissionIds !== []) {
            $grantPermissionIds = $this->allowedPermissionIds($grantPermissionIds);
            $this->ensureAssignable($actor, [], $grantPermissionIds);
        }

        $before = $this->snapshotRole($role);

        return DB::transaction(function () use ($actor, $role, $attributes, $replacePermissionIds, $grantPermissionIds, $revokePermissionIds, $before) {
            if ($replacePermissionIds !== null) {
                $this->syncRolePermissions($role, $replacePermissionIds);
            }
            if ($grantPermissionIds !== []) {
                $permissions = Permission::where('guard_name', 'api')->whereIn('id', $grantPermissionIds)->get();
                foreach ($permissions as $permission) {
                    $role->givePermissionTo($permission);
                }
            }
            if ($revokePermissionIds !== []) {
                $permissions = Permission::where('guard_name', 'api')->whereIn('id', $revokePermissionIds)->get();
                foreach ($permissions as $permission) {
                    $role->revokePermissionTo($permission);
                }
            }

            if ($attributes !== []) {
                $role->update($attributes);
            }

            $fresh = $role->fresh();
            $this->bumpRoleUsers($fresh);
            $this->audit($actor, 'role.updated', 'Role', (int) $fresh->id, $before, $this->snapshotRole($fresh));

            return $fresh;
        });
    }

    public function customizeRole(AccountUser $actor, Role $template): Role
    {
        $accountId = (int) $actor->account_id;
        $existing = Role::query()
            ->where('source_role_id', $template->id)
            ->whereIn('id', $this->accountRoleIds($accountId))
            ->first();
        if ($existing) {
            return $existing;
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
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->ensureAssignable($actor, [], $permissionIds);

        return DB::transaction(function () use ($actor, $accountId, $template, $name, $permissionIds) {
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

            $this->attachRoleToAccount($role, $accountId);
            $this->bumpAccountAccessVersions($accountId);
            $this->audit($actor, 'role.customized', 'Role', (int) $role->id, ['source_role_id' => (int) $template->id], $this->snapshotRole($role));

            return $role;
        });
    }

    public function deleteRole(AccountUser $actor, Role $role): void
    {
        if (!empty($role->template_key) || $this->isAdminRole($role)) {
            abort(422, 'Standard or system roles cannot be deleted.');
        }

        $before = $this->snapshotRole($role);
        $roleId = (int) $role->id;

        DB::transaction(function () use ($actor, $role, $before, $roleId) {
            $this->bumpRoleUsers($role);
            $role->delete();
            $this->bumpAccountAccessVersions((int) $actor->account_id);
            $this->audit($actor, 'role.deleted', 'Role', $roleId, $before, null);
        });
    }

    // -------------------------------------------------------------------------
    // Permission mutations
    // -------------------------------------------------------------------------

    public function createPermission(
        AccountUser $actor,
        array $attributes,
        array $assignRoleIds = [],
    ): Permission {
        $accountId = (int) $actor->account_id;
        $roleIds = $this->allowedRoleIds($accountId, $assignRoleIds);

        if ($roleIds !== []) {
            $roles = Role::whereIn('id', $roleIds)->where('guard_name', 'api')->get();
            foreach ($roles as $role) {
                abort_if(!empty($role->template_key), 422, 'Standard role templates cannot be modified.');
                abort_if($this->isAdminRole($role), 422, 'System administrator roles cannot be modified here.');
            }
        }

        return DB::transaction(function () use ($actor, $accountId, $attributes, $roleIds) {
            $permission = Permission::create([
                'name' => trim((string) $attributes['name']),
                'guard_name' => 'api',
                'statut' => isset($attributes['statut']) ? (int) $attributes['statut'] : 1,
                'permission_type_id' => $attributes['permission_type_id'] ?? null,
                'default_profiles' => array_values(array_unique($attributes['default_profiles'] ?? [])),
            ]);

            if ($roleIds !== []) {
                $this->ensureAssignable($actor, [], [(int) $permission->id]);
                $roles = Role::whereIn('id', $roleIds)->where('guard_name', 'api')->get();
                foreach ($roles as $role) {
                    $role->givePermissionTo($permission);
                }
            }

            $this->accessPermissions->syncNewPermission($permission, $accountId);
            $this->bumpAccountAccessVersions($accountId);
            $this->audit($actor, 'permission.created', 'Permission', (int) $permission->id, null, [
                'id' => (int) $permission->id,
                'name' => $permission->name,
                'statut' => (int) ($permission->statut ?? 1),
                'permission_type_id' => $permission->permission_type_id ? (int) $permission->permission_type_id : null,
                'default_profiles' => $permission->default_profiles ?? [],
                'role_ids' => $roleIds,
            ]);

            return $permission;
        });
    }

    public function updatePermission(
        AccountUser $actor,
        Permission $permission,
        array $attributes,
        array $rolesToActive = [],
        array $rolesToInactive = [],
    ): Permission {
        $accountId = (int) $actor->account_id;
        $activeRoleIds = $this->allowedRoleIds($accountId, $rolesToActive);
        $inactiveRoleIds = $this->allowedRoleIds($accountId, $rolesToInactive);
        $touchedRoleIds = array_values(array_unique(array_merge($activeRoleIds, $inactiveRoleIds)));

        if ($touchedRoleIds !== []) {
            $roles = Role::whereIn('id', $touchedRoleIds)->where('guard_name', 'api')->get();
            foreach ($roles as $role) {
                abort_if(!empty($role->template_key), 422, 'Standard role templates cannot be modified.');
                abort_if($this->isAdminRole($role), 422, 'System administrator roles cannot be modified here.');
            }
        }

        if ($activeRoleIds !== []) {
            $this->ensureAssignable($actor, [], [(int) $permission->id]);
        }

        $before = [
            'id' => (int) $permission->id,
            'name' => $permission->name,
            'statut' => (int) ($permission->statut ?? 1),
            'permission_type_id' => $permission->permission_type_id ? (int) $permission->permission_type_id : null,
            'default_profiles' => $permission->default_profiles ?? [],
        ];

        return DB::transaction(function () use ($actor, $accountId, $permission, $attributes, $activeRoleIds, $inactiveRoleIds, $before) {
            if ($inactiveRoleIds !== []) {
                $roles = Role::whereIn('id', $inactiveRoleIds)->where('guard_name', 'api')->get();
                foreach ($roles as $role) {
                    $role->revokePermissionTo($permission);
                }
            }
            if ($activeRoleIds !== []) {
                $roles = Role::whereIn('id', $activeRoleIds)->where('guard_name', 'api')->get();
                foreach ($roles as $role) {
                    $role->givePermissionTo($permission);
                }
            }

            if ($attributes !== []) {
                $safe = collect($attributes)->only(['name', 'statut', 'permission_type_id', 'default_profiles'])->all();
                if ($safe !== []) {
                    $safe['guard_name'] = 'api';
                    $permission->update($safe);
                }
            }

            $fresh = $permission->fresh();
            $this->bumpAccountAccessVersions($accountId);
            $this->audit($actor, 'permission.updated', 'Permission', (int) $fresh->id, $before, [
                'id' => (int) $fresh->id,
                'name' => $fresh->name,
                'statut' => (int) ($fresh->statut ?? 1),
                'permission_type_id' => $fresh->permission_type_id ? (int) $fresh->permission_type_id : null,
                'default_profiles' => $fresh->default_profiles ?? [],
                'roles_added' => $activeRoleIds,
                'roles_removed' => $inactiveRoleIds,
            ]);

            return $fresh;
        });
    }

    public function deletePermission(AccountUser $actor, Permission $permission): void
    {
        if ($this->isProtectedCatalogPermission((string) $permission->name)) {
            abort(422, 'Built-in catalog permissions cannot be deleted.');
        }

        $before = [
            'id' => (int) $permission->id,
            'name' => $permission->name,
            'statut' => (int) ($permission->statut ?? 1),
        ];
        $permissionId = (int) $permission->id;

        DB::transaction(function () use ($actor, $permission, $before, $permissionId) {
            $permission->delete();
            $this->bumpAccountAccessVersions((int) $actor->account_id);
            $this->audit($actor, 'permission.deleted', 'Permission', $permissionId, $before, null);
        });
    }

    // -------------------------------------------------------------------------
    // User / Membership mutations
    // -------------------------------------------------------------------------

    public function createUserMembership(
        AccountUser $actor,
        array $data,
        array $roleIds,
        array $permissionIds,
        bool $hasPassword,
    ): AccountUser {
        $accountId = (int) $actor->account_id;
        $roleIds = $this->allowedRoleIds($accountId, $roleIds);
        $permissionIds = $this->allowedPermissionIds($permissionIds);
        $this->ensureAssignable($actor, $roleIds, $permissionIds);

        return DB::transaction(function () use ($actor, $accountId, $data, $roleIds, $permissionIds, $hasPassword) {
            $user = User::create([
                'code' => $data['code'] ?? null,
                'name' => $data['name'],
                'firstname' => $data['firstname'],
                'lastname' => $data['lastname'],
                'email' => $data['email'],
                'cin' => $data['cin'] ?? null,
                'birthday' => $data['birthday'] ?? null,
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

            $accountUser->load('user:id,code,name,firstname,lastname,email,cin,statut,created_at');
            $this->audit($actor, 'user.created', 'AccountUser', (int) $accountUser->id, null, [
                'id' => (int) $accountUser->id,
                'user_id' => (int) $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'statut' => (int) $accountUser->statut,
                'role_ids' => $roleIds,
                'direct_permission_ids' => $permissionIds,
            ]);

            return $accountUser;
        });
    }

    public function updateUserMembership(
        AccountUser $actor,
        AccountUser $target,
        array $userData,
        ?int $newStatut,
        ?array $replaceRoleIds = null,
        ?array $replacePermissionIds = null,
        array $rolesToActive = [],
        array $rolesToInactive = [],
        array $permissionsToActive = [],
        array $permissionsToInactive = [],
    ): AccountUser {
        $accountId = (int) $actor->account_id;

        $this->assertActorCanMutateTarget($actor, $target);
        $this->assertNotSelfDeactivation($actor, $target, $newStatut);

        $computedNextRoleIds = null;
        if ($replaceRoleIds !== null) {
            $replaceRoleIds = $this->allowedRoleIds($accountId, $replaceRoleIds);
            $this->ensureAssignable($actor, $replaceRoleIds, []);
            $computedNextRoleIds = $replaceRoleIds;
        } elseif ($rolesToActive !== [] || $rolesToInactive !== []) {
            $activeRoleIds = $this->allowedRoleIds($accountId, $rolesToActive);
            $inactiveRoleIds = $this->allowedRoleIds($accountId, $rolesToInactive);
            $this->ensureAssignable($actor, $activeRoleIds, []);
            $currentRoleIds = DB::table('model_has_roles')
                ->where('model_type', AccountUser::class)
                ->where('model_id', $target->id)
                ->pluck('role_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $computedNextRoleIds = array_values(array_unique(array_merge(
                array_diff($currentRoleIds, $inactiveRoleIds),
                $activeRoleIds
            )));
            $rolesToActive = $activeRoleIds;
            $rolesToInactive = $inactiveRoleIds;
        }

        if ($replacePermissionIds !== null) {
            $replacePermissionIds = $this->allowedPermissionIds($replacePermissionIds);
            $this->ensureAssignable($actor, [], $replacePermissionIds);
        } elseif ($permissionsToActive !== [] || $permissionsToInactive !== []) {
            $permissionsToActive = $this->allowedPermissionIds($permissionsToActive);
            $permissionsToInactive = $this->allowedPermissionIds($permissionsToInactive);
            $this->ensureAssignable($actor, [], $permissionsToActive);
        }

        $this->assertAccountKeepsActiveAdmin($accountId, $target, $newStatut, $computedNextRoleIds);

        $before = $this->snapshotMembership($target);

        return DB::transaction(function () use (
            $actor,
            $target,
            $userData,
            $newStatut,
            $replaceRoleIds,
            $replacePermissionIds,
            $rolesToActive,
            $rolesToInactive,
            $permissionsToActive,
            $permissionsToInactive,
            $before
        ) {
            if ($userData !== []) {
                if (!empty($userData['password'])) {
                    $userData['password'] = Hash::make($userData['password']);
                } else {
                    unset($userData['password']);
                }
                $target->user->update($userData);
            }

            if ($newStatut !== null) {
                $target->update(['statut' => $newStatut]);
            }

            if ($replaceRoleIds !== null) {
                $this->syncUserRoles($target, $replaceRoleIds);
            } else {
                if ($rolesToInactive !== []) {
                    DB::table('model_has_roles')
                        ->where('model_type', AccountUser::class)
                        ->where('model_id', $target->id)
                        ->whereIn('role_id', $rolesToInactive)
                        ->delete();
                }
                if ($rolesToActive !== []) {
                    foreach ($rolesToActive as $roleId) {
                        DB::table('model_has_roles')->updateOrInsert([
                            'role_id' => $roleId,
                            'model_type' => AccountUser::class,
                            'model_id' => $target->id,
                        ], []);
                    }
                }
            }

            if ($replacePermissionIds !== null) {
                $this->syncUserPermissions($target, $replacePermissionIds);
            } else {
                if ($permissionsToInactive !== []) {
                    DB::table('model_has_permissions')
                        ->where('model_type', AccountUser::class)
                        ->where('model_id', $target->id)
                        ->whereIn('permission_id', $permissionsToInactive)
                        ->delete();
                }
                if ($permissionsToActive !== []) {
                    foreach ($permissionsToActive as $permissionId) {
                        DB::table('model_has_permissions')->updateOrInsert([
                            'permission_id' => $permissionId,
                            'model_type' => AccountUser::class,
                            'model_id' => $target->id,
                        ], []);
                    }
                }
            }

            $fresh = $target->fresh()->load('user:id,code,name,firstname,lastname,email,cin,statut,created_at');
            $this->bumpAccessVersion($fresh);
            $this->audit($actor, 'user.updated', 'AccountUser', (int) $fresh->id, $before, $this->snapshotMembership($fresh));

            return $fresh;
        });
    }

    public function deactivateUserMembership(AccountUser $actor, AccountUser $target): User
    {
        $accountId = (int) $actor->account_id;

        $this->assertActorCanMutateTarget($actor, $target);
        $this->assertNotSelfDeactivation($actor, $target, 0);
        $this->assertAccountKeepsActiveAdmin($accountId, $target, 0, null);

        $before = $this->snapshotMembership($target);

        return DB::transaction(function () use ($actor, $target, $before) {
            $target->update(['statut' => 0]);
            $user = User::findOrFail($target->user_id);
            if (!$user->accountUsers()->where('statut', 1)->exists()) {
                $user->update(['statut' => 0]);
            }

            $fresh = $target->fresh()->load('user');
            $this->bumpAccessVersion($fresh);
            $this->audit($actor, 'user.deactivated', 'AccountUser', (int) $target->id, $before, $this->snapshotMembership($fresh));

            return $user;
        });
    }

    // -------------------------------------------------------------------------
    // Overrides & Scopes
    // -------------------------------------------------------------------------

    public function upsertOverride(
        AccountUser $actor,
        AccountUser $target,
        Permission $permission,
        string $effect,
        ?string $reason,
        ?string $startsAtDb,
        ?string $endsAtDb,
    ): array {
        $this->assertActorCanMutateTarget($actor, $target);

        if ((int) $target->id === (int) $actor->id
            && $effect === 'deny'
            && in_array((string) $permission->name, ['users.manage', 'roles.manage', 'permissions.manage'], true)) {
            abort(422, 'You cannot remove your own access-management capability.');
        }

        if (!$this->accessPermissions->isAdmin($actor)
            && $effect === 'allow'
            && !$this->accessPermissions->can($actor, (string) $permission->name)) {
            abort(403, 'You cannot grant a permission you do not possess.');
        }

        abort_unless(
            $this->accessPermissions->hasTable('access_permission_overrides'),
            503,
            'Access override storage is not available.'
        );

        return DB::transaction(function () use ($actor, $target, $permission, $effect, $reason, $startsAtDb, $endsAtDb) {
            $existing = DB::table('access_permission_overrides')
                ->where('account_user_id', $target->id)
                ->where('permission_id', $permission->id)
                ->first();

            $before = $existing ? [
                'permission_id' => (int) $existing->permission_id,
                'permission_name' => (string) $permission->name,
                'effect' => (string) $existing->effect,
                'reason' => $existing->reason,
                'starts_at' => $this->formatOverrideTimestamp($existing->starts_at),
                'ends_at' => $this->formatOverrideTimestamp($existing->ends_at),
            ] : null;

            $now = now();
            DB::table('access_permission_overrides')->updateOrInsert(
                ['account_user_id' => $target->id, 'permission_id' => $permission->id],
                [
                    'account_id' => $actor->account_id,
                    'effect' => $effect,
                    'reason' => $reason,
                    'created_by' => $actor->id,
                    'starts_at' => $startsAtDb,
                    'ends_at' => $endsAtDb,
                    'updated_at' => $now,
                    'created_at' => $existing?->created_at ?? $now,
                ]
            );

            $after = [
                'permission_id' => (int) $permission->id,
                'permission_name' => (string) $permission->name,
                'effect' => $effect,
                'reason' => $reason,
                'starts_at' => $this->formatOverrideTimestamp($startsAtDb),
                'ends_at' => $this->formatOverrideTimestamp($endsAtDb),
            ];

            $this->bumpAccessVersion($target);
            $this->audit($actor, 'permission.override.updated', 'AccountUser', (int) $target->id, $before, $after, $reason);

            return $this->accessPermissions->effectiveAccess($target->fresh());
        });
    }

    public function deleteOverride(AccountUser $actor, AccountUser $target, int $permissionId): array
    {
        $this->assertActorCanMutateTarget($actor, $target);
        abort_unless(
            $this->accessPermissions->hasTable('access_permission_overrides'),
            503,
            'Access override storage is not available.'
        );

        return DB::transaction(function () use ($actor, $target, $permissionId) {
            $existing = DB::table('access_permission_overrides')
                ->where('account_user_id', $target->id)
                ->where('permission_id', $permissionId)
                ->first();

            $permName = Permission::whereKey($permissionId)->value('name');
            $before = $existing ? [
                'permission_id' => (int) $existing->permission_id,
                'permission_name' => $permName,
                'effect' => (string) $existing->effect,
                'reason' => $existing->reason,
                'starts_at' => $this->formatOverrideTimestamp($existing->starts_at),
                'ends_at' => $this->formatOverrideTimestamp($existing->ends_at),
            ] : ['permission_id' => $permissionId];

            DB::table('access_permission_overrides')
                ->where('account_user_id', $target->id)
                ->where('permission_id', $permissionId)
                ->delete();

            $this->bumpAccessVersion($target);
            $this->audit($actor, 'permission.override.deleted', 'AccountUser', (int) $target->id, $before, null);

            return $this->accessPermissions->effectiveAccess($target->fresh());
        });
    }

    public function updateScope(
        AccountUser $actor,
        AccountUser $target,
        string $module,
        string $scopeType,
        array $scopeValue,
    ): array {
        $this->assertActorCanMutateTarget($actor, $target);
        abort_unless(
            $this->accessPermissions->hasTable('access_user_scopes'),
            503,
            'Access scope storage is not available.'
        );

        if ($scopeType === 'warehouses') {
            foreach ($scopeValue as $rawId) {
                if (!is_numeric($rawId) || (int) $rawId <= 0 || (string) (int) $rawId !== trim((string) $rawId)) {
                    throw ValidationException::withMessages([
                        'scope_value' => ['Every warehouse ID must be a valid positive integer.'],
                    ]);
                }
            }
            $normalizedValue = array_values(array_unique(array_map('intval', $scopeValue)));
            if ($normalizedValue !== []) {
                $validCount = Warehouse::query()
                    ->where('account_id', (int) $actor->account_id)
                    ->where('warehouse_type_id', 1)
                    ->whereNull('deleted_at')
                    ->where(fn ($q) => $q->whereNull('statut')->orWhere('statut', 1))
                    ->whereIn('id', $normalizedValue)
                    ->count();
                if ($validCount !== count($normalizedValue)) {
                    throw ValidationException::withMessages([
                        'scope_value' => ['One or more selected warehouses are invalid, inactive, or outside this account.'],
                    ]);
                }
            }
        } else {
            $normalizedValue = [];
        }

        return DB::transaction(function () use ($actor, $target, $module, $scopeType, $normalizedValue) {
            $existing = DB::table('access_user_scopes')
                ->where('account_user_id', $target->id)
                ->where('module', $module)
                ->first();

            $before = $existing ? [
                'module' => (string) $existing->module,
                'scope_type' => (string) $existing->scope_type,
                'scope_value' => is_string($existing->scope_value)
                    ? (json_decode($existing->scope_value, true) ?? [])
                    : ($existing->scope_value ?? []),
            ] : null;

            $now = now();
            DB::table('access_user_scopes')->updateOrInsert(
                ['account_user_id' => $target->id, 'module' => $module],
                [
                    'account_id' => $actor->account_id,
                    'scope_type' => $scopeType,
                    'scope_value' => json_encode($normalizedValue),
                    'created_by' => $actor->id,
                    'updated_at' => $now,
                    'created_at' => $existing?->created_at ?? $now,
                ]
            );

            $after = [
                'module' => $module,
                'scope_type' => $scopeType,
                'scope_value' => $normalizedValue,
            ];

            $this->bumpAccessVersion($target);
            $this->audit($actor, 'scope.updated', 'AccountUser', (int) $target->id, $before, $after);

            return $this->accessPermissions->effectiveAccess($target->fresh());
        });
    }

    public function syncDefaults(AccountUser $actor, ?int $roleId = null): int
    {
        $accountId = (int) $actor->account_id;
        return DB::transaction(function () use ($actor, $accountId, $roleId) {
            $count = $this->accessPermissions->syncAllRoles($roleId, $accountId);
            $this->bumpAccountAccessVersions($accountId);
            $this->audit($actor, 'role.defaults.synced', 'Account', $accountId, null, [
                'role_id' => $roleId,
                'synchronized_roles' => $count,
            ]);
            return $count;
        });
    }

    // -------------------------------------------------------------------------
    // Helpers: Cache, Version, Pivot, Audit, Redaction, Timestamps
    // -------------------------------------------------------------------------

    public function bumpAccessVersion(AccountUser $accountUser): void
    {
        if ($this->accessPermissions->hasColumn('account_user', 'access_version')) {
            $accountUser->increment('access_version');
        }
        $this->accessPermissions->forgetRequestCache($accountUser);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function bumpRoleUsers(Role $role): void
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
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function bumpAccountAccessVersions(int $accountId): void
    {
        if ($this->accessPermissions->hasColumn('account_user', 'access_version')) {
            AccountUser::where('account_id', $accountId)->increment('access_version');
        }
        $this->accessPermissions->forgetRequestCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function attachRoleToAccount(Role $role, int $accountId): void
    {
        if ((bool) ($role->auto_sync_permissions ?? false) && $this->isAdminRole($role)) {
            throw ValidationException::withMessages([
                'access_profile' => ['An auto-synced administrator role cannot be attached at the account level.'],
            ]);
        }

        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $role->id,
            'model_type' => Account::class,
            'model_id' => $accountId,
        ], []);
    }

    public function syncUserRoles(AccountUser $accountUser, array $roleIds): void
    {
        DB::table('model_has_roles')
            ->where('model_type', AccountUser::class)
            ->where('model_id', $accountUser->id)
            ->delete();
        if ($roleIds !== []) {
            DB::table('model_has_roles')->insert(array_map(fn ($roleId) => [
                'role_id' => $roleId,
                'model_type' => AccountUser::class,
                'model_id' => $accountUser->id,
            ], $roleIds));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function syncUserPermissions(AccountUser $accountUser, array $permissionIds): void
    {
        DB::table('model_has_permissions')
            ->where('model_type', AccountUser::class)
            ->where('model_id', $accountUser->id)
            ->delete();
        if ($permissionIds !== []) {
            DB::table('model_has_permissions')->insert(array_map(fn ($permissionId) => [
                'permission_id' => $permissionId,
                'model_type' => AccountUser::class,
                'model_id' => $accountUser->id,
            ], $permissionIds));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function syncRolePermissions(Role $role, array $permissionIds): void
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

    public function audit(
        AccountUser $actor,
        string $action,
        ?string $subjectType,
        ?int $subjectId,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): void {
        if (!$this->accessPermissions->hasTable('access_audit_logs')) {
            return;
        }

        $safeBefore = $before !== null ? self::redactSensitive($before) : null;
        $safeAfter = $after !== null ? self::redactSensitive($after) : null;

        DB::table('access_audit_logs')->insert([
            'account_id' => $actor->account_id,
            'actor_account_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'before' => $safeBefore !== null ? json_encode($safeBefore) : null,
            'after' => $safeAfter !== null ? json_encode($safeAfter) : null,
            'reason' => $reason,
            'ip_address' => app()->bound('request') ? request()->ip() : null,
            'user_agent' => app()->bound('request') ? request()->userAgent() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function redactSensitive(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/password|token|secret|activation_url/i', $key)) {
                $result[$key] = '[REDACTED]';
            } elseif (is_array($item)) {
                $result[$key] = self::redactSensitive($item);
            } else {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    public function parseOverrideTimestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $raw = trim((string) $value);
        $appTz = config('app.timezone') ?: 'UTC';
        $hasOffset = (bool) preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $raw);
        $carbon = $hasOffset
            ? Carbon::parse($raw)->setTimezone($appTz)
            : Carbon::parse($raw, 'Africa/Casablanca')->setTimezone($appTz);

        return $carbon->toDateTimeString();
    }

    public function formatOverrideTimestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value, config('app.timezone') ?: 'UTC')->toIso8601String();
    }

    private function snapshotRole(Role $role): array
    {
        return [
            'id' => (int) $role->id,
            'name' => $role->name,
            'statut' => (int) ($role->statut ?? 1),
            'role_type_id' => $role->role_type_id ? (int) $role->role_type_id : null,
            'access_profile' => $role->access_profile,
            'auto_sync_permissions' => (bool) ($role->auto_sync_permissions ?? false),
            'template_key' => $role->template_key,
            'source_role_id' => $role->source_role_id ? (int) $role->source_role_id : null,
            'permission_ids' => DB::table('role_has_permissions')
                ->where('role_id', $role->id)
                ->pluck('permission_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
        ];
    }

    private function snapshotMembership(AccountUser $accountUser): array
    {
        $roleIds = DB::table('model_has_roles')
            ->where('model_type', AccountUser::class)
            ->where('model_id', $accountUser->id)
            ->pluck('role_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $permissionIds = DB::table('model_has_permissions')
            ->where('model_type', AccountUser::class)
            ->where('model_id', $accountUser->id)
            ->pluck('permission_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return [
            'id' => (int) $accountUser->id,
            'user_id' => (int) $accountUser->user_id,
            'name' => $accountUser->user?->name,
            'email' => $accountUser->user?->email,
            'statut' => (int) $accountUser->statut,
            'role_ids' => $roleIds,
            'direct_permission_ids' => $permissionIds,
        ];
    }
}

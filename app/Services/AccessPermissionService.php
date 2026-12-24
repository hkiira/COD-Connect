<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

class AccessPermissionService
{
    /**
     * Return the permissions that are effective for one account membership.
     *
     * The legacy Spatie pivots remain the source for role grants. Explicit
     * overrides are kept in a separate table so a denial can be represented
     * without destroying the role assignment that caused the grant.
     */
    public function permissionNamesFor(AccountUser $accountUser): array
    {
        if ((int) $accountUser->statut !== 1) {
            return [];
        }

        $permissionTable = config('permission.table_names.permissions', 'permissions');
        $roleTable = config('permission.table_names.roles', 'roles');
        $rolePermissionTable = config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $modelRoleTable = config('permission.table_names.model_has_roles', 'model_has_roles');
        $modelPermissionTable = config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $hasAccessProfile = Schema::hasColumn($roleTable, 'access_profile');
        $hasAutoSync = Schema::hasColumn($roleTable, 'auto_sync_permissions');

        $roleIds = DB::table($modelRoleTable)
            ->join($roleTable, $roleTable . '.id', '=', $modelRoleTable . '.role_id')
            ->where(function ($query) use ($modelRoleTable, $roleTable, $accountUser, $hasAutoSync) {
                // A role can be assigned directly to this membership or to
                // the account itself. Account-level assignments are inherited
                // only for the account's administrator profile; other roles
                // are ownership markers and must be assigned per membership.
                $query->where(function ($nested) use ($modelRoleTable, $accountUser) {
                    $nested->where($modelRoleTable . '.model_type', AccountUser::class)
                        ->where($modelRoleTable . '.model_id', $accountUser->id);
                })->orWhere(function ($nested) use ($modelRoleTable, $roleTable, $accountUser, $hasAutoSync) {
                    $nested->where($modelRoleTable . '.model_type', Account::class)
                        ->where($modelRoleTable . '.model_id', $accountUser->account_id)
                        ->where(function ($role) use ($roleTable, $hasAutoSync) {
                            if ($hasAutoSync) {
                                $role->where($roleTable . '.auto_sync_permissions', 1);
                            }
                            $role->where(function ($names) use ($roleTable) {
                                $names->whereIn($roleTable . '.access_profile', ['admin', 'super_admin'])
                                    ->orWhereIn(DB::raw('LOWER(' . $roleTable . '.name)'), ['admin', 'administrateur', 'adminss', 'super-admin', 'super admin', 'owner']);
                            });
                        });
                });
            })
            ->where($roleTable . '.guard_name', 'api')
            ->where(fn ($query) => $query->whereNull($roleTable . '.statut')->orWhere($roleTable . '.statut', 1))
            ->pluck($modelRoleTable . '.role_id');

        $roleColumns = ['id', 'name'];
        if ($hasAccessProfile) {
            $roleColumns[] = 'access_profile';
        }
        if ($hasAutoSync) {
            $roleColumns[] = 'auto_sync_permissions';
        }
        $roleRecords = DB::table($roleTable)->whereIn('id', $roleIds)->get($roleColumns);
        $roleNames = $roleRecords
            ->pluck('name')
            ->map(fn ($name) => $this->normalize((string) $name))
            ->all();
        $automaticRoles = $roleRecords->filter(
            fn ($role) => !$hasAutoSync || (bool) ($role->auto_sync_permissions ?? false)
        );
        $roleProfiles = $hasAccessProfile
            ? $automaticRoles->pluck('access_profile')->filter()->map(fn ($profile) => (string) $profile)->all()
            : [];

        $isAdmin = $automaticRoles->contains(function ($role) use ($hasAccessProfile) {
            $normalizedName = $this->normalize((string) $role->name);
            return in_array($normalizedName, [
                'admin', 'administrateur', 'adminss', 'super admin', 'super-admin', 'owner',
            ], true) || ($hasAccessProfile && in_array((string) ($role->access_profile ?? ''), ['admin', 'super_admin'], true));
        });

        $activePermissions = DB::table($permissionTable)
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull($permissionTable . '.statut')->orWhere($permissionTable . '.statut', 1))
            ->pluck('name', 'id');

        $rolePermissionNames = DB::table($rolePermissionTable)
            ->whereIn('role_id', $roleIds)
            ->whereIn('permission_id', $activePermissions->keys())
            ->pluck('permission_id')
            ->map(fn ($id) => $activePermissions->get($id))
            ->filter()
            ->values();

        $profilePermissionNames = $automaticRoles
            ->map(fn ($role) => $hasAccessProfile && $role->access_profile
                ? (string) $role->access_profile
                : $this->profileKeyForName((string) $role->name))
            ->merge($roleProfiles)
            ->filter()
            ->unique()
            ->flatMap(function (string $profileKey) use ($activePermissions) {
                $configured = $this->profiles()[$profileKey]['permissions'] ?? [];
                return in_array('*', $configured, true) ? $activePermissions->values() : $configured;
            });

        $directPermissionNames = DB::table($modelPermissionTable)
            ->join($permissionTable, $permissionTable . '.id', '=', $modelPermissionTable . '.permission_id')
            ->where($modelPermissionTable . '.model_type', AccountUser::class)
            ->where($modelPermissionTable . '.model_id', $accountUser->id)
            ->where($permissionTable . '.guard_name', 'api')
            ->where(fn ($query) => $query->whereNull($permissionTable . '.statut')->orWhere($permissionTable . '.statut', 1))
            ->pluck($permissionTable . '.name');

        $grants = $isAdmin
            ? $activePermissions->values()
            : $rolePermissionNames->merge($profilePermissionNames)->merge($directPermissionNames);
        $denies = collect($this->deniedPermissionNamesFor($accountUser));

        return $grants->merge(
            Schema::hasTable('access_permission_overrides')
                ? DB::table('access_permission_overrides as override')
                    ->join($permissionTable, $permissionTable . '.id', '=', 'override.permission_id')
                    ->where('override.account_user_id', $accountUser->id)
                    ->where('override.effect', 'allow')
                    ->where(fn ($query) => $query->whereNull('override.starts_at')->orWhere('override.starts_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('override.ends_at')->orWhere('override.ends_at', '>=', now()))
                    ->pluck($permissionTable . '.name')
                : collect()
        )->diff($denies)->filter()->unique()->values()->all();
    }

    public function can(AccountUser $accountUser, string $permission): bool
    {
        return in_array($permission, $this->permissionNamesFor($accountUser), true);
    }

    public function isAdmin(AccountUser $accountUser): bool
    {
        if ((int) $accountUser->statut !== 1) {
            return false;
        }

        $query = DB::table('model_has_roles as model_role')
            ->join('roles', 'roles.id', '=', 'model_role.role_id')
            ->where(function ($query) use ($accountUser) {
                $query->where(function ($nested) use ($accountUser) {
                    $nested->where('model_role.model_type', AccountUser::class)
                        ->where('model_role.model_id', $accountUser->id);
                })->orWhere(function ($nested) use ($accountUser) {
                    $nested->where('model_role.model_type', Account::class)
                        ->where('model_role.model_id', $accountUser->account_id)
                        ->where(function ($role) {
                            $role->whereIn('roles.access_profile', ['admin', 'super_admin'])
                                ->orWhereIn(DB::raw('LOWER(roles.name)'), ['admin', 'administrateur', 'adminss', 'super-admin', 'super admin', 'owner']);
                        });
                });
            })
            ->where('roles.guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('roles.statut')->orWhere('roles.statut', 1))
            ->where(function ($query) {
                $query->whereIn(DB::raw('LOWER(roles.name)'), ['admin', 'administrateur', 'adminss', 'super-admin', 'super admin', 'owner'])
                    ->orWhereIn('roles.access_profile', ['admin', 'super_admin']);
            });
        if (Schema::hasColumn('roles', 'auto_sync_permissions')) {
            $query->where('roles.auto_sync_permissions', 1);
        }

        return $query->exists();
    }

    /**
     * Batch-resolve effective permission names, admin flags, and manager flags for a set of
     * memberships belonging to a single account in a constant O(1) number of SQL queries.
     *
     * Mirrors permissionNamesFor() + isAdmin() semantics identically while avoiding per-user N+1 queries.
     *
     * @param  Collection<int, AccountUser>|array<int, AccountUser>  $accountUsers
     * @return array{
     *   permissions: array<int, array<int, string>>,
     *   admins: array<int, bool>,
     *   managers: array<int, bool>
     * }
     */
    public function batchAccessForAccountUsers(int $accountId, Collection|array $accountUsers): array
    {
        $adminRoleNames = ['admin', 'administrateur', 'adminss', 'super-admin', 'super admin', 'owner'];
        $adminProfiles = ['admin', 'super_admin'];

        $permissions = [];
        $admins = [];
        $managers = [];
        $activeIds = [];

        foreach ($accountUsers as $au) {
            $id = (int) $au->id;
            $permissions[$id] = [];
            $admins[$id] = false;
            $managers[$id] = false;

            if ((int) $au->statut === 1 && (int) $au->account_id === $accountId) {
                $activeIds[] = $id;
            }
        }

        $activeIds = array_values(array_unique($activeIds));
        if ($activeIds === []) {
            return [
                'permissions' => $permissions,
                'admins' => $admins,
                'managers' => $managers,
            ];
        }

        $permissionTable = config('permission.table_names.permissions', 'permissions');
        $roleTable = config('permission.table_names.roles', 'roles');
        $rolePermissionTable = config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $modelRoleTable = config('permission.table_names.model_has_roles', 'model_has_roles');
        $modelPermissionTable = config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $hasAccessProfile = Schema::hasColumn($roleTable, 'access_profile');
        $hasAutoSync = Schema::hasColumn($roleTable, 'auto_sync_permissions');
        $hasOverrides = Schema::hasTable('access_permission_overrides');

        // 1. All active API permissions (1 query)
        $activePermissions = DB::table($permissionTable)
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull($permissionTable . '.statut')->orWhere($permissionTable . '.statut', 1))
            ->pluck('name', 'id');
        $allActivePermissionNames = $activePermissions->values()->all();

        // 2. All direct user roles + inherited account-level admin roles (1 query)
        $roleColumns = [
            $modelRoleTable . '.model_type',
            $modelRoleTable . '.model_id',
            $roleTable . '.id as role_id',
            $roleTable . '.name',
        ];
        if ($hasAccessProfile) {
            $roleColumns[] = $roleTable . '.access_profile';
        }
        if ($hasAutoSync) {
            $roleColumns[] = $roleTable . '.auto_sync_permissions';
        }

        $roleAssignments = DB::table($modelRoleTable)
            ->join($roleTable, $roleTable . '.id', '=', $modelRoleTable . '.role_id')
            ->where(function ($query) use ($modelRoleTable, $roleTable, $activeIds, $accountId, $hasAutoSync, $hasAccessProfile, $adminRoleNames, $adminProfiles) {
                $query->where(function ($nested) use ($modelRoleTable, $activeIds) {
                    $nested->where($modelRoleTable . '.model_type', AccountUser::class)
                        ->whereIn($modelRoleTable . '.model_id', $activeIds);
                })->orWhere(function ($nested) use ($modelRoleTable, $roleTable, $accountId, $hasAutoSync, $hasAccessProfile, $adminRoleNames, $adminProfiles) {
                    $nested->where($modelRoleTable . '.model_type', Account::class)
                        ->where($modelRoleTable . '.model_id', $accountId)
                        ->where(function ($role) use ($roleTable, $hasAutoSync, $hasAccessProfile, $adminRoleNames, $adminProfiles) {
                            if ($hasAutoSync) {
                                $role->where($roleTable . '.auto_sync_permissions', 1);
                            }
                            $role->where(function ($names) use ($roleTable, $hasAccessProfile, $adminRoleNames, $adminProfiles) {
                                $names->whereIn(DB::raw('LOWER(' . $roleTable . '.name)'), $adminRoleNames);
                                if ($hasAccessProfile) {
                                    $names->orWhereIn($roleTable . '.access_profile', $adminProfiles);
                                }
                            });
                        });
                });
            })
            ->where($roleTable . '.guard_name', 'api')
            ->where(fn ($query) => $query->whereNull($roleTable . '.statut')->orWhere($roleTable . '.statut', 1))
            ->get($roleColumns);

        $accountRoles = [];
        $userRolesByAuId = [];
        $allRoleIds = [];

        foreach ($roleAssignments as $row) {
            $roleId = (int) $row->role_id;
            $allRoleIds[$roleId] = $roleId;

            if ($row->model_type === Account::class) {
                $accountRoles[$roleId] = $row;
            } elseif ($row->model_type === AccountUser::class) {
                $userRolesByAuId[(int) $row->model_id][$roleId] = $row;
            }
        }

        // 3. Permissions granted via roles (1 query)
        $rolePermissionsByRoleId = [];
        if ($allRoleIds !== [] && $activePermissions->isNotEmpty()) {
            $rolePermRows = DB::table($rolePermissionTable)
                ->whereIn('role_id', array_values($allRoleIds))
                ->whereIn('permission_id', $activePermissions->keys())
                ->get(['role_id', 'permission_id']);

            foreach ($rolePermRows as $row) {
                $permName = $activePermissions->get($row->permission_id);
                if ($permName) {
                    $rolePermissionsByRoleId[(int) $row->role_id][] = (string) $permName;
                }
            }
        }

        // 4. Direct permissions assigned to memberships (1 query)
        $directPermissionsByAuId = [];
        $directRows = DB::table($modelPermissionTable)
            ->join($permissionTable, $permissionTable . '.id', '=', $modelPermissionTable . '.permission_id')
            ->where($modelPermissionTable . '.model_type', AccountUser::class)
            ->whereIn($modelPermissionTable . '.model_id', $activeIds)
            ->where($permissionTable . '.guard_name', 'api')
            ->where(fn ($query) => $query->whereNull($permissionTable . '.statut')->orWhere($permissionTable . '.statut', 1))
            ->get([$modelPermissionTable . '.model_id', $permissionTable . '.name']);

        foreach ($directRows as $row) {
            $directPermissionsByAuId[(int) $row->model_id][] = (string) $row->name;
        }

        // 5. Explicit allow & deny overrides in effect right now (1 query)
        $allowOverridesByAuId = [];
        $denyOverridesByAuId = [];
        if ($hasOverrides) {
            $now = now();
            $overrideRows = DB::table('access_permission_overrides as override')
                ->join($permissionTable, $permissionTable . '.id', '=', 'override.permission_id')
                ->whereIn('override.account_user_id', $activeIds)
                ->whereIn('override.effect', ['allow', 'deny'])
                ->where(fn ($query) => $query->whereNull('override.starts_at')->orWhere('override.starts_at', '<=', $now))
                ->where(fn ($query) => $query->whereNull('override.ends_at')->orWhere('override.ends_at', '>=', $now))
                ->get(['override.account_user_id', 'override.effect', $permissionTable . '.name']);

            foreach ($overrideRows as $row) {
                $auId = (int) $row->account_user_id;
                if ($row->effect === 'allow') {
                    $allowOverridesByAuId[$auId][] = (string) $row->name;
                } elseif ($row->effect === 'deny') {
                    $denyOverridesByAuId[$auId][] = (string) $row->name;
                }
            }
        }

        $profilesConfig = $this->profiles();

        foreach ($activeIds as $auId) {
            $directRoles = $userRolesByAuId[$auId] ?? [];
            $rolesForUser = $directRoles + $accountRoles;

            $automaticRoles = array_filter(
                $rolesForUser,
                fn ($role) => ! $hasAutoSync || (bool) ($role->auto_sync_permissions ?? false)
            );

            $isAdmin = false;
            foreach ($automaticRoles as $role) {
                $normalizedName = $this->normalize((string) $role->name);
                if (
                    in_array($normalizedName, $adminRoleNames, true)
                    || ($hasAccessProfile && in_array((string) ($role->access_profile ?? ''), $adminProfiles, true))
                ) {
                    $isAdmin = true;
                    break;
                }
            }

            $isManager = false;
            foreach ($directRoles as $role) {
                if (
                    Str::lower((string) $role->name) === 'manager'
                    || ($hasAccessProfile && (string) ($role->access_profile ?? '') === 'manager')
                ) {
                    $isManager = true;
                    break;
                }
            }

            $admins[$auId] = $isAdmin;
            $managers[$auId] = $isManager;

            if ($isAdmin) {
                $grants = $allActivePermissionNames;
            } else {
                $grants = $directPermissionsByAuId[$auId] ?? [];

                foreach ($rolesForUser as $roleId => $role) {
                    if (! empty($rolePermissionsByRoleId[$roleId])) {
                        array_push($grants, ...$rolePermissionsByRoleId[$roleId]);
                    }
                }

                $profileKeys = [];
                foreach ($automaticRoles as $role) {
                    $profileKey = ($hasAccessProfile && ! empty($role->access_profile))
                        ? (string) $role->access_profile
                        : $this->profileKeyForName((string) $role->name);
                    if ($profileKey !== null && $profileKey !== '') {
                        $profileKeys[$profileKey] = true;
                    }
                }

                foreach (array_keys($profileKeys) as $profileKey) {
                    $configured = $profilesConfig[$profileKey]['permissions'] ?? [];
                    if (in_array('*', $configured, true)) {
                        array_push($grants, ...$allActivePermissionNames);
                    } elseif ($configured !== []) {
                        array_push($grants, ...$configured);
                    }
                }
            }

            if (! empty($allowOverridesByAuId[$auId])) {
                array_push($grants, ...$allowOverridesByAuId[$auId]);
            }

            $denies = $denyOverridesByAuId[$auId] ?? [];
            if ($denies !== []) {
                $grants = array_diff($grants, $denies);
            }

            $permissions[$auId] = array_values(array_unique(array_filter($grants)));
        }

        return [
            'permissions' => $permissions,
            'admins' => $admins,
            'managers' => $managers,
        ];
    }

    public function effectiveAccess(AccountUser $accountUser): array
    {
        $names = $this->permissionNamesFor($accountUser);
        $permissions = collect($names)->map(fn ($name) => $this->metadata($name))->map(function ($meta, $index) use ($names) {
            return ['name' => $names[$index], ...$meta];
        })->values()->all();
        $scopes = Schema::hasTable('access_user_scopes')
            ? DB::table('access_user_scopes')->where('account_user_id', $accountUser->id)
                ->get(['module', 'scope_type', 'scope_value'])
                ->map(function ($scope) {
                    $scope->scope_value = is_string($scope->scope_value) ? json_decode($scope->scope_value, true) : $scope->scope_value;
                    return (array) $scope;
                })->values()->all()
            : [];

        return [
            'account_id' => (int) $accountUser->account_id,
            'account_user_id' => (int) $accountUser->id,
            'role_names' => $this->roleNamesFor($accountUser),
            'permissions' => $permissions,
            'permission_names' => $names,
            'denied_permission_names' => $this->deniedPermissionNamesFor($accountUser),
            'scopes' => $scopes,
            'is_admin' => $this->isAdmin($accountUser),
            'access_version' => (int) ($accountUser->access_version ?? 1),
        ];
    }

    /** @return array<int, string> */
    public function roleNamesFor(AccountUser $accountUser): array
    {
        $hasAutoSync = Schema::hasColumn('roles', 'auto_sync_permissions');
        return DB::table('model_has_roles as model_role')
            ->join('roles', 'roles.id', '=', 'model_role.role_id')
            ->where(function ($query) use ($accountUser, $hasAutoSync) {
                $query->where(function ($nested) use ($accountUser) {
                    $nested->where('model_role.model_type', AccountUser::class)
                        ->where('model_role.model_id', $accountUser->id);
                })->orWhere(function ($nested) use ($accountUser, $hasAutoSync) {
                    $nested->where('model_role.model_type', Account::class)
                        ->where('model_role.model_id', $accountUser->account_id)
                        ->where(function ($role) use ($hasAutoSync) {
                            if ($hasAutoSync) {
                                $role->where('roles.auto_sync_permissions', 1);
                            }
                            $role->where(function ($names) {
                                $names->whereIn('roles.access_profile', ['admin', 'super_admin'])
                                    ->orWhereIn(DB::raw('LOWER(roles.name)'), ['admin', 'administrateur', 'adminss', 'super-admin', 'super admin', 'owner']);
                            });
                        });
                });
            })
            ->where('roles.guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('roles.statut')->orWhere('roles.statut', 1))
            ->pluck('roles.name')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    public function deniedPermissionNamesFor(AccountUser $accountUser): array
    {
        if (!Schema::hasTable('access_permission_overrides')) {
            return [];
        }

        $permissionTable = config('permission.table_names.permissions', 'permissions');
        return DB::table('access_permission_overrides as override')
            ->join($permissionTable, $permissionTable . '.id', '=', 'override.permission_id')
            ->where('override.account_user_id', $accountUser->id)
            ->where('override.effect', 'deny')
            ->where(fn ($query) => $query->whereNull('override.starts_at')->orWhere('override.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('override.ends_at')->orWhere('override.ends_at', '>=', now()))
            ->pluck($permissionTable . '.name')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** Return the configured data-visibility rule for a module. */
    public function scopeFor(AccountUser $accountUser, string $module): array
    {
        if (!Schema::hasTable('access_user_scopes')) {
            return ['module' => $module, 'scope_type' => 'account', 'scope_value' => []];
        }

        $scope = DB::table('access_user_scopes')
            ->where('account_user_id', $accountUser->id)
            ->where('module', $module)
            ->first(['module', 'scope_type', 'scope_value']);

        if (!$scope) {
            return ['module' => $module, 'scope_type' => 'account', 'scope_value' => []];
        }

        $value = is_string($scope->scope_value) ? json_decode($scope->scope_value, true) : $scope->scope_value;
        return [
            'module' => $scope->module,
            'scope_type' => $scope->scope_type,
            'scope_value' => is_array($value) ? $value : [],
        ];
    }

    /**
     * Resolve the account-user IDs visible to a record set keyed by
     * account_user_id. Warehouse-scoped records remain account-wide here and
     * are narrowed by warehouseIdsFor() at the query boundary.
     */
    public function accountUserIdsFor(AccountUser $accountUser, string $module): array
    {
        $scope = $this->scopeFor($accountUser, $module);
        if (in_array($scope['scope_type'], ['self', 'assigned'], true)) {
            return [(int) $accountUser->id];
        }

        return DB::table('account_user')
            ->where('account_id', $accountUser->account_id)
            ->where('statut', 1)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Resolve warehouse IDs for a warehouse-scoped module. */
    public function warehouseIdsFor(AccountUser $accountUser, string $module): array
    {
        $scope = $this->scopeFor($accountUser, $module);
        if ($scope['scope_type'] === 'warehouses') {
            return collect($scope['scope_value'])->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->values()->all();
        }

        return DB::table('warehouses')->where('account_id', $accountUser->account_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function routePermission(string $path, string $method): ?string
    {
        $path = ltrim($path, '/');
        $path = Str::startsWith($path, 'api/') ? Str::after($path, 'api/') : $path;
        foreach (config('access_control.route_permissions', []) as $pattern => $rules) {
            if (! Str::is($pattern, $path)) {
                continue;
            }

            // Several prefixes intentionally overlap (for example `dashboard*`
            // and `dashboards*`).  A matching prefix without a rule for the
            // current verb must not shadow a more specific matching prefix.
            $permission = $rules[$method] ?? $rules['*'] ?? null;
            if ($permission !== null) {
                return $permission;
            }
        }

        return null;
    }

    public function catalog(): array
    {
        return config('access_control.permissions', []);
    }

    public function profiles(): array
    {
        return config('access_control.profiles', []);
    }

    public function ensureCatalog(): Collection
    {
        $permissions = collect();

        foreach ($this->catalog() as $definition) {
            $permission = Permission::withTrashed()
                ->where('name', $definition['name'])
                ->where('guard_name', 'api')
                ->first();

            if (!$permission) {
                $permission = Permission::create([
                    'name' => $definition['name'],
                    'guard_name' => 'api',
                    'statut' => 1,
                ]);
            } elseif ($permission->trashed()) {
                $permission->restore();
                $permission->update(['statut' => 1]);
            }

            $permissions->push($permission);
        }

        if ($permissions->isNotEmpty()) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return $permissions;
    }

    public function profilePayload(): array
    {
        $permissions = Permission::query()
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->get(['id', 'name', 'default_profiles'])
            ->keyBy('name');

        return collect($this->profiles())->map(function (array $profile, string $key) use ($permissions) {
            $names = $profile['permissions'] ?? [];
            $customNames = $permissions
                ->filter(fn (Permission $permission) => in_array($key, $permission->default_profiles ?? [], true))
                ->keys()
                ->all();
            $resolved = in_array('*', $names, true)
                ? $permissions->keys()->values()->all()
                : array_values(array_unique(array_merge($names, $customNames)));

            return [
                'key' => $key,
                'label' => $profile['label'] ?? $key,
                'role_names' => $profile['role_names'] ?? [],
                'permission_names' => $resolved,
                'permissions_count' => count($resolved),
            ];
        })->values()->all();
    }

    public function profileKeyForRole(Role $role): ?string
    {
        if (Schema::hasColumn('roles', 'auto_sync_permissions') && !(bool) $role->auto_sync_permissions) {
            return null;
        }

        $profiles = $this->profiles();
        if ($role->access_profile && isset($profiles[$role->access_profile])) {
            return $role->access_profile;
        }

        return $this->profileKeyForName((string) $role->name);
    }

    public function profileKeyForName(string $roleName): ?string
    {
        $profiles = $this->profiles();
        $normalizedName = $this->normalize($roleName);
        foreach ($profiles as $key => $profile) {
            foreach ($profile['role_names'] ?? [] as $roleName) {
                if ($normalizedName === $this->normalize($roleName)) {
                    return $key;
                }
            }
        }

        return null;
    }

    public function permissionIdsForProfile(?string $profileKey): array
    {
        if (!$profileKey || !isset($this->profiles()[$profileKey])) {
            return [];
        }

        $this->ensureCatalog();
        $names = $this->profiles()[$profileKey]['permissions'] ?? [];
        $customNames = Permission::query()
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->get(['name', 'default_profiles'])
            ->filter(fn (Permission $permission) => in_array($profileKey, $permission->default_profiles ?? [], true))
            ->pluck('name')
            ->all();
        $names = array_values(array_unique(array_merge($names, $customNames)));
        if (in_array('*', $names, true)) {
            return Permission::query()
                ->where('guard_name', 'api')
                ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        return Permission::where('guard_name', 'api')
            ->whereIn('name', $names)
            ->pluck('id', 'name')
            ->filter(fn ($id, $name) => in_array($name, $names, true))
            ->values()
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Return the one published role template for every standard profile.
     * Templates are global catalogue records. They are visible in every
     * account, while a user only receives their permissions after the role is
     * assigned to that membership.
     */
    public function defaultRoleTemplates(): Collection
    {
        if (!Schema::hasColumn('roles', 'template_key')) {
            return collect();
        }

        return Role::query()
            ->whereNotNull('template_key')
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->orderBy('template_key')
            ->get();
    }

    /**
     * Create or mark the standard role templates. This is deliberately a
     * mutating operation used by the migration/command, never by a GET.
     */
    public function ensureRoleTemplates(): int
    {
        if (!Schema::hasColumn('roles', 'template_key')) {
            return 0;
        }

        $aliases = [
            'super_admin' => ['super-admin', 'super admin'],
            'admin' => ['administrateur', 'admin', 'adminss'],
            'manager' => ['manager'],
            'data_entry' => ['agent de saisi', 'agent de saisie'],
            'confirmation_agent' => ['agent de confirmation', 'confirmateur'],
            'preparation_agent' => ['agent de préparation', 'agent de preparation', 'agent de pr??paration'],
            'tracking_agent' => ['agent de suivi'],
            'recovery_agent' => ['agent de recouverement', 'agent de recouvrement'],
            'accountant' => ['comptable'],
            'cashier' => ['caissier'],
        ];

        $changed = 0;
        foreach ($aliases as $profile => $names) {
            $role = Role::query()
                ->where('guard_name', 'api')
                ->where(function ($query) use ($profile, $names) {
                    $query->where('template_key', $profile)
                        ->orWhere(function ($profileQuery) use ($profile) {
                            $profileQuery->where('access_profile', $profile)
                                ->where('auto_sync_permissions', 1);
                        })
                        ->orWhereIn(DB::raw('LOWER(name)'), array_map('strtolower', $names));
                })
                ->orderByRaw('CASE WHEN template_key = ? THEN 0 WHEN access_profile = ? THEN 1 ELSE 2 END', [$profile, $profile])
                ->orderBy('id')
                ->first();

            if (!$role) {
                $role = Role::create([
                    'name' => $names[0],
                    'guard_name' => 'api',
                    'statut' => 1,
                    'access_profile' => $profile,
                    'auto_sync_permissions' => true,
                    'template_key' => $profile,
                ]);
                $changed++;
                continue;
            }

            if ($role->template_key !== $profile || $role->access_profile !== $profile || !$role->auto_sync_permissions) {
                $role->update([
                    'template_key' => $profile,
                    'access_profile' => $profile,
                    'auto_sync_permissions' => true,
                    'source_role_id' => null,
                ]);
                $changed++;
            }
        }

        return $changed;
    }

    public function syncRoleDefaults(Role $role): array
    {
        $profileKey = $this->profileKeyForRole($role);
        if (!$role->auto_sync_permissions || !$profileKey) {
            return [];
        }

        $permissionIds = $this->permissionIdsForProfile($profileKey);
        $existingIds = DB::table('role_has_permissions')
            ->where('role_id', $role->id)
            ->pluck('permission_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $missingIds = array_values(array_diff($permissionIds, $existingIds));
        if ($missingIds !== []) {
            DB::table('role_has_permissions')->insert(array_map(fn ($permissionId) => [
                'permission_id' => $permissionId,
                'role_id' => $role->id,
            ], $missingIds));
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return array_values(array_unique(array_merge($existingIds, $permissionIds)));
    }

    public function syncNewPermission(Permission $permission, ?int $accountId = null): int
    {
        $roles = Role::query()
            ->where('guard_name', 'api')
            ->where('auto_sync_permissions', 1)
            ->when($accountId, fn ($query) => $query->whereIn('roles.id', $this->roleIdsForAccount($accountId)))
            ->get();
        $attached = 0;

        foreach ($roles as $role) {
            $profileKey = $this->profileKeyForRole($role);
            if (!$profileKey || !$this->profileIncludes($profileKey, $permission->name, $permission->default_profiles ?? [])) {
                continue;
            }

            $exists = DB::table('role_has_permissions')
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id)
                ->exists();
            if (!$exists) {
                DB::table('role_has_permissions')->insert([
                    'role_id' => $role->id,
                    'permission_id' => $permission->id,
                ]);
                $attached++;
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        return $attached;
    }

    public function syncAllRoles(?int $roleId = null, ?int $accountId = null): int
    {
        $this->ensureCatalog();
        $this->ensureRoleTemplates();
        $this->backfillRoleProfiles($accountId);
        $query = Role::query()
            ->where('guard_name', 'api')
            ->where('auto_sync_permissions', 1)
            ->when($accountId, fn ($builder) => $builder->whereIn('roles.id', $this->roleIdsForAccount($accountId)));
        if ($roleId) {
            $query->whereKey($roleId);
        }

        $count = 0;
        $query->get()->each(function (Role $role) use (&$count) {
            if ($this->profileKeyForRole($role)) {
                $this->syncRoleDefaults($role);
                $count++;
            }
        });

        return $count;
    }

    /**
     * Build a side-effect-free report for the sync command. The report is
     * also useful in deployment checks because it shows missing role grants
     * without changing the database.
     */
    public function defaultSyncReport(?int $roleId = null, ?int $accountId = null): array
    {
        $activePermissions = Permission::query()
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->get(['id', 'name', 'default_profiles'])
            ->keyBy('id');

        $roles = Role::query()
            ->where('guard_name', 'api')
            ->where('auto_sync_permissions', true)
            ->when($roleId, fn ($query) => $query->whereKey($roleId))
            ->when($accountId, fn ($query) => $query->whereIn('id', $this->roleIdsForAccount($accountId)))
            ->get();

        $existing = DB::table('role_has_permissions')
            ->whereIn('role_id', $roles->pluck('id'))
            ->get(['role_id', 'permission_id'])
            ->groupBy('role_id');

        $roleReports = $roles->map(function (Role $role) use ($activePermissions, $existing) {
            $profileKey = $this->profileKeyForRole($role);
            $expected = $this->expectedPermissionNames($profileKey, $activePermissions);
            $actual = $existing->get($role->id, collect())
                ->pluck('permission_id')
                ->map(fn ($id) => $activePermissions->get($id)?->name)
                ->filter()
                ->values()
                ->all();
            $missing = array_values(array_diff($expected, $actual));

            return [
                'id' => (int) $role->id,
                'name' => $role->name,
                'template_key' => $role->template_key,
                'profile' => $profileKey,
                'missing_permissions' => $missing,
                'missing_count' => count($missing),
            ];
        })->values()->all();

        $templateKeys = $this->defaultRoleTemplates()->pluck('template_key')->all();
        $missingTemplates = array_values(array_diff(array_keys($this->profiles()), $templateKeys));

        return [
            'missing_templates' => $missingTemplates,
            'roles' => $roleReports,
            'roles_with_missing_permissions' => collect($roleReports)->where('missing_count', '>', 0)->count(),
            'missing_permission_pairs' => collect($roleReports)->sum('missing_count'),
            'account_id' => $accountId,
        ];
    }

    public function metadata(string $name): array
    {
        $definition = collect($this->catalog())->firstWhere('name', $name);
        return [
            'label' => $definition['label'] ?? $name,
            'module' => $definition['module'] ?? Str::before($name, '.') ?: 'general',
            'is_catalog_action' => (bool) $definition,
        ];
    }

    private function profileIncludes(string $profileKey, string $permissionName, array $customProfiles = []): bool
    {
        $names = $this->profiles()[$profileKey]['permissions'] ?? [];
        return in_array('*', $names, true)
            || in_array($permissionName, $names, true)
            || in_array($profileKey, $customProfiles, true);
    }

    private function expectedPermissionNames(?string $profileKey, Collection $activePermissions): array
    {
        if (!$profileKey || !isset($this->profiles()[$profileKey])) {
            return [];
        }

        $configured = $this->profiles()[$profileKey]['permissions'] ?? [];
        $custom = $activePermissions
            ->filter(fn ($permission) => in_array($profileKey, $permission->default_profiles ?? [], true))
            ->pluck('name')
            ->all();

        return in_array('*', $configured, true)
            ? $activePermissions->pluck('name')->values()->all()
            : array_values(array_unique(array_merge($configured, $custom)));
    }

    private function normalize(string $value): string
    {
        return Str::lower(Str::ascii(trim($value)));
    }

    public function roleIdsForAccount(int $accountId): array
    {
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id')->all();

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

        $templates = Schema::hasColumn('roles', 'template_key')
            ? Role::whereNotNull('template_key')
                ->where('guard_name', 'api')
                ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        return collect($assigned)->merge($templates)->unique()->values()->all();
    }

    private function backfillRoleProfiles(?int $accountId = null): void
    {
        Role::query()
            ->whereNull('access_profile')
            ->when($accountId, fn ($query) => $query->whereIn('id', $this->roleIdsForAccount($accountId)))
            ->get(['id', 'name', 'access_profile', 'auto_sync_permissions'])
            ->each(function (Role $role) {
                $profileKey = $this->profileKeyForName((string) $role->name);
                if ($profileKey) {
                    $role->update([
                        'access_profile' => $profileKey,
                        'auto_sync_permissions' => true,
                    ]);
                }
            });
    }
}

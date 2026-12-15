<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the published templates usable immediately after migrations. The
     * command remains available for later reconciliation, but the first GET
     * of the access workspace must not depend on a prior write operation.
     */
    public function up(): void
    {
        if (!Schema::hasTable('roles')
            || !Schema::hasTable('permissions')
            || !Schema::hasTable('role_has_permissions')
            || !Schema::hasColumn('roles', 'template_key')) {
            return;
        }

        $now = now();
        $permissionIds = [];

        foreach (config('access_control.permissions', []) as $definition) {
            $name = (string) ($definition['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $permission = DB::table('permissions')
                ->where('name', $name)
                ->where('guard_name', 'api')
                ->first();

            if (!$permission) {
                $permissionId = DB::table('permissions')->insertGetId([
                    'name' => $name,
                    'guard_name' => 'api',
                    'statut' => 1,
                    'default_profiles' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $permissionId = (int) $permission->id;
                DB::table('permissions')->where('id', $permissionId)->update([
                    'statut' => 1,
                    'deleted_at' => null,
                    'updated_at' => $now,
                ]);
            }

            $permissionIds[$name] = (int) $permissionId;
        }

        // Include any custom action that was explicitly marked for a default
        // profile, just like AccessPermissionService::permissionIdsForProfile.
        $activePermissions = DB::table('permissions')
            ->where('guard_name', 'api')
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'default_profiles']);
        foreach ($activePermissions as $permission) {
            $permissionIds[(string) $permission->name] = (int) $permission->id;
        }

        foreach (config('access_control.profiles', []) as $profileKey => $profile) {
            $role = DB::table('roles')
                ->where('guard_name', 'api')
                ->where('template_key', $profileKey)
                ->first(['id']);
            if (!$role) {
                continue;
            }

            $configured = $profile['permissions'] ?? [];
            $expectedNames = in_array('*', $configured, true)
                ? array_keys($permissionIds)
                : array_values(array_unique(array_merge(
                    $configured,
                    $activePermissions
                        ->filter(function ($permission) use ($profileKey) {
                            $defaults = is_array($permission->default_profiles)
                                ? $permission->default_profiles
                                : json_decode((string) $permission->default_profiles, true);
                            return in_array($profileKey, is_array($defaults) ? $defaults : [], true);
                        })
                        ->pluck('name')
                        ->all()
                )));

            foreach ($expectedNames as $permissionName) {
                $permissionId = $permissionIds[$permissionName] ?? null;
                if (!$permissionId) {
                    continue;
                }

                $exists = DB::table('role_has_permissions')
                    ->where('role_id', $role->id)
                    ->where('permission_id', $permissionId)
                    ->exists();
                if (!$exists) {
                    DB::table('role_has_permissions')->insert([
                        'role_id' => $role->id,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Keep role grants and catalog actions on rollback; they may contain
        // deliberate administrator customizations made after deployment.
    }
};

<?php
    
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Account;
use App\Models\AccountUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class RoleController extends Controller
{
    private const RESERVED_ADMIN_NAMES = [
        'admin',
        'administrateur',
        'adminss',
        'super-admin',
        'super admin',
        'owner',
    ];

    private const ADMIN_PROFILES = [
        'admin',
        'super_admin',
    ];

    private function normalizeRoleName(mixed $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    private function isReservedAdminName(mixed $name): bool
    {
        return in_array($this->normalizeRoleName($name), self::RESERVED_ADMIN_NAMES, true);
    }

    private function isAdminProfile(mixed $profile): bool
    {
        return in_array(mb_strtolower(trim((string) $profile)), self::ADMIN_PROFILES, true);
    }

    private function invalidateAccountAccessCache(int $accountId): void
    {
        if (Schema::hasColumn('account_user', 'access_version')) {
            AccountUser::where('account_id', $accountId)->increment('access_version');
        }
        app(\App\Services\AccessPermissionService::class)->forgetRequestCache();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function index(Request $request)
    {
        // Affiche la liste des permissions
        $request = collect($request->query())->toArray();
        $filters = HelperFunctions::filterColumns($request,[]);
        $roleQuery = Role::whereIn('id', $this->accountRoleIds())->with('permissions');
        if (isset($filters['permissions']) && count($filters['permissions']) > 0) {
            $roleQuery->whereHas('permissions', function ($query) use ($filters) {
                $query->whereIn('id', $filters['permissions']);
            });
        }
        if (!empty($filters['search'])) {
            $roleQuery->where('name', 'like', "%{$filters['search']}%");
        }
        if (isset($request['statut']) && $request['statut'] !== '') {
            $roleQuery->where('statut', (int) $request['statut']);
        }
        $allowedSortColumns = ['id', 'name', 'statut', 'created_at', 'updated_at'];
        $sortColumn = $filters['sort'][0]['column'] ?? 'created_at';
        if (!in_array($sortColumn, $allowedSortColumns, true)) {
            $sortColumn = 'created_at';
        }
        $sortOrder = strtolower((string) ($filters['sort'][0]['order'] ?? 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'desc';
        }
        $roleQuery->orderBy($sortColumn, $sortOrder);
        $roles = $roleQuery->get();
        
        $dataPagination =  HelperFunctions::getPagination(collect($roles), $filters['pagination']['per_page'], $filters['pagination']['current_page']);
        return $dataPagination;
    }

    public function create(Request $request)
    {
        $roles= [];

        if (isset($request['permissions']['inactive'])){ 
            $model = 'App\\Models\\Permission';
            //permet de récupérer la liste des regions inactive filtrés
            $roles['permissions']['inactive'] = FilterController::searchs(new Request($request['permissions']['inactive']),$model,['id','name'], true,[['model'=>'App\\Models\\Role','title'=>'roles','search'=>false]]);
        }
        
        return response()->json([
            'statut' => 1,
            'data' => $roles,
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            '*.name' => [ // Validate title field
                'required', // Title is required
                'max:255', // Title should not exceed 255 characters
                function ($attribute, $value, $fail) {
                    if ($this->isReservedAdminName($value)) {
                        $fail('reserved admin role name');
                        return;
                    }
                    // Call the function to rename removed records
                    RestoreController::renameRemovedRecords('role', 'name', $value);
                    $titleModel = Role::where('name', $value)->first();
                    if ($titleModel) {
                        $fail("exist");
                    }
                },
            ],
            '*.access_profile' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    if ($value !== null && $this->isAdminProfile($value)) {
                        $fail('cannot assign admin profile');
                    }
                },
            ],
            '*.permissions.*' => 'exists:permissions,id',
            '*.role_type_id' => 'required|exists:role_types,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }

        $accountId = (int) getAccountUser()->account_id;
        $roles = collect($request->all())->map(function ($role) use ($accountId) {
            $data = collect($role);
            $accessService = app(\App\Services\AccessPermissionService::class);
            $requestedProfile = isset($data['access_profile']) && is_string($data['access_profile']) && trim($data['access_profile']) !== ''
                ? mb_strtolower(trim($data['access_profile']))
                : null;
            $autoSyncRequested = filter_var($data['auto_sync_permissions'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $autoSync = $autoSyncRequested && $requestedProfile !== null && !$this->isAdminProfile($requestedProfile);

            $permissionIds = $autoSync && $requestedProfile
                ? $accessService->permissionIdsForProfile($requestedProfile)
                : collect($data['permissions'] ?? [])->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->values()->all();
            $this->assertCanDelegate($permissionIds);

            $attributes = [
                'name' => trim((string) $data['name']),
                'guard_name' => 'api',
                'statut' => isset($data['statut']) ? (int) $data['statut'] : 1,
                'role_type_id' => (int) $data['role_type_id'],
                'access_profile' => $autoSync ? $requestedProfile : null,
                'auto_sync_permissions' => $autoSync,
            ];

            $role = Role::create($attributes);
            DB::table('model_has_roles')->updateOrInsert([
                'role_id' => $role->id,
                'model_type' => Account::class,
                'model_id' => $accountId,
            ], []);
            if ($permissionIds) {
                foreach ($permissionIds as $permissionId) {
                    $permission = Permission::find($permissionId);
                    if ($permission) {
                        $role->givePermissionTo($permission);
                    }
                }
            }
            if ($autoSync && $requestedProfile) {
                $accessService->syncRoleDefaults($role);
            }
            return $role;
        });

        $this->invalidateAccountAccessCache($accountId);

        return response()->json([
            'statut' => 1,
            'data' => $roles,
        ]);
    }

    public function edit(Request $request, $id)
    {
        $request = collect($request->query())->toArray();
        $data=[];
        $role = Role::whereIn('id', $this->accountRoleIds())->find($id);
        if(!$role)
            return response()->json([
                'statut'=>0,
                'data'=> 'not exist'
            ]);
        if (isset($request['roleInfo'])){
            $info = collect($role->only('name', 'statut'))->toArray();
            $data["roleInfo"]['data']=$info;
        }

        if (isset($request['permissions']['active'])){
            $model = 'App\\Models\\Permission';
            $request['permissions']['active']['whereIn'][0]=['table'=>'roles','column'=>'role_id','value'=>$role->id];
            $data['permissions']['active'] = FilterController::searchs(new Request($request['permissions']['active']),$model,['id','name'], true,[['model'=>'App\\Models\\Role','title'=>'roles','search'=>false]]);
        }
        if (isset($request['permissions']['inactive'])){
            $model = 'App\\Models\\Permission';
            $request['permissions']['inactive']['whereNotIn'][0]=['table'=>'roles','column'=>'role_id','value'=>$role->id];
            $data['permissions']['inactive'] = FilterController::searchs(new Request($request['permissions']['inactive']),$model,['id','name'], true,[['model'=>'App\\Models\\Role','title'=>'roles','search'=>false]]);
        }
        return response()->json([
            'statut' => 1,
            'data' =>$data
        ]);
    }

    public function update(Request $request, $id, $local = false)
    {
        $accountRoleIds = $this->accountRoleIds();
        $validator = Validator::make($request->all(), [
            '*.id' => [
                'required',
                'exists:roles,id',
                function ($attribute, $value, $fail) use ($accountRoleIds) {
                    if (!in_array((int) $value, $accountRoleIds, true)) {
                        $fail('not exist');
                    }
                },
            ],
            '*.name' => [ // Validate name field
                'required', // name is required
                'max:255', // name should not exceed 255 characters
                function ($attribute, $value, $fail) use ($request) { // Custom validation rule
                    if ($this->isReservedAdminName($value)) {
                        $fail('reserved admin role name');
                        return;
                    }
                    // Call the function to rename removed records
                    RestoreController::renameRemovedRecords('role', 'name', $value);

                    // Extract index from attribute name
                    $index = str_replace(['*', '.name'], '', $attribute);

                    // Get the ID and name from the request
                    $roleId = $request->input("{$index}.id"); // Get ID from request
                    $nameModel = Role::where('name', $value)->first(); // Find model by name
                    $idModel = Role::where('id', $roleId)->first(); // Find model by ID

                    // Check if a Role with the same name exists but with a different ID
                    if ($nameModel && $idModel && $nameModel->id !== $idModel->id) {
                        $fail("exist"); // Validation fails with custom message
                    }
                },
            ],
            '*.access_profile' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    if ($value !== null && $this->isAdminProfile($value)) {
                        $fail('cannot assign admin profile');
                    }
                },
            ],
            '*.auto_sync_permissions' => [
                'nullable',
                'boolean',
                function ($attribute, $value, $fail) use ($request) {
                    if (!filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                        return;
                    }
                    $index = str_replace(['*', '.auto_sync_permissions'], '', $attribute);
                    $profile = $request->input("{$index}.access_profile");
                    $name = $request->input("{$index}.name");
                    if ($this->isAdminProfile($profile) || $this->isReservedAdminName($name)) {
                        $fail('cannot promote role to admin');
                    }
                },
            ],
            '*.permissionsToActive.*' => 'exists:permissions,id',
            '*.permissionsToInactive.*' => 'exists:permissions,id',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }
        foreach ($request->all() as $roleData) {
            $this->assertCanDelegate(
                collect($roleData['permissionsToActive'] ?? [])
                    ->filter(fn ($pid) => is_numeric($pid))
                    ->map(fn ($pid) => (int) $pid)
                    ->values()
                    ->all()
            );
        }
        $roles = collect($request->all())->map(function ($role) use ($accountRoleIds) {
            $role_all = collect($role)->all();
            $role = Role::whereIn('id', $accountRoleIds)->findOrFail($role_all['id']);
            abort_if($role->template_key, 422, 'Standard roles must be customized before editing.');
            abort_if($this->isReservedAdminName($role->name) || $this->isAdminProfile($role->access_profile), 422, 'System administrator roles cannot be modified here.');
            if (isset($role_all['permissionsToActive'])) {
                foreach ($role_all['permissionsToActive'] as $permissionId) {
                    $permission = Permission::find($permissionId);
                    if ($permission) {
                        $role->givePermissionTo($permission);
                    }
                }
            }
            if (isset($role_all['permissionsToInactive'])) {
                foreach ($role_all['permissionsToInactive'] as $permissionId) {
                    $permission = Permission::find($permissionId);
                    if ($permission) {
                        $role->revokePermissionTo($permission);
                    }
                }
            }
            $role->update(collect($role_all)->only('name', 'statut', 'role_type_id')->all());
            return $role;
        });

        $this->invalidateAccountAccessCache((int) getAccountUser()->account_id);

        return response()->json([
            'statut' => 1,
            'data' => $roles,
        ]);
    }


    public function destroy($id)
    {
        $role = Role::whereIn('id', $this->accountRoleIds())->find($id);
        if (!$role) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }
        if ($role->template_key || $this->isReservedAdminName($role->name) || $this->isAdminProfile($role->access_profile)) {
            return response()->json([
                'statut' => 0,
                'data' => 'Standard or system roles cannot be deleted.',
            ], 422);
        }
        $role->delete();
        $this->invalidateAccountAccessCache((int) getAccountUser()->account_id);

        return response()->json([
            'statut' => 1,
            'data' => $role,
        ]);
    }

    private function accountRoleIds(): array
    {
        $accountId = (int) getAccountUser()->account_id;
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id');

        $assigned = DB::table('model_has_roles')
            ->where(function ($query) use ($accountId, $accountUserIds) {
                $query->where(fn ($nested) => $nested->where('model_type', Account::class)->where('model_id', $accountId))
                    ->orWhere(fn ($nested) => $nested->where('model_type', AccountUser::class)->whereIn('model_id', $accountUserIds));
            })
            ->pluck('role_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $templates = \Illuminate\Support\Facades\Schema::hasColumn('roles', 'template_key')
            ? Role::whereNotNull('template_key')
                ->where('guard_name', 'api')
                ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        return collect($assigned)->merge($templates)->unique()->values()->all();
    }

    private function assertCanDelegate(array $permissionIds): void
    {
        if ($permissionIds === []) {
            return;
        }

        $actor = getAccountUser();
        abort_unless($actor, 401, 'Authenticated account user required.');

        $accessService = app(\App\Services\AccessPermissionService::class);
        if ($accessService->isAdmin($actor)) {
            return;
        }

        $requested = Permission::query()
            ->where('guard_name', 'api')
            ->whereIn('id', $permissionIds)
            ->where(fn ($query) => $query->whereNull('statut')->orWhere('statut', 1))
            ->pluck('name');
        $owned = collect($accessService->permissionNamesFor($actor));

        abort_unless(
            $requested->diff($owned)->isEmpty(),
            403,
            'You cannot grant permissions you do not possess.'
        );
    }
}

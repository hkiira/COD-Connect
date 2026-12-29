<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Permission;
use App\Models\Role;
use App\Services\AccessMutationService;
use App\Services\AccessPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class RoleController extends Controller
{
    private function isReservedAdminName(mixed $name): bool
    {
        return app(AccessMutationService::class)->isReservedAdminName($name);
    }

    private function isAdminProfile(mixed $profile): bool
    {
        return app(AccessMutationService::class)->isAdminProfile($profile);
    }

    public function index(Request $request)
    {
        $request = collect($request->query())->toArray();
        $filters = HelperFunctions::filterColumns($request, []);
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

        return HelperFunctions::getPagination(collect($roles), $filters['pagination']['per_page'], $filters['pagination']['current_page']);
    }

    public function create(Request $request)
    {
        $roles = [];

        if (isset($request['permissions']['inactive'])) {
            $model = 'App\\Models\\Permission';
            $roles['permissions']['inactive'] = FilterController::searchs(
                new Request($request['permissions']['inactive']),
                $model,
                ['id', 'name'],
                true,
                [['model' => 'App\\Models\\Role', 'title' => 'roles', 'search' => false]]
            );
        }

        return response()->json([
            'statut' => 1,
            'data' => $roles,
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            '*.name' => [
                'required',
                'max:255',
                function ($attribute, $value, $fail) {
                    if ($this->isReservedAdminName($value)) {
                        $fail('reserved admin role name');
                        return;
                    }
                    RestoreController::renameRemovedRecords('role', 'name', $value);
                    $titleModel = Role::where('name', $value)->first();
                    if ($titleModel) {
                        $fail('exist');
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

        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');

        $mutations = app(AccessMutationService::class);
        $accessService = app(AccessPermissionService::class);

        $roles = collect($request->all())->map(function ($role) use ($actor, $mutations, $accessService) {
            $data = collect($role);
            $requestedProfile = isset($data['access_profile']) && is_string($data['access_profile']) && trim($data['access_profile']) !== ''
                ? mb_strtolower(trim($data['access_profile']))
                : null;
            $autoSyncRequested = filter_var($data['auto_sync_permissions'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $autoSync = $autoSyncRequested && $requestedProfile !== null && !$this->isAdminProfile($requestedProfile);

            $permissionIds = $autoSync && $requestedProfile
                ? $accessService->permissionIdsForProfile($requestedProfile)
                : collect($data['permissions'] ?? [])->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->values()->all();

            return $mutations->createRole(
                actor: $actor,
                attributes: [
                    'name' => trim((string) $data['name']),
                    'statut' => isset($data['statut']) ? (int) $data['statut'] : 1,
                    'role_type_id' => (int) $data['role_type_id'],
                    'access_profile' => $autoSync ? $requestedProfile : null,
                    'auto_sync_permissions' => $autoSync,
                ],
                permissionIds: $permissionIds,
                attachToAccount: true,
                syncDefaults: $autoSync && $requestedProfile !== null,
                blockAdminPromotion: true,
            );
        });

        return response()->json([
            'statut' => 1,
            'data' => $roles,
        ]);
    }

    public function edit(Request $request, $id)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        $role = Role::whereIn('id', $this->accountRoleIds())->find($id);
        if (!$role) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ]);
        }
        if (isset($request['roleInfo'])) {
            $info = collect($role->only('name', 'statut'))->toArray();
            $data['roleInfo']['data'] = $info;
        }

        if (isset($request['permissions']['active'])) {
            $model = 'App\\Models\\Permission';
            $request['permissions']['active']['whereIn'][0] = ['table' => 'roles', 'column' => 'role_id', 'value' => $role->id];
            $data['permissions']['active'] = FilterController::searchs(
                new Request($request['permissions']['active']),
                $model,
                ['id', 'name'],
                true,
                [['model' => 'App\\Models\\Role', 'title' => 'roles', 'search' => false]]
            );
        }
        if (isset($request['permissions']['inactive'])) {
            $model = 'App\\Models\\Permission';
            $request['permissions']['inactive']['whereNotIn'][0] = ['table' => 'roles', 'column' => 'role_id', 'value' => $role->id];
            $data['permissions']['inactive'] = FilterController::searchs(
                new Request($request['permissions']['inactive']),
                $model,
                ['id', 'name'],
                true,
                [['model' => 'App\\Models\\Role', 'title' => 'roles', 'search' => false]]
            );
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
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
            '*.name' => [
                'required',
                'max:255',
                function ($attribute, $value, $fail) use ($request) {
                    if ($this->isReservedAdminName($value)) {
                        $fail('reserved admin role name');
                        return;
                    }
                    RestoreController::renameRemovedRecords('role', 'name', $value);
                    $index = str_replace(['*', '.name'], '', $attribute);
                    $roleId = $request->input("{$index}.id");
                    $nameModel = Role::where('name', $value)->first();
                    $idModel = Role::where('id', $roleId)->first();
                    if ($nameModel && $idModel && $nameModel->id !== $idModel->id) {
                        $fail('exist');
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

        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');
        $mutations = app(AccessMutationService::class);

        $roles = collect($request->all())->map(function ($roleData) use ($accountRoleIds, $actor, $mutations) {
            $roleAll = collect($roleData)->all();
            $role = Role::whereIn('id', $accountRoleIds)->findOrFail($roleAll['id']);

            $grantIds = collect($roleAll['permissionsToActive'] ?? [])
                ->filter(fn ($pid) => is_numeric($pid))
                ->map(fn ($pid) => (int) $pid)
                ->values()
                ->all();
            $revokeIds = collect($roleAll['permissionsToInactive'] ?? [])
                ->filter(fn ($pid) => is_numeric($pid))
                ->map(fn ($pid) => (int) $pid)
                ->values()
                ->all();

            return $mutations->updateRole(
                actor: $actor,
                role: $role,
                attributes: collect($roleAll)->only('name', 'statut', 'role_type_id')->all(),
                replacePermissionIds: null,
                grantPermissionIds: $grantIds,
                revokePermissionIds: $revokeIds,
                blockAdminRoleEdit: true,
                blockAdminPromotion: true,
            );
        });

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

        $mutations = app(AccessMutationService::class);
        if ($role->template_key || $mutations->isAdminRole($role)) {
            return response()->json([
                'statut' => 0,
                'data' => 'Standard or system roles cannot be deleted.',
            ], 422);
        }

        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');

        $mutations->deleteRole($actor, $role);

        return response()->json([
            'statut' => 1,
            'data' => $role,
        ]);
    }

    private function accountRoleIds(): array
    {
        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');

        return app(AccessMutationService::class)->accountRoleIds((int) $actor->account_id)->all();
    }
}

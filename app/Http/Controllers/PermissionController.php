<?php

namespace App\Http\Controllers;

use App\Models\AccountUser;
use App\Models\Permission;
use App\Services\AccessMutationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PermissionController extends Controller
{
    public function index(Request $request)
    {
        $request = collect($request->query())->toArray();
        $filters = HelperFunctions::filterColumns($request, []);
        if (isset($filters['roles']) && count($filters['roles']) > 0) {
            if ($filters['search']) {
                $permissions = Permission::with('roles')
                    ->where('guard_name', 'api')
                    ->whereHas('roles', function ($query) use ($filters) {
                        $query->whereIn('id', $filters['roles']);
                    })
                    ->orWhere('name', 'like', "%{$filters['search']}%")
                    ->orderBy($filters['sort'][0]['column'], $filters['sort'][0]['order'])
                    ->get();
            } else {
                $permissions = Permission::with('roles')
                    ->where('guard_name', 'api')
                    ->whereHas('roles', function ($query) use ($filters) {
                        $query->whereIn('id', $filters['roles']);
                    })
                    ->orderBy($filters['sort'][0]['column'], $filters['sort'][0]['order'])
                    ->get();
            }
        } else {
            $permissions = Permission::with('roles')
                ->where('guard_name', 'api')
                ->where('name', 'like', "%{$filters['search']}%")
                ->get();
        }

        return HelperFunctions::getPagination(collect($permissions), $filters['pagination']['per_page'], $filters['pagination']['current_page']);
    }

    public function create(Request $request)
    {
        $roles = [];

        if (isset($request['roles']['inactive'])) {
            $model = 'App\\Models\\Role';
            $roles['roles']['inactive'] = FilterController::searchs(
                new Request($request['roles']['inactive']),
                $model,
                ['id', 'name'],
                true,
                [['model' => 'App\\Models\\Permission', 'title' => 'permissions', 'search' => false]]
            );
        }

        return response()->json([
            'statut' => 1,
            'data' => $roles,
        ]);
    }

    public function store(Request $request)
    {
        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');

        $mutations = app(AccessMutationService::class);
        $accountRoleIds = $mutations->accountRoleIds((int) $actor->account_id)->all();

        $validator = Validator::make($request->all(), [
            '*.name' => [
                'required',
                'max:255',
                function ($attribute, $value, $fail) {
                    RestoreController::renameRemovedRecords('permission', 'name', $value);
                    $titleModel = Permission::where('name', $value)->where('guard_name', 'api')->first();
                    if ($titleModel) {
                        $fail('exist');
                    }
                },
            ],
            '*.roles' => 'sometimes|array',
            '*.roles.*' => [
                'integer',
                Rule::in($accountRoleIds),
            ],
            '*.permission_type_id' => 'required|exists:permission_types,id',
            '*.default_profiles' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }

        $permissions = collect($request->all())->map(function ($permission) use ($actor, $mutations) {
            $data = collect($permission);
            $roleIds = collect($data['roles'] ?? [])
                ->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            return $mutations->createPermission(
                actor: $actor,
                attributes: $data->only('name', 'statut', 'permission_type_id', 'default_profiles')->all(),
                assignRoleIds: $roleIds,
            );
        });

        return response()->json([
            'statut' => 1,
            'data' => $permissions,
        ]);
    }

    public function show($id)
    {
        $permission = Permission::where('guard_name', 'api')->find($id);
        if (!$permission) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }

        return response()->json([
            'statut' => 1,
            'data' => $permission,
        ]);
    }

    public function edit(Request $request, $id)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        $permission = Permission::where('guard_name', 'api')->find($id);
        if (!$permission) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }
        if (isset($request['permissionInfo'])) {
            $info = collect($permission->only('name', 'statut'))->toArray();
            $data['permissionInfo']['data'] = $info;
        }

        if (isset($request['roles']['active'])) {
            $model = 'App\\Models\\Role';
            $request['roles']['active']['whereIn'][0] = ['table' => 'permissions', 'column' => 'permission_id', 'value' => $permission->id];
            $data['roles']['active'] = FilterController::searchs(
                new Request($request['roles']['active']),
                $model,
                ['id', 'name'],
                true,
                [['model' => 'App\\Models\\Permission', 'title' => 'permissions', 'search' => false]]
            );
        }
        if (isset($request['roles']['inactive'])) {
            $model = 'App\\Models\\Role';
            $request['roles']['inactive']['whereNotIn'][0] = ['table' => 'permissions', 'column' => 'permission_id', 'value' => $permission->id];
            $data['roles']['inactive'] = FilterController::searchs(
                new Request($request['roles']['inactive']),
                $model,
                ['id', 'name'],
                true,
                [['model' => 'App\\Models\\Permission', 'title' => 'permissions', 'search' => false]]
            );
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function update(Request $request, $id, $local = false)
    {
        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');

        $mutations = app(AccessMutationService::class);
        $accountRoleIds = $mutations->accountRoleIds((int) $actor->account_id)->all();

        $validator = Validator::make($request->all(), [
            '*.id' => [
                'required',
                'integer',
                Rule::exists('permissions', 'id')->where(fn ($query) => $query->where('guard_name', 'api')),
            ],
            '*.name' => [
                'required',
                'max:255',
                function ($attribute, $value, $fail) use ($request) {
                    RestoreController::renameRemovedRecords('permission', 'name', $value);
                    $index = str_replace(['*', '.name'], '', $attribute);
                    $permId = $request->input("{$index}.id");
                    $nameModel = Permission::where('name', $value)->where('guard_name', 'api')->first();
                    $idModel = Permission::where('id', $permId)->where('guard_name', 'api')->first();
                    if ($nameModel && $idModel && $nameModel->id !== $idModel->id) {
                        $fail('exist');
                    }
                },
            ],
            '*.rolesToActive' => 'sometimes|array',
            '*.rolesToActive.*' => ['integer', Rule::in($accountRoleIds)],
            '*.rolesToInactive' => 'sometimes|array',
            '*.rolesToInactive.*' => ['integer', Rule::in($accountRoleIds)],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }

        $permissions = collect($request->all())->map(function ($permissionData) use ($actor, $mutations) {
            $all = collect($permissionData)->all();
            $permission = Permission::where('guard_name', 'api')->find($all['id']);
            abort_unless($permission !== null, 404, 'Permission not found.');

            $rolesToActive = collect($all['rolesToActive'] ?? [])
                ->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)
                ->filter(fn ($rid) => is_numeric($rid))
                ->map(fn ($rid) => (int) $rid)
                ->values()
                ->all();
            $rolesToInactive = collect($all['rolesToInactive'] ?? [])
                ->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)
                ->filter(fn ($rid) => is_numeric($rid))
                ->map(fn ($rid) => (int) $rid)
                ->values()
                ->all();

            return $mutations->updatePermission(
                actor: $actor,
                permission: $permission,
                attributes: collect($all)->only('name', 'statut', 'permission_type_id', 'default_profiles')->all(),
                rolesToActive: $rolesToActive,
                rolesToInactive: $rolesToInactive,
            );
        });

        return response()->json([
            'statut' => 1,
            'data' => $permissions,
        ]);
    }

    public function destroy($id)
    {
        $permission = Permission::where('guard_name', 'api')->find($id);
        if (!$permission) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }

        $mutations = app(AccessMutationService::class);
        if ($mutations->isProtectedCatalogPermission((string) $permission->name)) {
            return response()->json([
                'statut' => 0,
                'data' => 'Built-in catalog permissions cannot be deleted.',
            ], 422);
        }

        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');

        $mutations->deletePermission($actor, $permission);

        return response()->json([
            'statut' => 1,
            'data' => $permission,
        ]);
    }
}

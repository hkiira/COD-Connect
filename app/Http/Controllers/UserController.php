<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\HelperFunctions;
use App\Models\Account;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\AccountUser;
use App\Models\Image;
use App\Models\Role;
use App\Models\Permission;
use App\Models\DefaultCode;
use App\Services\AccessMutationService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{

    public static function index(Request $request, $local = 0, $columns = ['id', 'code', 'name', 'statut', 'account_user_id', 'firstname', 'lastname', 'email', 'cin', 'created_at', 'addresses', 'phones', 'warehouses', 'permissions', 'roles', 'images'], $paginate = true)
    {

        $request = $request->toArray();
        $searchUsers = [];
        $hasRelationFilter = false;
        $account = getAccountUser()->account_id;
        if (isset($request['roles']) && array_filter($request['roles'], function ($value) {
            return $value !== null;
        })) {
            $hasRelationFilter = true;
            $roles = Role::whereIn('id', $request['roles'])->get();
            $searchUsers = array_merge($searchUsers, $roles->flatMap(function ($role) use ($account) {
                return $role->accountUsers->where('account_id', $account)->map(function ($accountUser) {
                    return $accountUser->user->id ?? null;
                });
            })->filter()->values()->toArray());
        }
        if (isset($request['permissions']) && array_filter($request['permissions'], function ($value) {
            return $value !== null;
        })) {
            $hasRelationFilter = true;
            $permission = Permission::whereIn('id', $request['permissions'])->get();
            $searchUsers = array_merge($searchUsers, $permission->flatMap(function ($permission) use ($account) {
                return $permission->accountUsers->where('account_id', $account)->map(function ($accountUser) {
                    return $accountUser->user->id ?? null;
                });
            })->filter()->values()->toArray());
        }
        if (isset($request['warehouses']) && array_filter($request['warehouses'], function ($value) {
            return $value !== null;
        })) {
            $hasRelationFilter = true;
            $warehouses = Warehouse::where('account_id', $account)->whereIn('id', $request['warehouses'])->get();
            $searchUsers = array_merge($searchUsers, $warehouses->flatMap(function ($warehouse) use ($account) {
                return $warehouse->accountUsers->where('account_id', $account)->map(function ($accountUser) {
                    return $accountUser->user->id ?? null;
                });
            })->filter()->values()->toArray());
        }
        $filters = HelperFunctions::filterColumns($request, $columns);
        $model = 'App\\Models\\User';

        $request['whereIn'][0] = ['table' => 'accounts', 'column' => 'account_id', 'value' => $account];
        if ($hasRelationFilter) {
            $request['whereArray'] = ['column' => 'id', 'values' => array_values(array_unique($searchUsers))];
        }
        $users = FilterController::searchs(new Request($request), $model, ['id', 'code', 'name', 'statut', 'firstname', 'lastname', 'email', 'cin', 'created_at'], false, []);
        $users = $users->map(function ($user) use ($account) {
            $accountUser = $user->accountUsers->where('account_id', $account)->first();
            $userData = $user->only('id', 'code', 'name', 'statut', 'firstname', 'lastname', 'email', 'cin', 'created_at');
            $userData['images'] = $user->images->sortBy(['created_at', 'DESC']);
            $userData['id'] = $accountUser?->id;
            $userData['addresses'] = $user->addresses->map(function ($address) {
                $city = $address->city ? $address->city->title : "";
                $region = $address->city ? $address->city->region ? $address->city->region->title : "" : "";
                $country = $address->city ? $address->city->region ? $address->city->region->country ? $address->city->region->country->title : "" : "" : "";
                return [
                    'id' => $address->id,
                    'title' => $address->title,
                    'city' => $city,
                    'region' => $region,
                    'country' => $country
                ];
            });
            $userData['phones'] = $user->phones->map(function ($phone) {
                return [
                    'id' => $phone->id,
                    'title' => $phone->title,
                    'phoneTypes' => $phone->phoneTypes,
                ];
            });
            $userData['warehouses'] = $accountUser
                ? $accountUser->activeWarehouses->map(function ($activeWarehouse) {
                    return [
                        'id' => $activeWarehouse->id,
                        'title' => $activeWarehouse->title,
                    ];
                })
                : collect();
            $userData['permissions'] = $accountUser ? $accountUser->permissions : collect();
            $userData['roles'] = $accountUser ? $accountUser->roles : collect();
            return $userData;
        });
        $dataPagination = HelperFunctions::getPagination($users, $filters['pagination']['per_page'], $filters['pagination']['current_page']);
        if ($local == 1) {
            if ($paginate == true) {
                return $dataPagination;
            } else {
                return $users->toArray();
            }
        }
        return $dataPagination;
    }

    public function create(Request $request)
    {
        $request = collect($request->query())->toArray();
        $data = [];

        if (isset($request['warehouses']['inactive'])) {
            $model = 'App\\Models\\Warehouse';
            //permet de récupérer la liste des regions inactive filtrés
            $request['warehouses']['inactive']['inAccount'] = ['account_id', getAccountUser()->account_id];
            $request['warehouses']['inactive']['where'] = ["column" => 'warehouse_type_id', "value" => 1];
            $data['warehouses']['inactive'] = FilterController::searchs(new Request($request['warehouses']['inactive']), $model, ['id', 'title'], true);
        }
        if (isset($request['roles']['inactive'])) {
            $model = 'App\\Models\\Role';
            //permet de récupérer la liste des regions inactive filtrés
            $data['roles']['inactive'] = FilterController::searchs(new Request($request['roles']['inactive']), $model, ['id', 'name'], true);
        }
        if (isset($request['permissions']['inactive'])) {
            $model = 'App\\Models\\Permission';
            //permet de récupérer la liste des regions inactive filtrés
            $data['permissions']['inactive'] = FilterController::searchs(new Request($request['permissions']['inactive']), $model, ['id', 'name'], true, [['model' => 'App\\Models\\Role', 'title' => 'roles', 'search' => false]]);
        }
        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }
    public static function store(Request $requests, $local = 0, $account = null)
    {
        $mutations = null;
        $actor = null;
        if ($local == 0) {
            $actor = getAccountUser();
            abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');
            $mutations = app(AccessMutationService::class);
            $accountRoleIds = $mutations->accountRoleIds((int) $actor->account_id)->all();

            $phoneableType = "App\Models\User";
            $validator = Validator::make($requests->except('_method'), [
                '*.name' => 'unique:users,name|required|max:255',
                '*.firstname' => 'required|max:255',
                '*.lastname' => 'required|max:255',
                '*.email' => 'required|email|unique:users,email',
                '*.password' => 'required|min:8|confirmed',
                '*.password_confirmation' => 'required',
                '*.phones.*.title' => [
                    'string',
                    function ($attribute, $value, $fail) use ($phoneableType, $actor) {
                        $phone = \App\Models\Phone::where(['title' => $value, 'account_id' => $actor->account_id])->first();
                        if ($phone) {
                            $isUnique = \App\Models\Phoneable::where('phone_id', $phone->id)
                                ->where('phoneable_type', $phoneableType)
                                ->first();
                            if ($isUnique) {
                                $fail('exist.');
                            }
                        }
                    },
                ],
                '*.phones.*.phoneTypes.*' => 'required|exists:phone_types,id',
                '*.addresses.*.title' => 'max:255',
                '*.addresses.*.city_id' => 'exists:cities,id|max:255',
                '*.warehouses.*' => [
                    function ($attribute, $value, $fail) use ($actor) {
                        $warehouse = Warehouse::where(['id' => $value, 'warehouse_type_id' => 1])->first();
                        if ($warehouse == null) {
                            $fail('not exist');
                        } elseif ($warehouse->account_id !== $actor->account_id) {
                            $fail('not exist');
                        }
                    },
                ],
                '*.roles.*' => ['integer', Rule::in($accountRoleIds)],
                '*.permissions.*' => ['integer', Rule::exists('permissions', 'id')->where(fn ($q) => $q->where('guard_name', 'api'))],
                '*.newPrincipalImage' => 'image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                '*.principalImage' => [
                    'max:255',
                    function ($attribute, $value, $fail) use ($actor) {
                        $principalImage = Image::where('id', $value)->first();
                        if ($principalImage && $principalImage->account_id !== $actor->account_id) {
                            $fail('not exist');
                        }
                    },
                ],
            ]);
            if ($validator->fails()) {
                return response()->json([
                    'statut' => 0,
                    'data' => $validator->errors(),
                ], 422);
            }
        }
        $users = collect($requests->except('_method'))->map(function ($request) use ($local, $account, $actor, $mutations) {
            $accountId = ($local == 1) ? $account->id : (int) $actor->account_id;
            $roleIds = collect($request['roles'] ?? [])
                ->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $permissionIds = collect($request['permissions'] ?? [])
                ->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($local == 0 && $mutations !== null && $actor !== null) {
                $roleIds = $mutations->allowedRoleIds($accountId, $roleIds);
                $permissionIds = $mutations->allowedPermissionIds($permissionIds);
                $mutations->ensureAssignable($actor, $roleIds, $permissionIds);
            }

            $request['password'] = Hash::make($request['password']);
            $request['statut'] = 1;
            $request['code'] = DefaultCodeController::getCode('User');
            $user_only = collect($request)->only('name', 'created_at', 'updated_at', 'firstname', 'lastname', 'email', 'cin', 'birthday', 'password', 'statut', 'code');
            $user = User::create($user_only->all());
            $accountUser = AccountUser::create([
                'code' => $user->cin,
                'user_id' => $user->id,
                'account_id' => $accountId,
                'statut' => 1,
            ]);
            if (isset($request['phones'])) {
                $request_phone = new Request($request['phones']);
                PhoneController::store($request_phone, 1, $user);
            }

            if (isset($request['addresses'])) {
                $request_address = new Request($request['addresses']);
                AddressController::store($request_address, 1, $user);
            }

            if (isset($request['warehouses'])) {
                foreach ($request['warehouses'] as $warehouseId) {
                    $warehouse = Warehouse::find($warehouseId);
                    if ($warehouse) {
                        $warehouse->accountUsers()->attach($accountUser, ['created_at' => now(), 'updated_at' => now()]);
                        $warehouse->save();
                    }
                }
            }

            if ($local == 0 && $mutations !== null && $actor !== null) {
                $mutations->syncUserRoles($accountUser, $roleIds);
                $mutations->syncUserPermissions($accountUser, $permissionIds);
                $mutations->bumpAccessVersion($accountUser);
                $mutations->audit($actor, 'user.created', 'AccountUser', (int) $accountUser->id, null, [
                    'id' => (int) $accountUser->id,
                    'user_id' => (int) $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'statut' => (int) $accountUser->statut,
                    'role_ids' => $roleIds,
                    'direct_permission_ids' => $permissionIds,
                ]);
            } else {
                foreach ($roleIds as $roleId) {
                    $role = Role::find($roleId);
                    if ($role) {
                        $accountUser->assignRole($role);
                    }
                }
                foreach ($permissionIds as $permissionId) {
                    $permission = Permission::find($permissionId);
                    if ($permission) {
                        $accountUser->givePermissionTo($permission);
                    }
                }
            }

            if (isset($request['principalImage'])) {
                $image = Image::find($request['principalImage']);
                $user->images()->syncWithoutDetaching([
                    $image->id => [
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                ]);
            } elseif (isset($request['newPrincipalImage'])) {
                $images[]['image'] = $request['newPrincipalImage'];
                $imageData = [
                    'title' => $user->name,
                    'type' => 'user',
                    'image_type_id' => 5,
                    'images' => $images,
                ];
                ImageController::store(new Request([$imageData]), $user);
            }

            return User::with('images', 'phones', 'addresses')->find($user->id);
        });
        if ($local == 1) {
            return $users;
        }
        return response()->json([
            'statut' => 1,
            'data' => $users,
        ]);
    }


    public function show($id)
    {
        //
    }

    public function edit(Request $request, $id)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        $accountUser = $this->accountUser($id);
        $accountUser?->load(['user.images', 'user.addresses.city', 'user.phones.PhoneTypes']);

        if (!$accountUser)
            return response()->json([
                'statut' => 0,
                'data' => 'not exist'
            ]);
        if (isset($request['userInfo'])) {
            $data["userInfo"]['data'] = $accountUser->user;
        }
        if (isset($request['warehouses']['active'])) {
            $model = 'App\\Models\\Warehouse';
            //permet de récupérer la liste des regions inactive filtrés
            $request['warehouses']['active']['whereIn'][0] = ['table' => 'accountUsers', 'column' => 'account_user_id', 'value' => $accountUser->id];
            $request['warehouses']['active']['where'] = ["column" => 'warehouse_type_id', "value" => 1];
            $data['warehouses']['active'] = FilterController::searchs(new Request($request['warehouses']['active']), $model, ['id', 'title'], true);
        }
        if (isset($request['warehouses']['inactive'])) {
            $model = 'App\\Models\\Warehouse';
            //permet de récupérer la liste des regions inactive filtrés
            $request['warehouses']['inactive']['inAccount'] = ['account_id', getAccountUser()->account_id];
            $request['warehouses']['inactive']['whereNotIn'][0] = ['table' => 'accountUsers', 'column' => 'account_user_id', 'value' => $accountUser->id];
            $request['warehouses']['inactive']['where'] = ["column" => 'warehouse_type_id', "value" => 1];
            $data['warehouses']['inactive'] = FilterController::searchs(new Request($request['warehouses']['inactive']), $model, ['id', 'title'], true);
        }
        if (isset($request['permissions']['active'])) {
            $model = 'App\\Models\\Permission';
            $request['permissions']['active']['whereArray'] = ['column' => 'id', 'values' => $accountUser->permissions->pluck('id')->toArray()];
            $data['permissions']['active'] = FilterController::searchs(new Request($request['permissions']['active']), $model, ['id', 'name'], true, [['model' => 'App\\Models\\Role', 'title' => 'roles', 'search' => false]]);
        }
        if (isset($request['permissions']['inactive'])) {
            $model = 'App\\Models\\Permission';
            $request['permissions']['inactive']['whereNotArray'] = ['column' => 'id', 'values' => $accountUser->permissions->pluck('id')->toArray()];
            $data['permissions']['inactive'] = FilterController::searchs(new Request($request['permissions']['inactive']), $model, ['id', 'name'], true, [['model' => 'App\\Models\\Role', 'title' => 'roles', 'search' => false]]);
        }
        if (isset($request['roles']['active'])) {
            $model = 'App\\Models\\Role';
            $request['roles']['active']['whereArray'] = ['column' => 'id', 'values' => $accountUser->roles->pluck('id')->toArray()];
            $data['roles']['active'] = FilterController::searchs(new Request($request['roles']['active']), $model, ['id', 'name'], true, [['model' => 'App\\Models\\Permission', 'title' => 'permissions', 'search' => false]]);
        }
        if (isset($request['roles']['inactive'])) {
            $model = 'App\\Models\\Role';
            $request['roles']['inactive']['whereNotArray'] = ['column' => 'id', 'values' => $accountUser->roles->pluck('id')->toArray()];
            $data['roles']['inactive'] = FilterController::searchs(new Request($request['roles']['inactive']), $model, ['id', 'name'], true, [['model' => 'App\\Models\\Permission', 'title' => 'permissions', 'search' => false]]);
        }


        return response()->json([
            'statut' => 1,
            'data' => $data
        ]);
    }

    public function update(Request $requests)
    {
        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');
        $mutations = app(AccessMutationService::class);
        $accountRoleIds = $mutations->accountRoleIds((int) $actor->account_id)->all();

        $rawItems = $requests->except('_method');
        foreach ($rawItems as $item) {
            if (is_array($item) && isset($item['id']) && !$this->findAccountUser($item['id'])) {
                return response()->json(['statut' => 0, 'data' => 'not exist'], 404);
            }
        }

        $phoneableType = "App\Models\User";
        $validator = Validator::make($rawItems, [
            '*.id' => [
                'required',
                'integer',
                function ($attribute, $value, $fail) {
                    if (!$this->findAccountUser($value)) {
                        $fail('not exist');
                    }
                },
            ],
            '*.name' => [
                'max:255',
                function ($attribute, $value, $fail) use ($requests) {
                    RestoreController::renameRemovedRecords('user', 'name', $value);
                    $index = explode('.', $attribute)[0];
                    $accountUserId = $requests->input("{$index}.id");
                    $accountUser = $this->findAccountUser($accountUserId);
                    $userId = $accountUser ? $accountUser->user_id : null;
                    $nameModel = User::where('name', $value)->orderBy('created_at', 'desc')->first();
                    if ($nameModel && $userId !== null && $userId != $nameModel->id) {
                        $fail('exist');
                    }
                },
            ],
            '*.email' => [
                'sometimes',
                'required',
                'email',
                function ($attribute, $value, $fail) use ($requests) {
                    $rowIndex = explode('.', $attribute)[0];
                    $accountUser = $this->findAccountUser($requests->input("{$rowIndex}.id"));
                    $currentUserId = $accountUser?->user_id;
                    $exists = User::where('email', $value)
                        ->when($currentUserId !== null, fn ($q) => $q->where('id', '!=', $currentUserId))
                        ->exists();
                    if ($exists) {
                        $fail('exist');
                    }
                },
            ],
            '*.statut' => 'nullable|integer|in:0,1',
            '*.password' => 'nullable|string|min:8|confirmed',
            '*.phones.*.title' => [
                'string',
                function ($attribute, $value, $fail) use ($phoneableType, $requests, $actor) {
                    $rowIndex = explode('.', $attribute)[0];
                    $accountUser = $this->findAccountUser($requests->input("{$rowIndex}.id"));
                    $currentUserId = $accountUser?->user_id;
                    $phone = \App\Models\Phone::where(['title' => $value, 'account_id' => $actor->account_id])->first();
                    if ($phone) {
                        $takenByOther = \App\Models\Phoneable::where('phone_id', $phone->id)
                            ->where('phoneable_type', $phoneableType)
                            ->when($currentUserId !== null, fn ($q) => $q->where('phoneable_id', '!=', $currentUserId))
                            ->exists();
                        if ($takenByOther) {
                            $fail("A phone '$value' number already taken.");
                        }
                    }
                },
            ],
            '*.phones.*.phone_type_id' => 'exists:phone_types,id|max:255',
            '*.addresses.*.title' => 'max:255',
            '*.warehousestoActive.*' => [
                function ($attribute, $value, $fail) use ($actor) {
                    $warehouse = Warehouse::where(['id' => $value, 'warehouse_type_id' => 1])->first();
                    if ($warehouse == null || $warehouse->account_id !== $actor->account_id) {
                        $fail('not exist');
                    }
                },
            ],
            '*.warehousestoInactive.*' => [
                function ($attribute, $value, $fail) use ($actor) {
                    $warehouse = Warehouse::where(['id' => $value, 'warehouse_type_id' => 1])->first();
                    if ($warehouse == null || $warehouse->account_id !== $actor->account_id) {
                        $fail('not exist');
                    }
                },
            ],
            '*.rolesToActive' => 'sometimes|array',
            '*.rolesToActive.*' => [
                function ($attribute, $value, $fail) use ($accountRoleIds) {
                    $roleId = is_array($value) ? ($value['id'] ?? null) : $value;
                    if (!is_numeric($roleId) || !in_array((int) $roleId, $accountRoleIds, true)) {
                        $fail('not exist');
                    }
                },
            ],
            '*.rolesToInactive' => 'sometimes|array',
            '*.rolesToInactive.*' => [
                function ($attribute, $value, $fail) use ($accountRoleIds) {
                    $roleId = is_array($value) ? ($value['id'] ?? null) : $value;
                    if (!is_numeric($roleId) || !in_array((int) $roleId, $accountRoleIds, true)) {
                        $fail('not exist');
                    }
                },
            ],
            '*.permissionsToActive.*' => ['integer', Rule::exists('permissions', 'id')->where(fn ($q) => $q->where('guard_name', 'api'))],
            '*.permissionsToInactive.*' => ['integer', Rule::exists('permissions', 'id')->where(fn ($q) => $q->where('guard_name', 'api'))],
            '*.addresses.*.city_id' => 'exists:cities,id|max:255',
            '*.newPrincipalImage' => 'image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            '*.principalImage' => [
                'max:255',
                function ($attribute, $value, $fail) use ($actor) {
                    $principalImage = Image::where('id', $value)->first();
                    if ($principalImage && $principalImage->account_id !== $actor->account_id) {
                        $fail('not exist');
                    }
                },
            ],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }

        $extractIds = static function (mixed $list): array {
            if (!is_array($list)) {
                return [];
            }
            return collect($list)
                ->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        };

        $users = collect($rawItems)->map(function ($request) use ($actor, $mutations, $extractIds) {
            $accountUser = $this->findAccountUser($request['id']);
            abort_unless($accountUser !== null, 404, 'User not found in this account.');

            $userOnly = collect($request)->only('name', 'firstname', 'lastname', 'email', 'cin', 'birthday', 'statut', 'password')->all();
            if (array_key_exists('password', $userOnly) && empty($userOnly['password'])) {
                unset($userOnly['password']);
            }
            $newStatut = array_key_exists('statut', $request) && $request['statut'] !== null
                ? (int) $request['statut']
                : null;

            $rolesToActive = $extractIds($request['rolesToActive'] ?? []);
            $rolesToInactive = $extractIds($request['rolesToInactive'] ?? []);
            $permissionsToActive = $extractIds($request['permissionsToActive'] ?? []);
            $permissionsToInactive = $extractIds($request['permissionsToInactive'] ?? []);

            $updatedAccountUser = $mutations->updateUserMembership(
                actor: $actor,
                target: $accountUser,
                userData: $userOnly,
                newStatut: $newStatut,
                replaceRoleIds: null,
                replacePermissionIds: null,
                rolesToActive: $rolesToActive,
                rolesToInactive: $rolesToInactive,
                permissionsToActive: $permissionsToActive,
                permissionsToInactive: $permissionsToInactive,
            );

            $user = User::findOrFail($updatedAccountUser->user_id);

            if (isset($request['phones'])) {
                PhoneController::store(new Request($request['phones']), 1, $user);
            }
            if (isset($request['addresses'])) {
                AddressController::store(new Request($request['addresses']), 1, $user);
            }
            if (isset($request['warehousesToInactive'])) {
                foreach ($request['warehousesToInactive'] as $warehouseId) {
                    $warehouse = Warehouse::where('account_id', $actor->account_id)->find($warehouseId);
                    if ($warehouse) {
                        $warehouse->accountUsers()->detach($updatedAccountUser);
                        $warehouse->save();
                    }
                }
            }
            if (isset($request['warehousesToActive'])) {
                foreach ($request['warehousesToActive'] as $warehouseId) {
                    $warehouse = Warehouse::where('account_id', $actor->account_id)->find($warehouseId);
                    if ($warehouse) {
                        $warehouse->accountUsers()->syncWithoutDetaching([$updatedAccountUser->id => ['created_at' => now(), 'updated_at' => now()]]);
                        $warehouse->save();
                    }
                }
            }

            if (isset($request['principalImage'])) {
                $user->images()->detach($user->images->pluck('id')->toArray());
                $image = Image::find($request['principalImage']);
                if ($image) {
                    $user->images()->syncWithoutDetaching([
                        $image->id => [
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                    ]);
                }
            } elseif (isset($request['newPrincipalImage'])) {
                $images[]['image'] = $request['newPrincipalImage'];
                $imageData = [
                    'title' => $user->name,
                    'type' => 'user',
                    'image_type_id' => 5,
                    'images' => $images,
                ];
                ImageController::store(new Request([$imageData]), $user);
            }

            return User::with('images', 'phones', 'addresses')->find($user->id);
        });

        return response()->json([
            'statut' => 1,
            'data' => $users,
        ]);
    }

    public function destroy($id)
    {
        $actor = getAccountUser();
        abort_unless($actor instanceof AccountUser, 401, 'Authenticated account user required.');

        $accountUser = $this->findAccountUser($id);
        if (!$accountUser) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }

        $user = app(AccessMutationService::class)->deactivateUserMembership($actor, $accountUser);

        return response()->json([
            'statut' => 1,
            'data' => $user,
        ]);
    }

    private function findAccountUser(int|string|null $id): ?AccountUser
    {
        if ($id === null || $id === '') {
            return null;
        }

        return AccountUser::where('account_id', getAccountUser()->account_id)
            ->where(fn ($query) => $query->whereKey($id)->orWhere('user_id', $id))
            ->with('user')
            ->first();
    }

    private function accountUser(int|string $id): AccountUser
    {
        return AccountUser::where('account_id', getAccountUser()->account_id)
            ->where(fn ($query) => $query->whereKey($id)->orWhere('user_id', $id))
            ->with('user')
            ->firstOrFail();
    }
}

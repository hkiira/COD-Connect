<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Permission;
use App\Models\PermissionType;
use App\Models\Role;
use App\Models\RoleType;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccessMutationService;
use App\Services\AccessPermissionService;
use App\Services\OperationsOverviewService;
use App\Support\DateRangeNormalizer;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Central account-scoped administration of users, roles and permissions.
 */
class AccessControlController extends Controller
{
    public function __construct(
        private readonly AccessPermissionService $accessPermissions,
        private readonly AccessMutationService $mutations,
    ) {
    }

    public function index(): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.view');

        $accountId = (int) $actor->account_id;
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id');
        $roleIds = $this->mutations->accountRoleIds($accountId, $accountUserIds->all());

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

        $warehouses = Warehouse::query()
            ->where('account_id', $accountId)
            ->where('warehouse_type_id', 1)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('statut')->orWhere('statut', 1))
            ->orderBy('title')
            ->get(['id', 'code', 'title']);

        $usedRoleIds = $users->flatMap(fn ($user) => collect($user['role_ids']))->unique()->values();

        return response()->json([
            'statut' => 1,
            'data' => [
                'account' => ['id' => $accountId],
                'current_account_user_id' => (int) $actor->id,
                'users' => $users->values(),
                'roles' => $rolePayload,
                'permissions' => $permissionPayload,
                'warehouses' => $warehouses,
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
        $roleIds = $this->ids($request->input('role_ids', $request->input('roles', [])));
        $permissionIds = $this->ids($request->input('permission_ids', $request->input('permissions', [])));
        $hasPassword = filled($data['password'] ?? null);

        $accountUser = $this->mutations->createUserMembership($actor, $data, $roleIds, $permissionIds, $hasPassword);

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
        abort_if($accountUser->id === $actor->id && array_key_exists('role_ids', $request->all()), 422, 'You cannot change your own access assignments.');

        $data = $this->validatedUserData($request, true, $accountUser);
        $roleIds = $this->ids($request->input('role_ids', $request->input('roles', [])));
        $permissionIds = $this->ids($request->input('permission_ids', $request->input('permissions', [])));
        $userData = collect($data)->only(['name', 'firstname', 'lastname', 'email', 'cin', 'birthday', 'statut', 'password'])->all();
        $newStatut = isset($data['statut']) ? (int) $data['statut'] : (int) $accountUser->statut;

        $accountUser = $this->mutations->updateUserMembership(
            actor: $actor,
            target: $accountUser,
            userData: $userData,
            newStatut: $newStatut,
            replaceRoleIds: $roleIds,
            replacePermissionIds: $permissionIds,
        );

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
            : $this->ids($request->input('permission_ids', []));

        $role = $this->mutations->createRole(
            actor: $actor,
            attributes: [
                'name' => $data['name'],
                'statut' => (int) ($data['statut'] ?? 1),
                'role_type_id' => $data['role_type_id'] ?? null,
                'access_profile' => $autoSync ? $profileKey : null,
                'auto_sync_permissions' => $autoSync,
            ],
            permissionIds: $permissionIds,
            attachToAccount: true,
            syncDefaults: false,
            blockAdminPromotion: !$this->accessPermissions->isAdmin($actor),
        );

        return response()->json(['statut' => 1, 'data' => $this->rolePayload($role)], 201);
    }

    public function updateRole(Request $request, int $roleId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'roles.manage');
        $role = $this->accountRole($roleId, (int) $actor->account_id);
        abort_if($role->template_key, 422, 'Standard roles must be customized before editing.');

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
            : $this->ids($request->input('permission_ids', []));

        $updated = $this->mutations->updateRole(
            actor: $actor,
            role: $role,
            attributes: [
                'name' => $data['name'],
                'statut' => (int) ($data['statut'] ?? $role->statut ?? 1),
                'role_type_id' => $data['role_type_id'] ?? null,
                'access_profile' => $autoSync ? $profileKey : null,
                'auto_sync_permissions' => $autoSync,
            ],
            replacePermissionIds: $permissionIds,
            blockAdminRoleEdit: false,
            blockAdminPromotion: !$this->accessPermissions->isAdmin($actor),
        );

        return response()->json(['statut' => 1, 'data' => $this->rolePayload($updated)]);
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

        $role = $this->mutations->customizeRole($actor, $template);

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

        $permission = $this->mutations->createPermission($actor, $data);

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

        $count = $this->mutations->syncDefaults($actor, $roleId);
        return response()->json(['statut' => 1, 'data' => ['synchronized_roles' => $count]]);
    }

    public function securityHealth(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        abort_unless($this->accessPermissions->isAdmin($actor), 403, 'Administrator access required.');

        $routeCoverage = $this->accessPermissions->auditRouteCoverage();
        $defaultsDrift = $this->accessPermissions->defaultSyncReport(null, (int) $actor->account_id);

        $status = 'healthy';
        if (($routeCoverage['route_fallback'] ?? 'deny') !== 'deny') {
            $status = 'critical';
        } elseif (
            ($routeCoverage['unclassified_count'] ?? 0) > 0
            || !empty($defaultsDrift['missing_templates'])
            || (int) ($defaultsDrift['missing_permission_pairs'] ?? 0) > 0
        ) {
            $status = 'warning';
        }

        return response()->json([
            'statut' => 1,
            'data' => [
                'checked_at' => now()->toIso8601String(),
                'status' => $status,
                'route_coverage' => $routeCoverage,
                'defaults_drift' => $defaultsDrift,
            ],
        ]);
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

        $endsAtRules = ['nullable', 'date'];
        if ($request->filled('starts_at')) {
            $endsAtRules[] = 'after_or_equal:starts_at';
        }

        $data = $request->validate([
            'permission_id' => ['required', 'integer', 'exists:permissions,id'],
            'effect' => ['required', Rule::in(['allow', 'deny'])],
            'reason' => ['nullable', 'string', 'max:500'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => $endsAtRules,
        ]);

        $startsAtDb = $this->mutations->parseOverrideTimestamp($data['starts_at'] ?? null);
        $endsAtDb = $this->mutations->parseOverrideTimestamp($data['ends_at'] ?? null);
        if ($startsAtDb !== null && $endsAtDb !== null && $endsAtDb < $startsAtDb) {
            throw ValidationException::withMessages([
                'ends_at' => ['The end date must be on or after the start date.'],
            ]);
        }

        $permission = Permission::query()->whereKey($data['permission_id'])->where('guard_name', 'api')->firstOrFail();

        $effective = $this->mutations->upsertOverride(
            actor: $actor,
            target: $target,
            permission: $permission,
            effect: $data['effect'],
            reason: $data['reason'] ?? null,
            startsAtDb: $startsAtDb,
            endsAtDb: $endsAtDb,
        );

        return response()->json(['statut' => 1, 'data' => $effective]);
    }

    public function deleteOverride(Request $request, int $accountUserId, int $permissionId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'permissions.manage');
        $target = $this->accountUser($accountUserId);

        $effective = $this->mutations->deleteOverride($actor, $target, $permissionId);

        return response()->json(['statut' => 1, 'data' => $effective]);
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

        $effective = $this->mutations->updateScope(
            actor: $actor,
            target: $target,
            module: $data['module'],
            scopeType: $data['scope_type'],
            scopeValue: $data['scope_value'] ?? [],
        );

        return response()->json(['statut' => 1, 'data' => $effective]);
    }

    public function issueActivation(Request $request, int $accountUserId): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.manage');
        $target = $this->accountUser($accountUserId);
        $this->mutations->assertActorCanMutateTarget($actor, $target);

        $activation = $this->createActivationToken($actor, $target);
        $this->mutations->audit($actor, 'user.activation.issued', 'AccountUser', $target->id, null, [
            'expires_at' => $activation['expires_at']->toIso8601String(),
        ]);

        return response()->json(['statut' => 1, 'data' => ['url' => $activation['url'], 'expires_at' => $activation['expires_at']]], 201);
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
            $this->mutations->bumpAccessVersion($accountUser);
            DB::table('user_activation_tokens')->where('id', $activation->id)->update(['used_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['statut' => 1, 'message' => 'Account activated.']);
    }

    public function auditIndex(Request $request): \Illuminate\Http\JsonResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.view');
        abort_unless($this->accessPermissions->hasTable('access_audit_logs'), 503, 'Access audit storage is not available.');

        $accountId = (int) $actor->account_id;
        $perPage = min(max(1, $request->integer('per_page', 50)), 100);
        $paginator = $this->buildAuditQuery($request, $accountId)
            ->orderByDesc('logs.id')
            ->paginate($perPage);

        $paginator->setCollection($this->enrichAuditRows($paginator->getCollection()));

        return response()->json(['statut' => 1, 'data' => $paginator]);
    }

    public function auditExport(Request $request): StreamedResponse
    {
        $actor = $this->actor();
        $this->ensurePermission($actor, 'users.view');
        abort_unless($this->accessPermissions->hasTable('access_audit_logs'), 503, 'Access audit storage is not available.');

        $accountId = (int) $actor->account_id;
        $query = $this->buildAuditQuery($request, $accountId)->orderByDesc('logs.id');
        $filename = 'access-audit-logs-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Date',
                'Action',
                'Actor',
                'Actor Email',
                'Subject Type',
                'Subject',
                'Reason',
                'Changes Summary',
                'IP Address',
            ]);

            $query->chunk(500, function ($rows) use ($out) {
                $enriched = $this->enrichAuditRows($rows);
                foreach ($enriched as $entry) {
                    $changesSummary = collect($entry['changes'] ?? [])
                        ->map(function (array $change) {
                            $before = is_scalar($change['before']) || $change['before'] === null
                                ? ($change['before'] ?? 'null')
                                : json_encode($change['before']);
                            $after = is_scalar($change['after']) || $change['after'] === null
                                ? ($change['after'] ?? 'null')
                                : json_encode($change['after']);
                            return "{$change['field']}: {$before} -> {$after}";
                        })
                        ->implode('; ');

                    fputcsv($out, [
                        OperationsOverviewService::csvCell($entry['created_at'] ?? ''),
                        OperationsOverviewService::csvCell($entry['action'] ?? ''),
                        OperationsOverviewService::csvCell($entry['actor']['name'] ?? ''),
                        OperationsOverviewService::csvCell($entry['actor']['email'] ?? ''),
                        OperationsOverviewService::csvCell($entry['subject_type'] ?? ''),
                        OperationsOverviewService::csvCell($entry['subject_label'] ?? ''),
                        OperationsOverviewService::csvCell($entry['reason'] ?? ''),
                        OperationsOverviewService::csvCell($changesSummary),
                        OperationsOverviewService::csvCell($entry['ip_address'] ?? ''),
                    ]);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function buildAuditQuery(Request $request, int $accountId): QueryBuilder
    {
        $query = DB::table('access_audit_logs as logs')
            ->leftJoin('account_user as actor_au', 'actor_au.id', '=', 'logs.actor_account_user_id')
            ->leftJoin('users as actor_u', 'actor_u.id', '=', 'actor_au.user_id')
            ->where('logs.account_id', $accountId)
            ->select([
                'logs.id',
                'logs.account_id',
                'logs.actor_account_user_id',
                'logs.action',
                'logs.subject_type',
                'logs.subject_id',
                'logs.before',
                'logs.after',
                'logs.reason',
                'logs.ip_address',
                'logs.user_agent',
                'logs.created_at',
                'actor_u.name as actor_name',
                'actor_u.firstname as actor_firstname',
                'actor_u.lastname as actor_lastname',
                'actor_u.email as actor_email',
            ]);

        if ($request->filled('action')) {
            $query->where('logs.action', (string) $request->input('action'));
        }
        if ($request->filled('actor_id')) {
            $query->where('logs.actor_account_user_id', (int) $request->input('actor_id'));
        }
        if ($request->filled('subject_type')) {
            $query->where('logs.subject_type', (string) $request->input('subject_type'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            if ($term !== '') {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('logs.action', 'like', $like)
                        ->orWhere('logs.reason', 'like', $like)
                        ->orWhere('logs.subject_type', 'like', $like)
                        ->orWhere('logs.subject_id', 'like', $like)
                        ->orWhere('actor_u.name', 'like', $like)
                        ->orWhere('actor_u.firstname', 'like', $like)
                        ->orWhere('actor_u.lastname', 'like', $like)
                        ->orWhere('actor_u.email', 'like', $like);
                });
            }
        }

        [$startDate, $endDate] = DateRangeNormalizer::normalize(
            $request->input('start_date'),
            $request->input('end_date'),
        );
        if ($startDate) {
            $query->where('logs.created_at', '>=', $startDate->toDateTimeString());
        }
        if ($endDate) {
            $query->where('logs.created_at', '<=', $endDate->toDateTimeString());
        }

        return $query;
    }

    private function enrichAuditRows(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $accountUserIds = $rows->where('subject_type', 'AccountUser')->pluck('subject_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
        $roleIds = $rows->where('subject_type', 'Role')->pluck('subject_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
        $permissionIds = $rows->where('subject_type', 'Permission')->pluck('subject_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();

        $accountUserLabels = $accountUserIds !== []
            ? AccountUser::with('user:id,name,firstname,lastname,email')
                ->whereIn('id', $accountUserIds)
                ->get()
                ->mapWithKeys(function (AccountUser $au) {
                    $fullName = trim(($au->user?->firstname ?? '') . ' ' . ($au->user?->lastname ?? ''))
                        ?: ($au->user?->name ?? '');
                    $label = $fullName !== ''
                        ? ($au->user?->email ? "{$fullName} ({$au->user->email})" : $fullName)
                        : "AccountUser #{$au->id}";
                    return [(int) $au->id => $label];
                })
                ->all()
            : [];

        $roleLabels = $roleIds !== []
            ? Role::whereIn('id', $roleIds)->pluck('name', 'id')->all()
            : [];

        $permissionLabels = $permissionIds !== []
            ? Permission::whereIn('id', $permissionIds)->pluck('name', 'id')->all()
            : [];

        return $rows->map(function ($row) use ($accountUserLabels, $roleLabels, $permissionLabels) {
            $beforeRaw = is_string($row->before) ? json_decode($row->before, true) : (is_array($row->before) ? $row->before : null);
            $afterRaw = is_string($row->after) ? json_decode($row->after, true) : (is_array($row->after) ? $row->after : null);

            $before = is_array($beforeRaw) ? AccessMutationService::redactSensitive($beforeRaw) : null;
            $after = is_array($afterRaw) ? AccessMutationService::redactSensitive($afterRaw) : null;

            $changes = $this->computeAuditChanges($before, $after);

            $subjectType = (string) ($row->subject_type ?? '');
            $subjectId = $row->subject_id !== null ? (int) $row->subject_id : null;
            $subjectLabel = match ($subjectType) {
                'AccountUser' => $accountUserLabels[$subjectId] ?? "AccountUser #{$subjectId}",
                'Role' => $roleLabels[$subjectId] ?? "Role #{$subjectId}",
                'Permission' => $permissionLabels[$subjectId] ?? "Permission #{$subjectId}",
                default => $subjectId !== null ? "{$subjectType} #{$subjectId}" : $subjectType,
            };

            $actorName = trim(($row->actor_firstname ?? '') . ' ' . ($row->actor_lastname ?? ''))
                ?: ($row->actor_name ?? null);

            return [
                'id' => (int) $row->id,
                'account_id' => (int) $row->account_id,
                'actor_account_user_id' => $row->actor_account_user_id !== null ? (int) $row->actor_account_user_id : null,
                'actor' => [
                    'id' => $row->actor_account_user_id !== null ? (int) $row->actor_account_user_id : null,
                    'name' => $actorName ?: ($row->actor_account_user_id ? '#' . $row->actor_account_user_id : null),
                    'email' => $row->actor_email ?? null,
                ],
                'action' => (string) $row->action,
                'subject_type' => $subjectType !== '' ? $subjectType : null,
                'subject_id' => $subjectId,
                'subject_label' => $subjectLabel,
                'before' => $before,
                'after' => $after,
                'changes' => $changes,
                'reason' => $row->reason,
                'ip_address' => $row->ip_address,
                'user_agent' => $row->user_agent,
                'created_at' => $row->created_at ? (string) $row->created_at : null,
            ];
        })->values();
    }

    /**
     * @return array<int, array{field: string, before: mixed, after: mixed}>
     */
    private function computeAuditChanges(?array $before, ?array $after): array
    {
        $keys = array_values(array_unique(array_merge(
            array_keys($before ?? []),
            array_keys($after ?? [])
        )));

        $changes = [];
        foreach ($keys as $key) {
            $bVal = $before[$key] ?? null;
            $aVal = $after[$key] ?? null;

            $bCmp = is_array($bVal) ? json_encode($bVal) : $bVal;
            $aCmp = is_array($aVal) ? json_encode($aVal) : $aVal;

            if ($bCmp !== $aCmp) {
                $changes[] = [
                    'field' => (string) $key,
                    'before' => $bVal,
                    'after' => $aVal,
                ];
            }
        }

        return $changes;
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
        abort_unless($this->mutations->accountRoleIds($accountId)->contains($id), 404, 'Role not found in this account.');
        return Role::whereKey($id)->where('guard_name', 'api')->firstOrFail();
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
        Collection $accountUsers,
        Collection $roles,
        Collection $permissions,
    ): Collection {
        if ($accountUsers->isEmpty()) {
            return collect();
        }

        $auIds = $accountUsers->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $directRoleIdsByAu = DB::table('model_has_roles')
            ->where('model_type', AccountUser::class)
            ->whereIn('model_id', $auIds)
            ->get(['model_id', 'role_id'])
            ->groupBy('model_id')
            ->map(fn ($rows) => $rows->pluck('role_id')->map(fn ($id) => (int) $id)->values()->all());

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

        $directPermIdsByAu = DB::table('model_has_permissions')
            ->where('model_type', AccountUser::class)
            ->whereIn('model_id', $auIds)
            ->get(['model_id', 'permission_id'])
            ->groupBy('model_id')
            ->map(fn ($rows) => $rows->pluck('permission_id')->map(fn ($id) => (int) $id)->values()->all());

        $batchAccess = $this->accessPermissions->batchAccessForAccountUsers($accountId, $accountUsers);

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
                    $item['starts_at'] = $this->mutations->formatOverrideTimestamp($item['starts_at'] ?? null);
                    $item['ends_at'] = $this->mutations->formatOverrideTimestamp($item['ends_at'] ?? null);
                    return $item;
                })->values()->all())
            : collect();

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

    private function userPayload(AccountUser $accountUser, Collection $rolePermissionIds): array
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
                ])->map(function ($override) {
                    $item = (array) $override;
                    $item['starts_at'] = $this->mutations->formatOverrideTimestamp($item['starts_at'] ?? null);
                    $item['ends_at'] = $this->mutations->formatOverrideTimestamp($item['ends_at'] ?? null);
                    return $item;
                })->values()->all()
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

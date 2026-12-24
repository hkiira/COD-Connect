<?php

namespace App\Http\Middleware;

use App\Services\AccessPermissionService;
use Closure;
use Illuminate\Http\Request;

class AccessPermissionMiddleware
{
    public function __construct(private readonly AccessPermissionService $accessPermissions)
    {
    }

    public function handle(Request $request, Closure $next, ?string $required = null)
    {
        $actor = getAccountUser();
        if (!$actor || (int) $actor->statut !== 1) {
            abort(403, 'Active account membership required.');
        }

        $requiredList = $required !== null
            ? array_values(array_filter(array_map('trim', explode('|', $required))))
            : $this->accessPermissions->routePermissions($request->path(), $request->method());
        if ($requiredList === [] && config('access_control.route_fallback', 'deny') === 'deny') {
            abort(403, 'This endpoint has no access rule yet.');
        }
        if ($requiredList !== [] && !$this->accessPermissions->canAny($actor, $requiredList)) {
            abort(403, 'You do not have permission to perform this action.');
        }

        $request->attributes->set('account_user', $actor);
        $request->attributes->set('access', $this->accessPermissions->effectiveAccess($actor));

        return $next($request);
    }
}

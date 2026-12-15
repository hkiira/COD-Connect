<?php

namespace App\Console\Commands;

use App\Services\AccessPermissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;

class AuditAccessRoutes extends Command
{
    protected $signature = 'access:audit-routes';

    protected $description = 'List authenticated API routes that do not yet have an access rule.';

    public function handle(AccessPermissionService $accessPermissions): int
    {
        $unclassified = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))
            ->filter(fn ($route) => collect($route->gatherMiddleware())->contains(fn ($middleware) => str_contains($middleware, 'Authenticate:api') || $middleware === 'auth:api'))
            ->map(function ($route) use ($accessPermissions) {
                $permissions = collect($route->methods())
                    ->reject(fn ($method) => $method === 'HEAD')
                    ->map(fn ($method) => $accessPermissions->routePermission($route->uri(), $method));

                return $permissions->filter()->isEmpty() ? [
                    'methods' => implode('|', $route->methods()),
                    'uri' => $route->uri(),
                    'action' => $route->getActionName(),
                ] : null;
            })
            ->filter()
            ->values();

        if ($unclassified->isEmpty()) {
            $this->info('All authenticated API routes have an access rule.');
            return self::SUCCESS;
        }

        $this->table(['Methods', 'URI', 'Action'], $unclassified->all());
        $this->warn("{$unclassified->count()} authenticated route(s) still use the legacy fallback.");

        return self::FAILURE;
    }
}

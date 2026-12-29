<?php

namespace App\Console\Commands;

use App\Services\AccessPermissionService;
use Illuminate\Console\Command;

class AuditAccessRoutes extends Command
{
    protected $signature = 'access:audit-routes';

    protected $description = 'List authenticated API routes that do not yet have an access rule.';

    public function handle(AccessPermissionService $accessPermissions): int
    {
        $report = $accessPermissions->auditRouteCoverage();
        $unclassified = $report['unclassified'];

        if (empty($unclassified)) {
            $this->info('All authenticated API routes have an access rule.');
            return self::SUCCESS;
        }

        $this->table(['Methods', 'URI', 'Action'], $unclassified);
        $this->warn("{$report['unclassified_count']} authenticated route(s) still use the legacy fallback.");

        return self::FAILURE;
    }
}

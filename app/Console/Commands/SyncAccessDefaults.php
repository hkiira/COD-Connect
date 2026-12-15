<?php

namespace App\Console\Commands;

use App\Services\AccessPermissionService;
use Illuminate\Console\Command;

class SyncAccessDefaults extends Command
{
    protected $signature = 'access:sync-defaults
        {--role= : Only synchronize one role id}
        {--account= : Only report or synchronize roles visible in one account}
        {--dry-run : Report missing templates and permission links without writing}';

    protected $description = 'Create the default action catalogue and synchronize automatic access profiles.';

    public function handle(AccessPermissionService $service): int
    {
        $roleId = $this->option('role') ? (int) $this->option('role') : null;
        $accountId = $this->option('account') ? (int) $this->option('account') : null;

        if ($this->option('dry-run')) {
            $report = $service->defaultSyncReport($roleId, $accountId);
            $this->line('Default access synchronization dry-run');
            $this->line('Missing templates: ' . ($report['missing_templates'] ? implode(', ', $report['missing_templates']) : 'none'));
            $this->line('Roles with missing permissions: ' . $report['roles_with_missing_permissions']);
            $this->line('Permission links to add: ' . $report['missing_permission_pairs']);

            foreach ($report['roles'] as $role) {
                if ($role['missing_count'] > 0) {
                    $this->line(sprintf('%s [%s]: %d missing', $role['name'], $role['profile'] ?: 'manual', $role['missing_count']));
                }
            }

            return self::SUCCESS;
        }

        $catalog = $service->ensureCatalog();
        $templates = $service->ensureRoleTemplates();
        // Re-read after publishing the catalogue/templates so a first
        // deployment also reports the links that the new templates need.
        $before = $service->defaultSyncReport($roleId, $accountId);
        $roles = $service->syncAllRoles($roleId, $accountId);
        $changedRoles = $templates + (int) $before['roles_with_missing_permissions'];

        $this->info(
            "Access catalogue ready: {$catalog->count()} actions; templates changed: {$templates}; "
            . "roles changed: {$changedRoles}; permission links added: {$before['missing_permission_pairs']}; "
            . "roles checked: {$roles}."
        );
        return self::SUCCESS;
    }
}

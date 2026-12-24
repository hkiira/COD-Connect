<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneNotifications extends Command
{
    protected $signature = 'notifications:prune {--days=90 : Delete notifications older than this many days}';

    protected $description = 'Delete database notifications older than the retention window (default: 90 days)';

    private const CHUNK_SIZE = 1000;

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $deleted = 0;

        if (Schema::hasTable('notifications')) {
            do {
                $ids = DB::table('notifications')
                    ->where('created_at', '<', $cutoff)
                    ->limit(self::CHUNK_SIZE)
                    ->pluck('id');

                if ($ids->isEmpty()) {
                    break;
                }

                $count = DB::table('notifications')->whereIn('id', $ids)->delete();
                $deleted += $count;
            } while ($count >= self::CHUNK_SIZE);
        }

        // Also clean up deactivated push tokens that have been stale for twice the retention window.
        $tokensDeleted = 0;
        if (Schema::hasTable('notification_push_tokens')) {
            $tokensDeleted = DB::table('notification_push_tokens')
                ->where('is_active', false)
                ->where('updated_at', '<', now()->subDays($days * 2))
                ->delete();
        }

        $this->info("Pruned {$deleted} notification(s) older than {$days} day(s)" . ($tokensDeleted > 0 ? " and {$tokensDeleted} stale push token(s)." : '.'));

        return self::SUCCESS;
    }
}

<?php

namespace App\Jobs;

use App\Models\AccountUser;
use App\Models\WooCommerce\OrderLink;
use App\Models\WooCommerce\Store;
use App\Models\WooCommerce\SyncLog;
use App\Services\WooCommerce\OrderService;
use App\Services\WooCommerce\StatusPusher;
use App\Support\AccountContext;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Retries failed WooCommerce sync log entries matching the given filters on the "woocommerce" queue.
 */
class RetryWooCommerceLogsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public int $storeId,
        public array $filters = [],
        public ?int $actorAccountUserId = null,
    ) {
        $this->onConnection('database');
        $this->onQueue('woocommerce');
    }

    public function backoff(): array
    {
        return [60, 180];
    }

    public function handle(StatusPusher $pusher): void
    {
        $store = Store::withoutGlobalScopes()->find($this->storeId);
        if (! $store) {
            return;
        }

        $actor = $this->resolveActor((int) $store->account_id);
        if ($actor) {
            Auth::setUser($actor);
        }

        AccountContext::run((int) $store->account_id, function () use ($store, $pusher) {
            $query = SyncLog::where('store_id', $store->id)
                ->where('status', 'failed')
                ->whereNotNull('wc_id')
                ->whereIn('direction', ['import', 'push']);

            if (! empty($this->filters['direction'])) {
                $query->where('direction', $this->filters['direction']);
            }
            if (! empty($this->filters['wc_id'])) {
                $query->where('wc_id', (int) $this->filters['wc_id']);
            }
            if (! empty($this->filters['date_from'])) {
                $query->where('created_at', '>=', Carbon::parse($this->filters['date_from'])->startOfDay());
            }
            if (! empty($this->filters['date_to'])) {
                $query->where('created_at', '<=', Carbon::parse($this->filters['date_to'])->endOfDay());
            }

            $logs = $query->orderBy('id')->get();
            $service = new OrderService($store);

            foreach ($logs as $log) {
                try {
                    if ($log->direction === 'push') {
                        $link = OrderLink::where('store_id', $store->id)->where('wc_order_id', $log->wc_id)->first();
                        if (! $link) {
                            continue;
                        }
                        $pusher->push($link);
                        $log->update(['status' => 'skipped', 'message' => $log->message . ' (retried)']);
                    } else {
                        $result = $service->import([['wc_order_id' => (int) $log->wc_id]])[0] ?? null;
                        if ($result && (($result['success'] ?? false) || ($result['skipped'] ?? false))) {
                            $log->update(['status' => 'skipped', 'message' => $log->message . ' (retried)']);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning("RetryWooCommerceLogsJob failed for log #{$log->id}: " . $e->getMessage());
                }
            }
        });
    }

    private function resolveActor(int $accountId)
    {
        if ($this->actorAccountUserId) {
            $au = AccountUser::with('user')->find($this->actorAccountUserId);
            if ($au?->user) {
                return $au->user;
            }
        }

        return AccountUser::where('account_id', $accountId)->with('user.accountUsers')->get()
            ->map->user
            ->filter()
            ->first(fn ($user) => (int) $user->accountUsers->sortBy('id')->first()?->account_id === $accountId);
    }
}

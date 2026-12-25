<?php

namespace App\Jobs;

use App\Models\AccountUser;
use App\Models\WooCommerce\Store;
use App\Models\WooCommerce\SyncLog;
use App\Services\Notifications\OrderNotificationContext;
use App\Services\WooCommerce\OrderService;
use App\Support\AccountContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;

/**
 * Imports a batch of WooCommerce orders asynchronously on the "woocommerce" queue,
 * grouping notifications via OrderNotificationContext::batch() and recording a summary SyncLog.
 */
class BatchImportWooCommerceOrdersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public int $storeId,
        public array $orders,
        public ?string $wcUpdateStatus = null,
        public ?int $actorAccountUserId = null,
    ) {
        $this->onConnection('database');
        $this->onQueue('woocommerce');
    }

    public function backoff(): array
    {
        return [60, 180];
    }

    public function handle(): void
    {
        $store = Store::withoutGlobalScopes()->find($this->storeId);
        if (! $store) {
            return;
        }

        $actor = $this->resolveActor((int) $store->account_id);
        if ($actor) {
            Auth::setUser($actor);
        }

        AccountContext::run((int) $store->account_id, function () use ($store) {
            $results = OrderNotificationContext::batch(
                function () use ($store) {
                    $imported = (new OrderService($store))->import($this->orders, $this->wcUpdateStatus);
                    foreach ($imported as $item) {
                        if (($item['success'] ?? false) && ! empty($item['system_order_id'])) {
                            OrderNotificationContext::recordExternalOrderCreated(
                                orderId: (int) $item['system_order_id'],
                                accountId: (int) $store->account_id,
                                sourceKey: 'woocommerce',
                                sourceLabel: $store->name ?: 'WooCommerce',
                            );
                        }
                    }

                    return $imported;
                },
                excludeActorId: $this->actorAccountUserId,
                external: false,
                source: 'woocommerce',
            );

            $succeeded = collect($results)->where('success', true)->count();
            $skipped = collect($results)->where('skipped', true)->count();
            $quarantined = collect($results)->where('quarantined', true)->count();
            $failed = count($results) - $succeeded - $skipped - $quarantined;

            $status = $succeeded > 0 ? 'success' : ($failed > 0 || $quarantined > 0 ? 'failed' : 'skipped');

            SyncLog::record(
                $store,
                'import',
                'order',
                $status,
                "Batch import finished: {$succeeded} imported, {$skipped} skipped, {$quarantined} quarantined, {$failed} failed.",
                ['payload' => compact('succeeded', 'skipped', 'quarantined', 'failed')]
            );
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

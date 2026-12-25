<?php

namespace App\Console\Commands;

use App\Models\AccountUser;
use App\Models\WooCommerce\OrderLink;
use App\Models\WooCommerce\OrderQuarantine;
use App\Models\WooCommerce\Store;
use App\Models\WooCommerce\SyncLog;
use App\Services\WooCommerce\OrderService;
use App\Services\WooCommerce\SyncAlerts;
use App\Support\AccountContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

/**
 * Imports the new orders of every store that has "auto-import" on: the orders in its import statuses whose
 * items are all matched and that are not imported yet. Replaces the old wc:sync-processing-orders, which was
 * tied to one store, one user and one warehouse.
 * Sync problems (store unreachable, order refused, order waiting for unlinked products) go to the bell.
 */
class SyncWooCommerceStores extends Command
{
    protected $signature = 'wc:sync-stores {--store= : only this store id} {--dry-run : list what would be imported}';

    protected $description = 'Import the new WooCommerce orders of the stores that have auto-import on';

    private const MAX_PAGES_SAFETY_CAP = 50;
    private const PER_PAGE = 50;
    private const BATCH = 20;

    public function handle(SyncAlerts $alerts): int
    {
        $stores = Store::withoutGlobalScopes()
            ->where('is_active', true)->where('auto_import', true)
            ->when($this->option('store'), fn ($q, $id) => $q->where('id', $id))
            ->get();

        foreach ($stores as $store) {
            $previousError = $store->last_error;

            try {
                $this->syncStore($store, $alerts);
            } catch (\Throwable $e) {
                $store->update(['last_checked_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 500)]);
                $this->error("Store #{$store->id} {$store->name}: " . $e->getMessage());

                if (! $this->option('dry-run')) {
                    $alerts->storeFailed($store, $e->getMessage(), $previousError);
                }

                continue;
            }

            if ($previousError !== null && ! $this->option('dry-run')) {
                $alerts->storeRecovered($store);
            }
        }

        return self::SUCCESS;
    }

    private function syncStore(Store $store, SyncAlerts $alerts): void
    {
        $actor = $this->actorFor((int) $store->account_id);
        if (! $actor) {
            throw new \RuntimeException('No user can act for this account.');
        }

        Auth::setUser($actor);

        $syncStartedAt = now();
        $modifiedAfter = $store->last_sync_cursor?->copy()->subMinutes(5)->toIso8601String();

        $imported = AccountContext::run((int) $store->account_id, function () use ($store, $alerts, $modifiedAfter) {
            $service = new OrderService($store);
            $ready = [];
            $waiting = [];
            $needsCity = [];

            $unresolvedQuarantined = OrderQuarantine::where('store_id', $store->id)
                ->whereNull('resolved_at')
                ->where('reason', OrderQuarantine::REASON_NEEDS_CITY_MAPPING)
                ->pluck('wc_order_id')
                ->map(fn ($id) => (int) $id)
                ->flip();

            foreach ($store->import_statuses ?: ['processing'] as $status) {
                for ($page = 1; $page <= self::MAX_PAGES_SAFETY_CAP; $page++) {
                    $result = $service->list(
                        $status,
                        self::PER_PAGE,
                        $page,
                        modifiedAfter: $modifiedAfter,
                        orderBy: 'modified',
                        order: 'asc',
                    );

                    foreach ($result['data'] as $order) {
                        if ($order['already_imported'] || count($order['line_items']) === 0) {
                            continue;
                        }
                        if ($order['unmatched_items'] > 0) {
                            $waiting[$order['wc_order_id']] = (int) $order['wc_order_id'];
                        } elseif (! empty($order['needs_city_mapping'])) {
                            $wcId = (int) $order['wc_order_id'];
                            $needsCity[$wcId] = $wcId;
                            if (! $unresolvedQuarantined->has($wcId)) {
                                // Send through import() once so OrderQuarantine is created with full payload
                                $ready[$wcId] = ['wc_order_id' => $wcId];
                            }
                        } else {
                            $ready[$order['wc_order_id']] = ['wc_order_id' => $order['wc_order_id']];
                        }
                    }

                    $totalPages = (int) ($result['total_pages'] ?? 1);
                    if (count($result['data']) === 0 || $page >= $totalPages || $page * self::PER_PAGE >= $result['total']) {
                        break;
                    }
                }
            }

            if ($this->option('dry-run')) {
                $this->line(
                    "Store #{$store->id}: would import " . count($ready)
                    . ' order(s), ' . count($waiting) . ' waiting for product links, '
                    . count($needsCity) . ' needing city mapping.'
                );

                return 0;
            }

            $alerts->ordersWaitingForProducts($store, array_values($waiting));
            if ($needsCity !== []) {
                $alerts->ordersNeedCityMapping($store, array_values($needsCity));
            }

            $count = \App\Services\Notifications\OrderNotificationContext::asExternal(function () use ($ready, $service, $alerts, $store) {
                $importedCount = 0;
                foreach (array_chunk(array_values($ready), self::BATCH) as $batch) {
                    $results = $service->import($batch);
                    $alerts->importFailed($store, $results);
                    foreach ($results as $result) {
                        if (($result['success'] ?? false) && ! empty($result['system_order_id'])) {
                            $importedCount++;
                            \App\Services\Notifications\OrderNotificationContext::recordExternalOrderCreated(
                                orderId: (int) $result['system_order_id'],
                                accountId: (int) $store->account_id,
                                sourceKey: 'woocommerce',
                                sourceLabel: $store->name ?: 'WooCommerce',
                            );
                        }
                    }
                }

                return $importedCount;
            }, 'woocommerce');

            return $count;
        });

        if (! $this->option('dry-run')) {
            $store->update([
                'last_checked_at' => $syncStartedAt,
                'last_sync_cursor' => $syncStartedAt,
                'last_error' => null,
            ]);
        }
        $this->info("Store #{$store->id} {$store->name}: {$imported} order(s) imported.");
    }

    /** A user whose own account (the first one, which is what getAccountUser() returns) is the store's account. */
    private function actorFor(int $accountId)
    {
        return AccountUser::where('account_id', $accountId)->with('user.accountUsers')->get()
            ->map->user
            ->filter()
            ->first(fn ($user) => (int) $user->accountUsers->sortBy('id')->first()?->account_id === $accountId);
    }
}

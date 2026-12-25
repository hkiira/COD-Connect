<?php

namespace App\Jobs;

use App\Models\AccountUser;
use App\Models\Order;
use App\Models\OrderComment;
use App\Models\WooCommerce\OrderLink;
use App\Models\WooCommerce\Store;
use App\Models\WooCommerce\SyncLog;
use App\Services\Notifications\OrderNotificationContext;
use App\Services\WooCommerce\OrderService;
use App\Services\WooCommerce\SyncAlerts;
use App\Services\WooCommerce\WooCommerceClient;
use App\Support\AccountContext;
use App\Support\Orders\OrderPayment;
use App\Support\Orders\OrderStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Processes a verified WooCommerce webhook event asynchronously on the "woocommerce" queue.
 * Uses a per-(store, wc_order_id) lock to prevent duplicate imports from concurrent bursts.
 */
class ProcessWooCommerceWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public int $storeId,
        public int $wcOrderId,
        public string $topic = 'order.created',
        public array $payload = [],
    ) {
        $this->onConnection('database');
        $this->onQueue('woocommerce');
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(SyncAlerts $alerts): void
    {
        $lock = Cache::lock("wc_webhook:{$this->storeId}:{$this->wcOrderId}", 30);

        $lock->block(10, function () use ($alerts) {
            $store = Store::withoutGlobalScopes()->where('is_active', true)->find($this->storeId);
            if (! $store) {
                return;
            }

            $actor = $this->actorFor((int) $store->account_id);
            if ($actor) {
                Auth::setUser($actor);
            }

            AccountContext::run((int) $store->account_id, function () use ($store, $alerts) {
                $wcOrder = $this->resolveWcOrder($store);
                if (! $wcOrder) {
                    return;
                }

                $topic = strtolower(trim($this->topic));

                match ($topic) {
                    'order.cancelled' => $this->handleCancellation($store, $wcOrder, 'cancelled', $alerts),
                    'order.updated' => $this->handleUpdated($store, $wcOrder, $alerts),
                    default => $this->handleCreated($store, $wcOrder),
                };
            });
        });
    }

    private function resolveWcOrder(Store $store): ?array
    {
        if (
            isset($this->payload['id'])
            && isset($this->payload['status'])
            && array_key_exists('line_items', $this->payload)
        ) {
            return $this->payload;
        }

        try {
            return WooCommerceClient::fromStore($store)->order($this->wcOrderId);
        } catch (\Throwable $e) {
            Log::error("ProcessWooCommerceWebhookJob failed to fetch WC order #{$this->wcOrderId}: " . $e->getMessage(), [
                'store_id' => $store->id,
                'topic' => $this->topic,
            ]);
            SyncLog::record($store, 'import', 'order', 'failed', "Webhook ({$this->topic}) failed to fetch order: " . $e->getMessage(), [
                'wc_id' => $this->wcOrderId,
            ]);

            throw $e;
        }
    }

    private function handleCreated(Store $store, array $wcOrder): void
    {
        // Idempotent check inside the distributed lock
        if (OrderLink::where('store_id', $store->id)->where('wc_order_id', $this->wcOrderId)->exists()) {
            return;
        }

        OrderNotificationContext::asExternal(function () use ($store) {
            $service = new OrderService($store);
            $results = $service->import([['wc_order_id' => $this->wcOrderId]]);
            $item = $results[0] ?? null;

            if ($item && ($item['success'] ?? false) && ! empty($item['system_order_id'])) {
                OrderNotificationContext::recordExternalOrderCreated(
                    orderId: (int) $item['system_order_id'],
                    accountId: (int) $store->account_id,
                    sourceKey: 'woocommerce',
                    sourceLabel: $store->name ?: 'WooCommerce',
                );
            }
        }, 'woocommerce');
    }

    private function handleUpdated(Store $store, array $wcOrder, SyncAlerts $alerts): void
    {
        $link = OrderLink::where('store_id', $store->id)->where('wc_order_id', $this->wcOrderId)->first();
        $wcStatus = strtolower(trim((string) ($wcOrder['status'] ?? '')));

        if (! $link) {
            $importStatuses = array_map('strtolower', $store->import_statuses ?: ['processing']);
            if (in_array($wcStatus, $importStatuses, true)) {
                $this->handleCreated($store, $wcOrder);
            }

            return;
        }

        if (in_array($wcStatus, ['cancelled', 'refunded', 'failed'], true)) {
            $this->handleCancellation($store, $wcOrder, $wcStatus, $alerts);

            return;
        }

        $order = Order::withoutGlobalScopes()->find($link->order_id);
        if (! $order) {
            $link->update(['last_wc_status' => $wcStatus ?: $link->last_wc_status]);

            return;
        }

        $isUnclaimed = $order->claimed_by === null
            || ($order->claimed_until !== null && $order->claimed_until->isPast());

        if ((int) $order->order_status_id === OrderStatus::PENDING && $isUnclaimed) {
            $payment = OrderPayment::fromWooCommerce($wcOrder);
            $updates = [
                'note' => $wcOrder['customer_note'] ?? $order->note,
                'discount' => max(0.0, (float) ($wcOrder['discount_total'] ?? $order->discount)),
                'payment_type_id' => $payment['payment_type_id'],
                'payment_method_id' => $payment['payment_method_id'],
            ];

            $order->update($updates);
            $link->update(['last_wc_status' => $wcStatus ?: $link->last_wc_status]);

            SyncLog::record(
                $store,
                'import',
                'order',
                'success',
                "Order {$order->code} refreshed from WooCommerce order.updated.",
                ['wc_id' => $this->wcOrderId, 'entity_id' => $order->id]
            );

            return;
        }

        $link->update(['last_wc_status' => $wcStatus ?: $link->last_wc_status]);
    }

    private function handleCancellation(Store $store, array $wcOrder, string $wcStatus, SyncAlerts $alerts): void
    {
        $link = OrderLink::where('store_id', $store->id)->where('wc_order_id', $this->wcOrderId)->first();
        if (! $link) {
            SyncLog::record(
                $store,
                'import',
                'order',
                'skipped',
                "WooCommerce {$wcStatus} received for unlinked order #{$this->wcOrderId}.",
                ['wc_id' => $this->wcOrderId]
            );

            return;
        }

        $order = Order::withoutGlobalScopes()->find($link->order_id);
        if (! $order) {
            return;
        }

        $link->update(['last_wc_status' => $wcStatus]);

        if ((int) $order->order_status_id === OrderStatus::CANCELLED) {
            return;
        }

        $unshippedStatuses = [
            OrderStatus::PENDING,
            OrderStatus::ABANDONED,
            OrderStatus::OUT_OF_STOCK,
        ];

        if (in_array((int) $order->order_status_id, $unshippedStatuses, true)) {
            $order->update(['order_status_id' => OrderStatus::CANCELLED]);

            $accountUserId = (function_exists('getAccountUser') ? getAccountUser()?->id : null)
                ?? AccountUser::where('account_id', $store->account_id)->where('statut', 1)->value('id')
                ?? AccountUser::where('account_id', $store->account_id)->value('id');

            if ($accountUserId !== null) {
                OrderComment::create([
                    'order_id' => $order->id,
                    'title' => "Annulée automatiquement depuis WooCommerce (statut: {$wcStatus}).",
                    'order_status_id' => OrderStatus::CANCELLED,
                    'account_user_id' => (int) $accountUserId,
                ]);
            }

            SyncLog::record(
                $store,
                'import',
                'order',
                'success',
                "Order {$order->code} auto-cancelled from WooCommerce ({$wcStatus}).",
                ['wc_id' => $this->wcOrderId, 'entity_id' => $order->id]
            );

            return;
        }

        // Already confirmed or shipped — DO NOT auto-cancel
        SyncLog::record(
            $store,
            'import',
            'order',
            'skipped',
            "WARNING: WooCommerce {$wcStatus} received for {$order->code}, but order is already in status {$order->order_status_id} and was NOT cancelled.",
            ['wc_id' => $this->wcOrderId, 'entity_id' => $order->id]
        );

        $alerts->orderCancellationBlocked($store, $this->wcOrderId, (string) $order->code, $wcStatus);
    }

    private function actorFor(int $accountId)
    {
        return AccountUser::where('account_id', $accountId)->with('user.accountUsers')->get()
            ->map->user
            ->filter()
            ->first(fn ($user) => (int) $user->accountUsers->sortBy('id')->first()?->account_id === $accountId);
    }
}

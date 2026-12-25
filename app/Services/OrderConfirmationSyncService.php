<?php

namespace App\Services;

use App\Models\AccountCarrier;
use App\Models\AfraOrderOperation;
use App\Models\Order;
use App\Models\OrderSyncSetting;
use App\Models\Pickup;
use App\Support\Orders\OrderStatus;
use Illuminate\Support\Facades\Log;

/**
 * Configuration and fulfillment for sending a newly confirmed order to Afra Delivery.
 *
 * Afra receives one order directly, so an Afra confirmation is queued without creating
 * a pickup or changing the order's confirmed status.
 */
class OrderConfirmationSyncService
{
    /** Carriers for which the application can create a remote order automatically. */
    public static function supportedCarrierIds(): array
    {
        return [
            AfraShippingClient::carrierId(),
        ];
    }

    /** Settings page payload, scoped to one account. */
    public function pageData(int $accountId): array
    {
        $settings = OrderSyncSetting::firstOrCreate(
            ['account_id' => $accountId],
            ['enabled' => false]
        );

        $carriers = AccountCarrier::query()
            ->where('account_id', $accountId)
            ->where('statut', 1)
            ->with('carrier')
            ->get()
            ->filter(fn (AccountCarrier $link) => $link->carrier !== null)
            ->map(fn (AccountCarrier $link) => $this->carrierOption($link))
            ->values();

        $selected = $settings->carrier_id
            ? $carriers->firstWhere('id', (int) $settings->carrier_id)
            : null;

        $failedOpsQuery = AfraOrderOperation::query()
            ->where('create_state', 'failed')
            ->whereHas('order', fn ($q) => $q->where('account_id', $accountId));

        $failedOperationsCount = (clone $failedOpsQuery)->count();
        $recentFailures = (clone $failedOpsQuery)
            ->with('order:id,code')
            ->latest('updated_at')
            ->limit(5)
            ->get()
            ->map(fn (AfraOrderOperation $op) => [
                'order_id' => (int) $op->order_id,
                'order_code' => $op->order?->code,
                'last_error' => $op->last_error,
                'updated_at' => $op->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'enabled' => (bool) $settings->enabled,
            'carrier_id' => $settings->carrier_id,
            'carrier' => $selected,
            'carriers' => $carriers,
            'last_run_at' => $settings->last_run_at?->toIso8601String(),
            'last_status' => $settings->last_status,
            'last_failed_at' => $settings->last_failed_at?->toIso8601String(),
            'last_error' => $settings->last_error,
            'last_order_id' => $settings->last_order_id,
            'failed_operations_count' => $failedOperationsCount,
            'recent_failures' => $recentFailures,
        ];
    }

    /** Validate and persist the account's confirmation synchronization settings. */
    public function save(int $accountId, bool $enabled, ?int $carrierId): array
    {
        if ($enabled) {
            if (!$carrierId) {
                abort(422, 'Choisissez un transporteur pour activer la synchronisation.');
            }

            $option = $this->accountCarrierOption($accountId, $carrierId);
            if (!$option || !$option['supported']) {
                abort(422, 'Ce transporteur ne prend pas en charge la synchronisation automatique.');
            }
            if (!$option['ready']) {
                abort(422, $option['reason'] ?? 'La configuration de ce transporteur est incomplète.');
            }
        }

        OrderSyncSetting::updateOrCreate(
            ['account_id' => $accountId],
            [
                'enabled' => $enabled,
                // Keep the last choice while disabled so re-enabling is one click.
                'carrier_id' => $carrierId ?: null,
            ]
        );

        return $this->pageData($accountId);
    }

    /**
     * Resolve the target created by a confirmation. Only Afra direct order-based
     * synchronization is supported.
     *
     * @return array{order_id: ?int, pickup_id: ?int}|null
     */
    public function prepareConfirmation(Order $order, int $actorId): ?array
    {
        $context = $this->confirmationContext($order);
        if (!$context || $context['carrier_id'] !== AfraShippingClient::carrierId()) {
            return null;
        }

        return [
            'order_id' => (int) $order->id,
            'pickup_id' => null,
        ];
    }

    /**
     * Send a confirmed Afra order without attaching it to a local pickup. The
     * order remains confirmed until the user creates a pickup later.
     */
    public function synchronizeOrder(int $accountId, int $orderId, int $actorId): void
    {
        $order = Order::whereKey($orderId)
            ->where('account_id', $accountId)
            ->first();

        if (!$order) {
            Log::warning('Automatic Afra synchronization skipped: order not found.', [
                'account_id' => $accountId,
                'order_id' => $orderId,
            ]);

            return;
        }

        if ((int) $order->order_status_id !== OrderStatus::CONFIRMED
            || $order->pickup_id
            || !empty($order->shipping_code)) {
            return;
        }

        $settings = OrderSyncSetting::where('account_id', $accountId)->first();
        if (!$settings?->enabled || (int) $settings->carrier_id !== AfraShippingClient::carrierId()) {
            return;
        }

        $option = $this->accountCarrierOption($accountId, AfraShippingClient::carrierId());
        if (!$option || !$option['ready']) {
            Log::warning('Automatic Afra synchronization skipped: carrier is not ready.', [
                'order_id' => $orderId,
                'account_id' => $accountId,
            ]);

            return;
        }

        $service = app(AfraShippingService::class);
        $client = $service->client($accountId);
        $client->link();
        $outcome = $service->create($order, $actorId, $client);

        if ($outcome === 'synchronized') {
            $this->recordSuccess($accountId, (int) $order->id);
            return;
        }

        if ($outcome === 'failed') {
            $error = AfraOrderOperation::where('order_id', $order->id)->value('last_error')
                ?: 'La synchronisation automatique Afra a échoué.';
            $this->recordFailure($accountId, (int) $order->id, null, $error);
        }
    }

    /** Perform the external request for a prepared Afra pickup. Called from a queue job. */
    public function synchronizePickup(int $accountId, int $pickupId, int $actorId): void
    {
        $pickup = Pickup::with('orders')
            ->where('id', $pickupId)
            ->whereHas('accountUser', fn ($query) => $query->where('account_id', $accountId))
            ->first();

        if (!$pickup) {
            Log::warning('Automatic order synchronization skipped: pickup not found.', [
                'account_id' => $accountId,
                'pickup_id' => $pickupId,
            ]);

            return;
        }

        $carrierId = (int) $pickup->carrier_id;
        if ($carrierId !== AfraShippingClient::carrierId()) {
            Log::warning('Automatic order synchronization skipped: unsupported carrier.', [
                'account_id' => $accountId,
                'pickup_id' => $pickupId,
                'carrier_id' => $carrierId,
            ]);

            return;
        }

        $service = app(AfraShippingService::class);
        $client = $service->client($accountId);
        $client->link();

        $lastSyncedOrderId = null;
        $lastFailedOrderId = null;
        $errors = [];

        foreach ($pickup->orders as $order) {
            // Idempotency: skip orders that already received a carrier shipping code.
            if (!empty($order->shipping_code)) {
                continue;
            }

            $outcome = $service->create($order, $actorId, $client);
            if ($outcome === 'synchronized') {
                $lastSyncedOrderId = (int) $order->id;
            } elseif ($outcome === 'failed') {
                $lastFailedOrderId = (int) $order->id;
                $errors[] = AfraOrderOperation::where('order_id', $order->id)->value('last_error')
                    ?: "Échec d'envoi de la commande #{$order->id}";
            }
        }

        if (!empty($errors)) {
            $this->recordFailure($accountId, $lastFailedOrderId, $pickupId, implode(' | ', $errors));
            return;
        }

        if ($lastSyncedOrderId !== null) {
            $this->recordSuccess($accountId, $lastSyncedOrderId);
        }
    }

    /** Record a failed automatic sync attempt on settings, order operation, and alert recipients. */
    public function recordFailure(int $accountId, ?int $orderId, ?int $pickupId, string $error): void
    {
        $now = now();
        $message = mb_substr(trim($error) !== '' ? trim($error) : 'Erreur inconnue lors de la synchronisation automatique.', 0, 2000);

        OrderSyncSetting::updateOrCreate(
            ['account_id' => $accountId],
            [
                'last_run_at' => $now,
                'last_status' => 'failed',
                'last_failed_at' => $now,
                'last_error' => $message,
                'last_order_id' => $orderId,
            ]
        );

        if ($orderId) {
            $operation = AfraOrderOperation::firstOrCreate(['order_id' => $orderId]);
            if (!in_array($operation->create_state, ['sent', 'synchronized'], true)) {
                $operation->update([
                    'create_state' => 'failed',
                    'last_error' => $message,
                ]);
            }
        }

        $link = $orderId
            ? "/dashboard/order/{$orderId}"
            : ($pickupId ? "/dashboard/pickup/{$pickupId}" : '/dashboard/logistics/order-sync');

        $title = $orderId
            ? "Échec sync Afra (Commande #{$orderId})"
            : ($pickupId ? "Échec sync Afra (Ramassage #{$pickupId})" : 'Échec de synchronisation automatique Afra');

        app(AfraShippingService::class)->alert($accountId, $title, $message, $link);
    }

    private function recordSuccess(int $accountId, int $orderId): void
    {
        OrderSyncSetting::updateOrCreate(
            ['account_id' => $accountId],
            [
                'last_run_at' => now(),
                'last_status' => 'success',
                'last_error' => null,
                'last_order_id' => $orderId,
            ]
        );
    }

    /** Resolve and validate the setting while the confirmation transaction is open. */
    private function confirmationContext(Order $order): ?array
    {
        if ((int) $order->order_status_id !== OrderStatus::CONFIRMED
            || $order->pickup_id
            || !empty($order->shipping_code)
            || ($order->type ?? 'sale') !== 'sale') {
            return null;
        }

        $settings = OrderSyncSetting::where('account_id', $order->account_id)->first();
        if (!$settings?->enabled || !$settings->carrier_id) {
            return null;
        }

        $carrierId = (int) $settings->carrier_id;
        $option = $this->accountCarrierOption((int) $order->account_id, $carrierId);
        if (!$option || !$option['ready']) {
            Log::warning('Automatic order synchronization skipped: carrier is not ready.', [
                'order_id' => $order->id,
                'account_id' => $order->account_id,
                'carrier_id' => $carrierId,
            ]);

            return null;
        }

        return ['carrier_id' => $carrierId];
    }

    private function carrierOption(AccountCarrier $link): array
    {
        $carrier = $link->carrier;
        $supported = in_array((int) $link->carrier_id, self::supportedCarrierIds(), true);
        $ready = $supported && $this->credentialsReady($link);

        return [
            'id' => (int) $link->carrier_id,
            'title' => $carrier?->title ?: ('Transporteur #' . $link->carrier_id),
            'supported' => $supported,
            'ready' => $ready,
            'connected' => true,
            'direct' => (int) $link->carrier_id === AfraShippingClient::carrierId(),
            'reason' => $supported ? ($ready ? null : $this->notReadyReason($link)) : 'Intégration automatique non disponible.',
        ];
    }

    private function accountCarrierOption(int $accountId, int $carrierId): ?array
    {
        $link = AccountCarrier::where('account_id', $accountId)
            ->where('carrier_id', $carrierId)
            ->where('statut', 1)
            ->with('carrier')
            ->first();

        return $link ? $this->carrierOption($link) : null;
    }

    private function credentialsReady(AccountCarrier $link): bool
    {
        return match ((int) $link->carrier_id) {
            AfraShippingClient::carrierId() => (bool) ($link->username && $link->password),
            default => false,
        };
    }

    private function notReadyReason(AccountCarrier $link): string
    {
        return match ((int) $link->carrier_id) {
            AfraShippingClient::carrierId() => 'Configurez le compte Afra Delivery avant de l’activer.',
            default => 'La configuration du transporteur est incomplète.',
        };
    }
}

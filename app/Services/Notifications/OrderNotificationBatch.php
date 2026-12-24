<?php

namespace App\Services\Notifications;

use App\Support\Orders\OrderStatus;

/**
 * Buffers external order creations and order status transitions during a single operation
 * (bulk HTTP request, import batch, carrier status sync, or multi-step transaction) so that:
 * - Multiple status hops on the same order collapse cleanly without duplicate notifications
 * - Auto-chained Confirmée (#4) -> En préparation (#5) transitions preserve the Confirmée (#4) alert
 * - 1 eligible order produces an individual notification linking to /dashboard/order/{id}
 * - 2+ eligible orders produce 1 summary notification per source or status linking to the filtered list
 */
class OrderNotificationBatch
{
    /**
     * External orders created, keyed by order_id to prevent duplicate notifications.
     *
     * @var array<int, array{order_id: int, account_id: int, source_key: string, source_label: string}>
     */
    private array $externalOrders = [];

    /**
     * Status changes keyed by order_id, tracking initial status, final status, and every visited target status.
     *
     * @var array<int, array{order_id: int, account_id: int, initial_status_id: ?int, final_status_id: int, visited_status_ids: int[]}>
     */
    private array $statusChanges = [];

    private bool $flushed = false;

    public function __construct(
        public readonly ?int $excludeActorId,
        public readonly bool $external,
        public readonly ?string $defaultSource = null,
    ) {
    }

    public function recordExternalOrderCreated(int $orderId, int $accountId, string $sourceKey, ?string $sourceLabel = null): void
    {
        if ($orderId <= 0 || $accountId <= 0) {
            return;
        }

        $this->externalOrders[$orderId] = [
            'order_id' => $orderId,
            'account_id' => $accountId,
            'source_key' => $sourceKey,
            'source_label' => $sourceLabel ?: $sourceKey,
        ];
    }

    public function recordStatusChange(int $orderId, int $accountId, ?int $oldStatusId, int $newStatusId): void
    {
        if ($orderId <= 0 || $accountId <= 0) {
            return;
        }

        if (! isset($this->statusChanges[$orderId])) {
            $this->statusChanges[$orderId] = [
                'order_id' => $orderId,
                'account_id' => $accountId,
                'initial_status_id' => $oldStatusId,
                'final_status_id' => $newStatusId,
                'visited_status_ids' => [$newStatusId],
            ];

            return;
        }

        $this->statusChanges[$orderId]['final_status_id'] = $newStatusId;
        $this->statusChanges[$orderId]['visited_status_ids'][] = $newStatusId;
    }

    public function isEmpty(): bool
    {
        return $this->externalOrders === [] && $this->statusChanges === [];
    }

    public function flush(OrderNotificationService $service): void
    {
        if ($this->flushed) {
            return;
        }
        $this->flushed = true;

        $excludeActorId = $this->external ? null : $this->excludeActorId;

        if ($this->externalOrders !== []) {
            $service->notifyExternalOrdersCreated(array_values($this->externalOrders), $excludeActorId);
        }

        if ($this->statusChanges !== []) {
            $effective = [];

            foreach ($this->statusChanges as $change) {
                $effectiveStatusId = $this->resolveEffectiveStatusId($change);
                if ($effectiveStatusId === null) {
                    continue;
                }

                $effective[] = [
                    'order_id' => $change['order_id'],
                    'account_id' => $change['account_id'],
                    'initial_status_id' => $change['initial_status_id'],
                    'final_status_id' => $effectiveStatusId,
                ];
            }

            if ($effective !== []) {
                $service->notifyStatusChanges($effective, $excludeActorId);
            }
        }
    }

    /**
     * @param  array{order_id: int, account_id: int, initial_status_id: ?int, final_status_id: int, visited_status_ids: int[]}  $change
     */
    private function resolveEffectiveStatusId(array $change): ?int
    {
        $initial = $change['initial_status_id'];
        $final = $change['final_status_id'];

        if ($initial === $final) {
            return null;
        }

        if (in_array($final, OrderNotificationService::MAJOR_STATUS_IDS, true)) {
            return $final;
        }

        // Preserve Confirmée (#4) when a newly confirmed order automatically chains into
        // En préparation (#5) within the same batch (e.g. OrderConfirmationSyncService).
        if (
            $final === OrderStatus::IN_PREPARATION
            && $initial !== OrderStatus::CONFIRMED
            && in_array(OrderStatus::CONFIRMED, $change['visited_status_ids'], true)
        ) {
            return OrderStatus::CONFIRMED;
        }

        return null;
    }
}

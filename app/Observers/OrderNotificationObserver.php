<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Notifications\OrderNotificationContext;

/**
 * Observes Order status transitions across all writers (dashboard updates, bulk updates,
 * Afra sync, ASAP webhooks, NextController external API, exchanges, delivery swaps).
 *
 * Captures the previous status in `updating` before Eloquent syncs original attributes,
 * then hands off to OrderNotificationContext in `updated` (which itself is DB::afterCommit-aware
 * so rolled-back transactions never produce notifications).
 */
class OrderNotificationObserver
{
    /** @var array<int, ?int> */
    private static array $previousStatusByObjectId = [];

    public function updating(Order $order): void
    {
        if (! $order->isDirty('order_status_id')) {
            return;
        }

        $raw = $order->getRawOriginal('order_status_id');
        self::$previousStatusByObjectId[spl_object_id($order)] = is_numeric($raw) ? (int) $raw : null;
    }

    public function updated(Order $order): void
    {
        $objectId = spl_object_id($order);
        $oldStatus = self::$previousStatusByObjectId[$objectId] ?? null;
        unset(self::$previousStatusByObjectId[$objectId]);

        if (! $order->wasChanged('order_status_id')) {
            return;
        }

        $newStatus = (int) $order->order_status_id;
        if ($oldStatus === $newStatus || ! $order->id || ! $order->account_id) {
            return;
        }

        OrderNotificationContext::recordStatusChange(
            orderId: (int) $order->id,
            accountId: (int) $order->account_id,
            oldStatusId: $oldStatus,
            newStatusId: $newStatus,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\AsapDeliveryStatusUpdated;
use App\Models\Order;
use App\Models\OrderStatus as OrderStatusModel;
use App\Services\Notifications\OrderNotificationContext;
use App\Support\Orders\OrderStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class HandleAsapDeliveryStatusUpdated
{
    /**
     * Canonical mapping from normalized (ASCII lowercase) ASAP Delivery webhook states
     * to `order_statuses.id`. Avoids fragile lookups against `order_statuses.title`,
     * which can contain legacy mojibake encodings in production databases.
     *
     * @var array<string, int>
     */
    private const CANONICAL_STATUS_IDS = [
        'en attente de ramassage' => OrderStatus::PENDING,
        'livre' => OrderStatus::DELIVERED,
        'livree' => OrderStatus::DELIVERED,
        'livre (paye)' => OrderStatus::DELIVERED,
        'annule' => OrderStatus::CANCELLED,
        'annulee' => OrderStatus::CANCELLED,
        'refuse' => OrderStatus::ABANDONED,
        'refusee' => OrderStatus::ABANDONED,
        'reporte' => OrderStatus::IN_TROUBLE,
        'reportee' => OrderStatus::IN_TROUBLE,
        'programme' => OrderStatus::IN_PREPARATION,
        'programmee' => OrderStatus::IN_PREPARATION,
    ];

    public function handle(AsapDeliveryStatusUpdated $event): void
    {
        $order = Order::where('code', $event->code)
            ->orWhere('shipping_code', $event->code)
            ->first();

        if (! $order) {
            Log::warning('ASAP Delivery webhook order not found.', [
                'code' => $event->code,
                'state' => $event->state,
            ]);
            return;
        }

        $state = trim($event->state);
        $statusId = $this->resolveStatusId($state);

        if ($statusId !== null) {
            $order->order_status_id = $statusId;
        }

        $order->note = $this->appendDeliveryNote($order->note, $event);

        if ($statusId === null) {
            $order->meta = $this->mergeMeta($order->meta, [
                'asap_delivery_state' => $state,
                'asap_delivery_note' => $event->note,
                'asap_delivery_reported_at' => $event->timestamp,
            ]);
        }

        OrderNotificationContext::asExternal(function () use ($order) {
            $order->save();
        }, 'asap');
    }

    private function resolveStatusId(string $state): ?int
    {
        if ($state === '') {
            return null;
        }

        $normalized = Str::lower(Str::ascii($state));
        if (isset(self::CANONICAL_STATUS_IDS[$normalized])) {
            return self::CANONICAL_STATUS_IDS[$normalized];
        }

        $fallbackStatus = OrderStatusModel::where('title', $state)->first();

        return $fallbackStatus ? (int) $fallbackStatus->id : null;
    }

    private function appendDeliveryNote(?string $existingNote, AsapDeliveryStatusUpdated $event): string
    {
        $noteLines = [];

        if (filled($existingNote)) {
            $noteLines[] = trim($existingNote);
        }

        $deliveryNote = sprintf(
            'ASAP Delivery update: %s at %s',
            $event->state,
            date('Y-m-d H:i:s', $event->timestamp)
        );

        if ($event->note) {
            $deliveryNote .= sprintf(' (%s)', $event->note);
        }

        $noteLines[] = $deliveryNote;

        return implode("\n", $noteLines);
    }

    private function mergeMeta($meta, array $data): string
    {
        $decoded = [];

        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $decoded = [];
            }
        } elseif (is_array($meta)) {
            $decoded = $meta;
        }

        return json_encode(array_merge($decoded, $data), JSON_UNESCAPED_UNICODE);
    }
}

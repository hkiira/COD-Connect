<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Structured database notification for external order creations and major order status transitions.
 * Kept separate from AppAlert so existing sync alerts remain untouched and frontend clients can
 * render localized messages from event_key + params in fr/en/ar while keeping a readable fallback.
 */
class OrderNotification extends Notification
{
    /**
     * @param  array<string, mixed>  $params
     * @param  int[]  $orderIds
     */
    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $link,
        private readonly string $category,
        private readonly string $type,
        private readonly string $severity,
        private readonly string $eventKey,
        private readonly array $params = [],
        private readonly ?int $orderId = null,
        private readonly array $orderIds = [],
        private readonly ?int $statusId = null,
        private readonly ?string $source = null,
        private readonly bool $isBulk = false,
    ) {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'link' => $this->link,
            'category' => $this->category,
            'type' => $this->type,
            'severity' => $this->severity,
            'event_key' => $this->eventKey,
            'params' => $this->params,
            'order_id' => $this->orderId,
            'order_ids' => array_slice(array_values(array_map('intval', $this->orderIds)), 0, 20),
            'status_id' => $this->statusId,
            'source' => $this->source,
            'is_bulk' => $this->isBulk,
        ];
    }
}

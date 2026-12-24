<?php

namespace App\Services\Notifications;

use App\Models\AccountUser;
use App\Models\NotificationPreference;
use App\Models\NotificationPushToken;
use App\Models\Order;
use App\Notifications\OrderNotification;
use App\Services\AccessPermissionService;
use App\Support\Orders\OrderStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Resolves recipients (permission-based routing + assigned agent + orders.view guard),
 * enforces per-user preferences and self-notification rules, groups bulk batches per recipient
 * (1 order -> direct link, 2+ orders -> 1 summary linking to filtered list), stores database
 * notifications, and dispatches urgent Expo push alerts.
 */
class OrderNotificationService
{
    public const EVENT_ORDER_CREATED_EXTERNAL = NotificationPreference::EVENT_ORDER_CREATED_EXTERNAL;
    public const EVENT_STATUS_CONFIRMED = NotificationPreference::EVENT_STATUS_CONFIRMED;
    public const EVENT_STATUS_DELIVERED = NotificationPreference::EVENT_STATUS_DELIVERED;
    public const EVENT_STATUS_CANCELLED = NotificationPreference::EVENT_STATUS_CANCELLED;
    public const EVENT_STATUS_IN_TROUBLE = NotificationPreference::EVENT_STATUS_IN_TROUBLE;

    public const MAJOR_STATUS_IDS = [
        OrderStatus::CONFIRMED,
        OrderStatus::DELIVERED,
        OrderStatus::CANCELLED,
        OrderStatus::IN_TROUBLE,
    ];

    public const STATUS_TO_EVENT = [
        OrderStatus::CONFIRMED => self::EVENT_STATUS_CONFIRMED,
        OrderStatus::DELIVERED => self::EVENT_STATUS_DELIVERED,
        OrderStatus::CANCELLED => self::EVENT_STATUS_CANCELLED,
        OrderStatus::IN_TROUBLE => self::EVENT_STATUS_IN_TROUBLE,
    ];

    public const URGENT_PUSH_EVENTS = [
        self::EVENT_ORDER_CREATED_EXTERNAL,
        self::EVENT_STATUS_IN_TROUBLE,
        self::EVENT_STATUS_CANCELLED,
    ];

    public function __construct(
        private readonly AccessPermissionService $accessService,
        private readonly ExpoPushService $expoPushService,
    ) {
    }

    /**
     * @param  array<int, array{order_id: int, account_id: int, source_key: string, source_label: string}>  $entries
     */
    public function notifyExternalOrdersCreated(array $entries, ?int $excludeActorId = null): void
    {
        if ($entries === [] || ! $this->hasRequiredTables()) {
            return;
        }

        $orderIds = array_values(array_unique(array_map(fn ($e) => (int) $e['order_id'], $entries)));
        $ordersById = Order::withoutGlobalScopes()
            ->with(['customer', 'activePvas'])
            ->whereIn('id', $orderIds)
            ->get()
            ->keyBy('id');

        if ($ordersById->isEmpty()) {
            return;
        }

        // Group incoming orders by (account_id, source_key, source_label)
        $groups = [];
        foreach ($entries as $entry) {
            $order = $ordersById->get((int) $entry['order_id']);
            if (! $order) {
                continue;
            }
            $accountId = (int) ($order->account_id ?: $entry['account_id']);
            $sourceKey = $this->normalizeSourceKey((string) ($entry['source_key'] ?? 'external'));
            $sourceLabel = trim((string) ($entry['source_label'] ?? '')) ?: $this->defaultSourceLabel($sourceKey, 'fr');
            $groupKey = "{$accountId}|{$sourceKey}|{$sourceLabel}";

            $groups[$groupKey] ??= [
                'account_id' => $accountId,
                'source_key' => $sourceKey,
                'source_label' => $sourceLabel,
                'orders' => [],
            ];
            $groups[$groupKey]['orders'][(int) $order->id] = $order;
        }

        $pushMessages = [];
        $rowsToInsert = [];
        $contextByAccount = [];
        $now = now()->toDateTimeString();

        foreach ($groups as $group) {
            $accountId = (int) $group['account_id'];
            $sourceKey = $group['source_key'];
            $sourceLabel = $group['source_label'];
            $orders = array_values($group['orders']);

            $context = $contextByAccount[$accountId] ??= $this->loadAccountRecipientContext($accountId);
            if ($context['users']->isEmpty()) {
                continue;
            }

            // Compute per-recipient eligible orders so bulk vs single is accurate for every user
            /** @var array<int, Order[]> $perRecipient */
            $perRecipient = [];
            foreach ($orders as $order) {
                $assignedTo = $this->assignedTo($order);
                foreach ($context['users'] as $au) {
                    if (! $this->isRecipientEligible($au, self::EVENT_ORDER_CREATED_EXTERNAL, $assignedTo, $excludeActorId, $context)) {
                        continue;
                    }
                    $perRecipient[(int) $au->id][] = $order;
                }
            }

            foreach ($perRecipient as $auId => $recipientOrders) {
                /** @var AccountUser $recipient */
                $recipient = $context['usersById'][$auId];
                $prefs = $context['prefs'][$auId] ?? NotificationPreference::DEFAULTS;
                $locale = (string) ($prefs['locale'] ?? 'fr');

                $notification = $this->buildExternalOrderNotification($recipientOrders, $sourceKey, $sourceLabel, $locale);
                $payload = $notification->toArray($recipient);
                $notificationId = (string) Str::uuid();
                $rowsToInsert[] = $this->buildDatabaseNotificationRow($recipient, $notificationId, $payload, $now);

                if ($this->shouldSendPush(self::EVENT_ORDER_CREATED_EXTERNAL, $prefs)) {
                    $pushMessages = array_merge(
                        $pushMessages,
                        $this->buildExpoMessages($context['tokens'][$auId] ?? [], $payload, $notificationId)
                    );
                }
            }
        }

        $this->bulkInsertNotifications($rowsToInsert);

        if ($pushMessages !== []) {
            $this->expoPushService->dispatch($pushMessages);
        }
    }

    /**
     * @param  array<int, array{order_id: int, account_id: int, initial_status_id: ?int, final_status_id: int}>  $changes
     */
    public function notifyStatusChanges(array $changes, ?int $excludeActorId = null): void
    {
        if ($changes === [] || ! $this->hasRequiredTables()) {
            return;
        }

        $majorChanges = array_values(array_filter(
            $changes,
            fn (array $change) => isset(self::STATUS_TO_EVENT[(int) $change['final_status_id']])
                && $change['initial_status_id'] !== $change['final_status_id']
        ));

        if ($majorChanges === []) {
            return;
        }

        $orderIds = array_values(array_unique(array_map(fn ($c) => (int) $c['order_id'], $majorChanges)));
        $ordersById = Order::withoutGlobalScopes()
            ->with(['customer', 'activePvas'])
            ->whereIn('id', $orderIds)
            ->get()
            ->keyBy('id');

        if ($ordersById->isEmpty()) {
            return;
        }

        // Group by (account_id, final_status_id)
        $groups = [];
        foreach ($majorChanges as $change) {
            $order = $ordersById->get((int) $change['order_id']);
            if (! $order) {
                continue;
            }
            $accountId = (int) ($order->account_id ?: $change['account_id']);
            $statusId = (int) $change['final_status_id'];
            $groupKey = "{$accountId}|{$statusId}";

            $groups[$groupKey] ??= [
                'account_id' => $accountId,
                'status_id' => $statusId,
                'items' => [],
            ];
            $groups[$groupKey]['items'][(int) $order->id] = [
                'order' => $order,
                'old_status_id' => $change['initial_status_id'],
            ];
        }

        $pushMessages = [];
        $rowsToInsert = [];
        $contextByAccount = [];
        $now = now()->toDateTimeString();

        foreach ($groups as $group) {
            $accountId = (int) $group['account_id'];
            $statusId = (int) $group['status_id'];
            $eventType = self::STATUS_TO_EVENT[$statusId];
            $items = array_values($group['items']);

            $context = $contextByAccount[$accountId] ??= $this->loadAccountRecipientContext($accountId);
            if ($context['users']->isEmpty()) {
                continue;
            }

            /** @var array<int, array<int, array{order: Order, old_status_id: ?int}>> $perRecipient */
            $perRecipient = [];
            foreach ($items as $item) {
                $assignedTo = $this->assignedTo($item['order']);
                foreach ($context['users'] as $au) {
                    if (! $this->isRecipientEligible($au, $eventType, $assignedTo, $excludeActorId, $context)) {
                        continue;
                    }
                    $perRecipient[(int) $au->id][] = $item;
                }
            }

            foreach ($perRecipient as $auId => $recipientItems) {
                /** @var AccountUser $recipient */
                $recipient = $context['usersById'][$auId];
                $prefs = $context['prefs'][$auId] ?? NotificationPreference::DEFAULTS;
                $locale = (string) ($prefs['locale'] ?? 'fr');

                $notification = $this->buildStatusNotification($recipientItems, $statusId, $eventType, $locale);
                $payload = $notification->toArray($recipient);
                $notificationId = (string) Str::uuid();
                $rowsToInsert[] = $this->buildDatabaseNotificationRow($recipient, $notificationId, $payload, $now);

                if ($this->shouldSendPush($eventType, $prefs)) {
                    $pushMessages = array_merge(
                        $pushMessages,
                        $this->buildExpoMessages($context['tokens'][$auId] ?? [], $payload, $notificationId)
                    );
                }
            }
        }

        $this->bulkInsertNotifications($rowsToInsert);

        if ($pushMessages !== []) {
            $this->expoPushService->dispatch($pushMessages);
        }
    }

    /**
     * @param  Order[]  $orders
     */
    private function buildExternalOrderNotification(array $orders, string $sourceKey, string $sourceLabel, string $locale): OrderNotification
    {
        $count = count($orders);
        $orderIds = array_map(fn (Order $o) => (int) $o->id, $orders);
        $orderCodes = array_values(array_filter(array_map(fn (Order $o) => (string) ($o->code ?: "#{$o->id}"), array_slice($orders, 0, 5))));
        $displaySource = $this->displaySourceLabel($sourceKey, $sourceLabel, $locale);

        if ($count === 1) {
            $order = $orders[0];
            $code = (string) ($order->code ?: "#{$order->id}");
            $customerName = trim((string) ($order->customer?->name ?? ''));
            $total = $this->formatAmount($this->orderTotal($order));

            [$title, $message] = match ($locale) {
                'en' => [
                    "New order {$code} ({$displaySource})",
                    trim(($customerName !== '' ? "{$customerName} · " : '') . "{$total} MAD"),
                ],
                'ar' => [
                    "طلب جديد {$code} ({$displaySource})",
                    trim(($customerName !== '' ? "{$customerName} · " : '') . "{$total} درهم"),
                ],
                default => [
                    "Nouvelle commande {$code} ({$displaySource})",
                    trim(($customerName !== '' ? "{$customerName} · " : '') . "{$total} DH"),
                ],
            };

            return new OrderNotification(
                title: $title,
                message: $message,
                link: "/dashboard/order/{$order->id}",
                category: 'orders',
                type: self::EVENT_ORDER_CREATED_EXTERNAL,
                severity: 'info',
                eventKey: 'order.created_external',
                params: [
                    'order_id' => (int) $order->id,
                    'order_code' => $code,
                    'customer_name' => $customerName,
                    'total' => $total,
                    'currency' => 'DH',
                    'source_key' => $sourceKey,
                    'source' => $sourceLabel,
                    'status_id' => OrderStatus::PENDING,
                    'count' => 1,
                ],
                orderId: (int) $order->id,
                orderIds: [(int) $order->id],
                statusId: OrderStatus::PENDING,
                source: $sourceKey,
                isBulk: false,
            );
        }

        $codesPreview = implode(', ', $orderCodes) . ($count > count($orderCodes) ? '…' : '');
        [$title, $message] = match ($locale) {
            'en' => [
                "{$count} new orders ({$displaySource})",
                $codesPreview !== '' ? "Orders: {$codesPreview}" : "{$count} external orders imported.",
            ],
            'ar' => [
                "{$count} طلبات جديدة ({$displaySource})",
                $codesPreview !== '' ? "الطلبات: {$codesPreview}" : "تم استيراد {$count} طلبات خارجية.",
            ],
            default => [
                "{$count} nouvelles commandes ({$displaySource})",
                $codesPreview !== '' ? "Commandes : {$codesPreview}" : "{$count} commandes externes reçues.",
            ],
        };

        return new OrderNotification(
            title: $title,
            message: $message,
            link: '/dashboard/order?status=' . OrderStatus::PENDING,
            category: 'orders',
            type: self::EVENT_ORDER_CREATED_EXTERNAL,
            severity: 'info',
            eventKey: 'order.created_external_bulk',
            params: [
                'count' => $count,
                'source_key' => $sourceKey,
                'source' => $sourceLabel,
                'order_codes' => $orderCodes,
                'status_id' => OrderStatus::PENDING,
            ],
            orderId: null,
            orderIds: $orderIds,
            statusId: OrderStatus::PENDING,
            source: $sourceKey,
            isBulk: true,
        );
    }

    /**
     * @param  array<int, array{order: Order, old_status_id: ?int}>  $items
     */
    private function buildStatusNotification(array $items, int $statusId, string $eventType, string $locale): OrderNotification
    {
        $count = count($items);
        $orders = array_map(fn ($item) => $item['order'], $items);
        $orderIds = array_map(fn (Order $o) => (int) $o->id, $orders);
        $orderCodes = array_values(array_filter(array_map(fn (Order $o) => (string) ($o->code ?: "#{$o->id}"), array_slice($orders, 0, 5))));
        $statusLabel = $this->statusLabel($statusId, $locale);
        $severity = $this->severityForStatus($statusId);

        if ($count === 1) {
            $order = $orders[0];
            $oldStatusId = $items[0]['old_status_id'];
            $code = (string) ($order->code ?: "#{$order->id}");
            $customerName = trim((string) ($order->customer?->name ?? ''));
            $total = $this->formatAmount($this->orderTotal($order));

            [$title, $message] = match ($locale) {
                'en' => [
                    "Order {$code} — {$statusLabel}",
                    trim(($customerName !== '' ? "{$customerName} · " : '') . "{$total} MAD"),
                ],
                'ar' => [
                    "الطلب {$code} — {$statusLabel}",
                    trim(($customerName !== '' ? "{$customerName} · " : '') . "{$total} درهم"),
                ],
                default => [
                    "Commande {$code} — {$statusLabel}",
                    trim(($customerName !== '' ? "{$customerName} · " : '') . "{$total} DH"),
                ],
            };

            return new OrderNotification(
                title: $title,
                message: $message,
                link: "/dashboard/order/{$order->id}",
                category: 'statuses',
                type: $eventType,
                severity: $severity,
                eventKey: 'order.status_changed',
                params: [
                    'order_id' => (int) $order->id,
                    'order_code' => $code,
                    'customer_name' => $customerName,
                    'total' => $total,
                    'currency' => 'DH',
                    'status_id' => $statusId,
                    'old_status_id' => $oldStatusId,
                    'count' => 1,
                ],
                orderId: (int) $order->id,
                orderIds: [(int) $order->id],
                statusId: $statusId,
                source: null,
                isBulk: false,
            );
        }

        $codesPreview = implode(', ', $orderCodes) . ($count > count($orderCodes) ? '…' : '');
        [$title, $message] = match ($locale) {
            'en' => [
                "{$count} orders — {$statusLabel}",
                $codesPreview !== '' ? "Orders: {$codesPreview}" : "{$count} orders updated to {$statusLabel}.",
            ],
            'ar' => [
                "{$count} طلبات — {$statusLabel}",
                $codesPreview !== '' ? "الطلبات: {$codesPreview}" : "تم تحديث {$count} طلبات إلى {$statusLabel}.",
            ],
            default => [
                "{$count} commandes — {$statusLabel}",
                $codesPreview !== '' ? "Commandes : {$codesPreview}" : "{$count} commandes passées à {$statusLabel}.",
            ],
        };

        return new OrderNotification(
            title: $title,
            message: $message,
            link: "/dashboard/order?status={$statusId}",
            category: 'statuses',
            type: $eventType,
            severity: $severity,
            eventKey: 'order.status_changed_bulk',
            params: [
                'count' => $count,
                'status_id' => $statusId,
                'order_codes' => $orderCodes,
            ],
            orderId: null,
            orderIds: $orderIds,
            statusId: $statusId,
            source: null,
            isBulk: true,
        );
    }

    /**
     * @return array{
     *   users: Collection<int, AccountUser>,
     *   usersById: array<int, AccountUser>,
     *   permissions: array<int, array<int, string>>,
     *   admins: array<int, bool>,
     *   managers: array<int, bool>,
     *   prefs: array<int, array<string, mixed>>,
     *   tokens: array<int, string[]>
     * }
     */
    private function loadAccountRecipientContext(int $accountId): array
    {
        $users = AccountUser::query()
            ->where('account_id', $accountId)
            ->where('statut', 1)
            ->whereHas('user', function ($q) {
                $q->whereNull('deleted_at')
                    ->where(fn ($u) => $u->whereNull('statut')->orWhere('statut', 1));
            })
            ->get();

        $usersById = [];
        $ids = [];

        foreach ($users as $au) {
            $id = (int) $au->id;
            $ids[] = $id;
            $usersById[$id] = $au;
        }

        $access = $this->accessService->batchAccessForAccountUsers($accountId, $users);
        $prefs = NotificationPreference::mapForAccountUsers($ids);

        $tokens = [];
        if ($ids !== [] && Schema::hasTable('notification_push_tokens')) {
            NotificationPushToken::query()
                ->whereIn('account_user_id', $ids)
                ->where('is_active', true)
                ->get(['account_user_id', 'token'])
                ->each(function (NotificationPushToken $row) use (&$tokens) {
                    $tokens[(int) $row->account_user_id][] = (string) $row->token;
                });
        }

        return [
            'users' => $users,
            'usersById' => $usersById,
            'permissions' => $access['permissions'],
            'admins' => $access['admins'],
            'managers' => $access['managers'],
            'prefs' => $prefs,
            'tokens' => $tokens,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function isRecipientEligible(
        AccountUser $au,
        string $eventType,
        ?int $assignedTo,
        ?int $excludeActorId,
        array $context
    ): bool {
        $auId = (int) $au->id;

        if ($excludeActorId !== null && $auId === $excludeActorId) {
            return false;
        }

        $perms = $context['permissions'][$auId] ?? [];

        // Minimum guard across all order notifications: orders.view
        if (! in_array('orders.view', $perms, true)) {
            return false;
        }

        $prefs = $context['prefs'][$auId] ?? NotificationPreference::DEFAULTS;
        if (! NotificationPreference::isEventEnabled($prefs, $eventType)) {
            return false;
        }

        // Admins & managers receive all 5 event types
        if (($context['admins'][$auId] ?? false) || ($context['managers'][$auId] ?? false)) {
            return true;
        }

        // Assigned agent always receives notifications for their assigned order
        if ($assignedTo !== null && $auId === $assignedTo) {
            return true;
        }

        return match ($eventType) {
            self::EVENT_ORDER_CREATED_EXTERNAL => in_array('orders.confirm', $perms, true),
            self::EVENT_STATUS_CONFIRMED => in_array('orders.prepare', $perms, true),
            self::EVENT_STATUS_DELIVERED,
            self::EVENT_STATUS_CANCELLED,
            self::EVENT_STATUS_IN_TROUBLE => in_array('orders.track', $perms, true) || in_array('orders.recover', $perms, true),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildDatabaseNotificationRow(
        AccountUser $recipient,
        string $notificationId,
        array $payload,
        string $timestamp
    ): array {
        return [
            'id' => $notificationId,
            'type' => OrderNotification::class,
            'notifiable_type' => $recipient->getMorphClass(),
            'notifiable_id' => (int) $recipient->getKey(),
            'data' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'read_at' => null,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }

    /**
     * Bulk-inserts database notification rows in a single query (chunked only for very large accounts).
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function bulkInsertNotifications(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('notifications')->insert($chunk);
        }
    }

    /** @param array<string, mixed> $prefs */
    private function shouldSendPush(string $eventType, array $prefs): bool
    {
        if (! in_array($eventType, self::URGENT_PUSH_EVENTS, true)) {
            return false;
        }

        return (bool) ($prefs['mobile_push_enabled'] ?? true)
            && NotificationPreference::isEventEnabled($prefs, $eventType);
    }

    /**
     * @param  string[]  $tokens
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    private function buildExpoMessages(array $tokens, array $payload, ?string $notificationId = null): array
    {
        $messages = [];
        foreach (array_values(array_unique($tokens)) as $token) {
            if (! NotificationPushToken::isValidExpoToken($token)) {
                continue;
            }
            $messages[] = [
                'to' => $token,
                'sound' => 'default',
                'priority' => 'high',
                'channelId' => 'orders-urgent',
                'title' => (string) ($payload['title'] ?? 'CodConnect'),
                'body' => (string) ($payload['message'] ?? ''),
                'data' => [
                    'notification_id' => $notificationId,
                    'link' => $payload['link'] ?? null,
                    'order_id' => $payload['order_id'] ?? null,
                    'status_id' => $payload['status_id'] ?? null,
                    'event_key' => $payload['event_key'] ?? null,
                    'type' => $payload['type'] ?? null,
                    'category' => $payload['category'] ?? null,
                ],
            ];
        }

        return $messages;
    }

    private function hasRequiredTables(): bool
    {
        try {
            return Schema::hasTable('notifications')
                && Schema::hasTable('account_user')
                && Schema::hasTable(config('permission.table_names.roles', 'roles'))
                && Schema::hasTable(config('permission.table_names.permissions', 'permissions'))
                && Schema::hasTable(config('permission.table_names.model_has_roles', 'model_has_roles'));
        } catch (\Throwable $e) {
            Log::warning('OrderNotificationService schema check failed: ' . $e->getMessage());

            return false;
        }
    }

    private function assignedTo(Order $order): ?int
    {
        $raw = $order->getAttribute('assigned_to');

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    private function orderTotal(Order $order): float
    {
        $itemsTotal = 0.0;
        if ($order->relationLoaded('activePvas')) {
            foreach ($order->activePvas as $pva) {
                $itemsTotal += ((float) ($pva->pivot->price ?? 0)) * ((float) ($pva->pivot->quantity ?? 0));
            }
        }
        $discount = (float) ($order->discount ?? 0);
        $carrierPrice = (float) ($order->carrier_price ?? 0);

        return max(0.0, round($itemsTotal - $discount + $carrierPrice, 2));
    }

    private function formatAmount(float $amount): string
    {
        return fmod($amount, 1.0) === 0.0
            ? number_format($amount, 0, ',', ' ')
            : number_format($amount, 2, ',', ' ');
    }

    private function normalizeSourceKey(string $sourceKey): string
    {
        $key = Str::lower(trim($sourceKey));

        return match (true) {
            str_contains($key, 'woo') || $key === 'wc' => 'woocommerce',
            str_contains($key, 'tiktok') => 'tiktok',
            str_contains($key, 'excel') || str_contains($key, 'xlsx') || str_contains($key, 'import') => 'excel',
            str_contains($key, 'storefront') || str_contains($key, 'api') || str_contains($key, 'next') => 'storefront',
            default => $key !== '' ? $key : 'external',
        };
    }

    private function defaultSourceLabel(string $sourceKey, string $locale): string
    {
        return match ($sourceKey) {
            'woocommerce' => 'WooCommerce',
            'tiktok' => 'TikTok',
            'excel' => 'Excel',
            'storefront' => match ($locale) {
                'en' => 'Storefront API',
                'ar' => 'واجهة المتجر API',
                default => 'Site / API',
            },
            default => match ($locale) {
                'en' => 'External',
                'ar' => 'خارجي',
                default => 'Externe',
            },
        };
    }

    private function displaySourceLabel(string $sourceKey, string $sourceLabel, string $locale): string
    {
        if (in_array(Str::lower(trim($sourceLabel)), ['storefront', 'api', 'external', 'woocommerce', 'tiktok', 'excel'], true)) {
            return $this->defaultSourceLabel($sourceKey, $locale);
        }

        return $sourceLabel;
    }

    private function statusLabel(int $statusId, string $locale): string
    {
        return match ($locale) {
            'en' => match ($statusId) {
                OrderStatus::CONFIRMED => 'Confirmed',
                OrderStatus::DELIVERED => 'Delivered',
                OrderStatus::CANCELLED => 'Cancelled',
                OrderStatus::IN_TROUBLE => 'In trouble',
                default => 'Updated',
            },
            'ar' => match ($statusId) {
                OrderStatus::CONFIRMED => 'مؤكدة',
                OrderStatus::DELIVERED => 'تم التوصيل',
                OrderStatus::CANCELLED => 'ملغاة',
                OrderStatus::IN_TROUBLE => 'قيد التعليق',
                default => 'محدّثة',
            },
            default => match ($statusId) {
                OrderStatus::CONFIRMED => 'Confirmée',
                OrderStatus::DELIVERED => 'Livrée',
                OrderStatus::CANCELLED => 'Annulée',
                OrderStatus::IN_TROUBLE => 'En souffrance',
                default => 'Mise à jour',
            },
        };
    }

    private function severityForStatus(int $statusId): string
    {
        return match ($statusId) {
            OrderStatus::CONFIRMED => 'info',
            OrderStatus::DELIVERED => 'success',
            OrderStatus::CANCELLED => 'error',
            OrderStatus::IN_TROUBLE => 'warning',
            default => 'info',
        };
    }

    /**
     * Resolves active recipients for legacy operational AppAlert senders:
     * - Always excludes inactive (`users.statut = 0`) and soft-deleted `User` accounts when `users` exists.
     * - Filters by effective permissions (admin or any of `$anyPermissions`) in O(1) queries when RBAC tables exist.
     * - Falls back gracefully to active `AccountUser` rows on minimal SQLite schemas (e.g. unit/feature tests without RBAC tables).
     *
     * @param  string[]  $anyPermissions
     * @return Collection<int, AccountUser>
     */
    public static function eligibleAlertRecipients(int $accountId, array $anyPermissions = []): Collection
    {
        $query = AccountUser::query()
            ->where('account_id', $accountId)
            ->where('statut', 1);

        try {
            if (Schema::hasTable('users')) {
                $query->whereHas('user', function ($q) {
                    $q->whereNull('deleted_at')
                        ->where(fn ($u) => $u->whereNull('statut')->orWhere('statut', 1));
                });
            }
        } catch (\Throwable) {
            // Minimal schema without users table
        }

        $users = $query->get();
        if ($users->isEmpty() || $anyPermissions === []) {
            return $users;
        }

        try {
            $hasRbac = Schema::hasTable(config('permission.table_names.roles', 'roles'))
                && Schema::hasTable(config('permission.table_names.permissions', 'permissions'))
                && Schema::hasTable(config('permission.table_names.model_has_roles', 'model_has_roles'));
        } catch (\Throwable) {
            $hasRbac = false;
        }

        if (! $hasRbac) {
            return $users;
        }

        $access = app(AccessPermissionService::class)->batchAccessForAccountUsers($accountId, $users);

        return $users->filter(function (AccountUser $au) use ($access, $anyPermissions) {
            $id = (int) $au->id;
            if ($access['admins'][$id] ?? false) {
                return true;
            }

            $perms = $access['permissions'][$id] ?? [];
            foreach ($anyPermissions as $perm) {
                if (in_array($perm, $perms, true)) {
                    return true;
                }
            }

            return false;
        })->values();
    }
}

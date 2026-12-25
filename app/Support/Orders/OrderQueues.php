<?php

namespace App\Support\Orders;

use App\Services\OperationsOverviewService;
use App\Services\OrderConfirmationSettingsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * The work queues of the order workspaces (confirmation, tracking, recovery). A queue is a filter on the
 * orders query built from the order statuses and the reasons already in use (order_comment): the list and
 * the tab counters both go through apply(), so a badge always matches its rows.
 * Tracking and recovery queues follow the logistics exceptions rules (shipped = on a pickup).
 */
final class OrderQueues
{
    /** Queues of each workspace, in tab order. */
    public const WORKSPACES = [
        'confirmation' => ['new', 'callbacks_due', 'scheduled', 'no_answer', 'out_of_stock', 'abandoned_other', 'risk_review'],
        'tracking'     => ['to_ship', 'in_delivery', 'in_trouble', 'stuck', 'no_tracking'],
        'recovery'     => ['unpaid', 'returns_pending', 'paid'],
    ];

    /** An abandoned order is still worth a call back this many days after it was abandoned. */
    public const ABANDONED_RECENT_DAYS = 7;

    /**
     * Statuses a "Reporté" callback lives in: the confirmation "Reporté" moves the order to status 3,
     * which it shares with the out-of-stock reasons.
     */
    public const CALLBACK_STATUSES = [OrderStatus::PENDING, OrderStatus::OUT_OF_STOCK];

    public static function exists(?string $key): bool
    {
        if (! is_string($key) || ! str_contains($key, '.')) {
            return false;
        }
        [$workspace, $queue] = explode('.', $key, 2);

        return in_array($queue, self::WORKSPACES[$workspace] ?? [], true);
    }

    /** @return string[] the queue keys of a workspace, e.g. "confirmation.new" */
    public static function keys(string $workspace): array
    {
        return array_map(fn ($queue) => "{$workspace}.{$queue}", self::WORKSPACES[$workspace] ?? []);
    }

    /**
     * SQL predicate matching orders whose customer is blacklisted OR has >= 2 resolved sale orders
     * with a return rate >= $threshold (%).
     */
    public static function riskCustomerSql(int $threshold): string
    {
        $threshold = max(10, min(100, $threshold));
        $delivered = OrderStatus::DELIVERED;
        $paid = OrderStatus::PAID;
        $returned = OrderStatus::RETURNED;

        return "EXISTS (
            SELECT 1 FROM customers rc
            WHERE rc.id = orders.customer_id
              AND rc.deleted_at IS NULL
              AND (
                  rc.is_blacklisted = 1
                  OR (
                      SELECT CASE
                          WHEN SUM(CASE WHEN ro.order_status_id IN ({$delivered}, {$paid}, {$returned}) THEN 1 ELSE 0 END) >= 2
                           AND (SUM(CASE WHEN ro.order_status_id = {$returned} THEN 1 ELSE 0 END) * 100.0
                                / NULLIF(SUM(CASE WHEN ro.order_status_id IN ({$delivered}, {$paid}, {$returned}) THEN 1 ELSE 0 END), 0)) >= {$threshold}
                          THEN 1 ELSE 0
                      END
                      FROM orders ro
                      WHERE ro.customer_id = rc.id
                        AND ro.type = 'sale'
                        AND ro.deleted_at IS NULL
                  ) = 1
              )
        )";
    }

    /**
     * Restricts an orders query to a queue. `min_age_days` / `max_age_days` filter on the days spent in the
     * current status (the stuck threshold, the age buckets of unpaid deliveries).
     *
     * @param  array{min_age_days?: int|null, max_age_days?: int|null, account_id?: int|null, settings?: array<string, mixed>|null}  $options
     */
    public static function apply(Builder $query, string $key, array $options = []): Builder
    {
        $now = now();
        $accountId = (int) ($options['account_id'] ?? (function_exists('getAccountUser') ? (getAccountUser()?->account_id ?? 0) : 0));
        $settings = is_array($options['settings'] ?? null)
            ? $options['settings']
            : app(OrderConfirmationSettingsService::class)->forAccount($accountId);

        $abandonedDays = max(1, (int) ($settings['abandoned_recent_days'] ?? self::ABANDONED_RECENT_DAYS));
        $riskThreshold = max(10, min(100, (int) ($settings['risk_return_rate_threshold'] ?? 50)));
        $exhaustedAction = (string) ($settings['exhausted_action'] ?? 'auto_archive');
        $hasExhaustedColumn = self::hasExhaustedColumn();

        $recent = OrderAge::daysSql() . ' <= ' . $abandonedDays;
        $riskSql = self::riskCustomerSql($riskThreshold);
        $notRiskSql = 'NOT ' . $riskSql;

        // a return (pieces coming back: nothing to confirm, ship or collect) has its own list
        $query->where('orders.type', '!=', 'return');

        match ($key) {
            'confirmation.new' => $query->where('orders.order_status_id', OrderStatus::PENDING)
                ->whereNull('orders.callback_at')
                ->whereRaw($notRiskSql),
            // the date of a "Reporté" has come; a "Reporté" saved before its date was kept is due as well
            'confirmation.callbacks_due' => $query->whereIn('orders.order_status_id', self::CALLBACK_STATUSES)
                ->where(fn ($q) => $q->where('orders.callback_at', '<=', $now)
                    ->orWhere(fn ($legacy) => $legacy->where('orders.order_status_id', OrderStatus::OUT_OF_STOCK)
                        ->whereNull('orders.callback_at')
                        ->whereRaw(OrderReasons::lastIsPostponedSql())))
                ->whereRaw($notRiskSql),
            'confirmation.scheduled' => $query->whereIn('orders.order_status_id', self::CALLBACK_STATUSES)
                ->where('orders.callback_at', '>', $now),
            // abandoned because the customer did not answer ("Client ne répond pas"): call them again
            'confirmation.no_answer' => $query->where('orders.order_status_id', OrderStatus::ABANDONED)
                ->whereRaw(OrderReasons::lastIsNoAnswerSql())
                ->whereRaw($recent)
                ->whereRaw($notRiskSql)
                ->when($hasExhaustedColumn && $exhaustedAction === 'auto_archive', fn ($q) => $q->whereNull('orders.exhausted_at')),
            // status 3 because of an out-of-stock reason, not a "Reporté"
            'confirmation.out_of_stock' => $query->where('orders.order_status_id', OrderStatus::OUT_OF_STOCK)
                ->whereNull('orders.callback_at')
                ->whereRaw('NOT ' . OrderReasons::lastIsPostponedSql()),
            'confirmation.abandoned_other' => $query->where('orders.order_status_id', OrderStatus::ABANDONED)
                ->whereRaw('NOT ' . OrderReasons::lastIsNoAnswerSql())
                ->whereRaw($recent),
            // confirmation orders belonging to blacklisted or high-return-rate customers
            'confirmation.risk_review' => $query->whereRaw($riskSql)
                ->where(function ($q) use ($now, $recent, $hasExhaustedColumn, $exhaustedAction) {
                    $q->where(fn ($new) => $new->where('orders.order_status_id', OrderStatus::PENDING)
                        ->whereNull('orders.callback_at'))
                    ->orWhere(fn ($cb) => $cb->whereIn('orders.order_status_id', self::CALLBACK_STATUSES)
                        ->where(fn ($inner) => $inner->where('orders.callback_at', '<=', $now)
                            ->orWhere(fn ($legacy) => $legacy->where('orders.order_status_id', OrderStatus::OUT_OF_STOCK)
                                ->whereNull('orders.callback_at')
                                ->whereRaw(OrderReasons::lastIsPostponedSql()))))
                    ->orWhere(fn ($na) => $na->where('orders.order_status_id', OrderStatus::ABANDONED)
                        ->whereRaw(OrderReasons::lastIsNoAnswerSql())
                        ->whereRaw($recent)
                        ->when($hasExhaustedColumn && $exhaustedAction === 'auto_archive', fn ($ex) => $ex->whereNull('orders.exhausted_at')));
                }),

            'tracking.to_ship' => $query->whereIn('orders.order_status_id', [OrderStatus::CONFIRMED, OrderStatus::IN_PREPARATION]),
            'tracking.in_delivery' => $query->where('orders.order_status_id', OrderStatus::IN_DELIVERY),
            'tracking.in_trouble' => $query->where('orders.order_status_id', OrderStatus::IN_TROUBLE),
            'tracking.stuck' => $query->whereIn('orders.order_status_id', [OrderStatus::IN_DELIVERY, OrderStatus::IN_TROUBLE])
                ->whereNotNull('orders.pickup_id'),
            'tracking.no_tracking' => $query->where('orders.order_status_id', OrderStatus::IN_DELIVERY)
                ->where(fn ($q) => $q->whereNull('orders.shipping_code')->orWhere('orders.shipping_code', '')),

            'recovery.unpaid' => $query->where('orders.order_status_id', OrderStatus::DELIVERED)
                ->whereNull('orders.shipment_id')
                ->whereNotNull('orders.pickup_id'),
            'recovery.returns_pending' => $query->where('orders.order_status_id', OrderStatus::RETURNED)
                ->whereNull('orders.shipment_id')
                ->whereNotNull('orders.pickup_id'),
            'recovery.paid' => $query->where('orders.order_status_id', OrderStatus::PAID),
        };

        $minAge = $options['min_age_days'] ?? null;
        if ($key === 'tracking.stuck' && $minAge === null) {
            $minAge = OperationsOverviewService::DEFAULT_STUCK_DAYS;
        }
        if ($minAge !== null) {
            $query->whereRaw(OrderAge::daysSql() . ' >= ?', [(int) $minAge]);
        }
        if (($options['max_age_days'] ?? null) !== null) {
            $query->whereRaw(OrderAge::daysSql() . ' <= ?', [(int) $options['max_age_days']]);
        }

        return $query;
    }

    private static function hasExhaustedColumn(): bool
    {
        try {
            return Schema::hasTable('orders') && Schema::hasColumn('orders', 'exhausted_at');
        } catch (\Throwable) {
            return false;
        }
    }
}

<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Execution-scoped notification context stack.
 *
 * - `asExternal(...)`: wraps webhooks, cron jobs, carrier syncs, and external API endpoints.
 *   Never excludes an actor (all eligible recipients are notified) and batches all events in the run.
 * - `batch(...)`: wraps interactive dashboard operations (single/bulk order updates, imports, swaps).
 *   Excludes the acting AccountUser to prevent self-notifications and batches multi-order actions.
 * - Nested calls inherit an already-open outer batch (preserving external=true when an external
 *   controller delegates to OrderController::store/update).
 */
class OrderNotificationContext
{
    /** @var OrderNotificationBatch[] */
    private static array $stack = [];

    /**
     * Execute an external/webhook/cron/API operation with zero self-exclusion and automatic batching.
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function asExternal(callable $callback, ?string $source = null): mixed
    {
        return self::batch($callback, excludeActorId: null, external: true, source: $source);
    }

    /**
     * Execute a scoped batch. If already inside an outer batch, participates in that outer batch
     * so nested controller delegations (e.g. NextController -> OrderController::update) stay grouped
     * and preserve the outer external/actor semantics.
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function batch(
        callable $callback,
        ?int $excludeActorId = null,
        bool $external = false,
        ?string $source = null
    ): mixed {
        if (self::$stack !== []) {
            return $callback();
        }

        $batch = new OrderNotificationBatch(
            excludeActorId: $external ? null : $excludeActorId,
            external: $external,
            defaultSource: $source,
        );

        self::$stack[] = $batch;

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            array_pop(self::$stack);
            throw $e;
        }

        array_pop(self::$stack);

        $flush = static function () use ($batch): void {
            try {
                if (! $batch->isEmpty()) {
                    $batch->flush(app(OrderNotificationService::class));
                }
            } catch (\Throwable $e) {
                Log::warning('OrderNotificationContext batch flush failed: ' . $e->getMessage());
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($flush);
        } else {
            $flush();
        }

        return $result;
    }

    public static function currentBatch(): ?OrderNotificationBatch
    {
        if (self::$stack === []) {
            return null;
        }

        return self::$stack[array_key_last(self::$stack)];
    }

    public static function isExternal(): bool
    {
        $batch = self::currentBatch();

        return $batch ? $batch->external : false;
    }

    /**
     * Records an incoming external order creation. Deferred via DB::afterCommit when inside a
     * transaction so rolled-back imports never emit notifications.
     */
    public static function recordExternalOrderCreated(
        int $orderId,
        int $accountId,
        string $sourceKey,
        ?string $sourceLabel = null
    ): void {
        if ($orderId <= 0 || $accountId <= 0) {
            return;
        }

        $batch = self::currentBatch();
        $excludeActorId = self::resolveExcludeActorId();

        $record = static function () use ($batch, $orderId, $accountId, $sourceKey, $sourceLabel, $excludeActorId): void {
            try {
                if ($batch !== null) {
                    $batch->recordExternalOrderCreated($orderId, $accountId, $sourceKey, $sourceLabel);

                    return;
                }

                app(OrderNotificationService::class)->notifyExternalOrdersCreated([[
                    'order_id' => $orderId,
                    'account_id' => $accountId,
                    'source_key' => $sourceKey,
                    'source_label' => $sourceLabel ?: $sourceKey,
                ]], $excludeActorId);
            } catch (\Throwable $e) {
                Log::warning('OrderNotificationContext external order record failed: ' . $e->getMessage());
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($record);
        } else {
            $record();
        }
    }

    /**
     * Records an order status change observed on Eloquent update.
     */
    public static function recordStatusChange(int $orderId, int $accountId, ?int $oldStatusId, int $newStatusId): void
    {
        if ($orderId <= 0 || $accountId <= 0 || $oldStatusId === $newStatusId) {
            return;
        }

        $batch = self::currentBatch();
        $excludeActorId = self::resolveExcludeActorId();

        $record = static function () use ($batch, $orderId, $accountId, $oldStatusId, $newStatusId, $excludeActorId): void {
            try {
                if ($batch !== null) {
                    $batch->recordStatusChange($orderId, $accountId, $oldStatusId, $newStatusId);

                    return;
                }

                if (! in_array($newStatusId, OrderNotificationService::MAJOR_STATUS_IDS, true)) {
                    return;
                }

                app(OrderNotificationService::class)->notifyStatusChanges([[
                    'order_id' => $orderId,
                    'account_id' => $accountId,
                    'initial_status_id' => $oldStatusId,
                    'final_status_id' => $newStatusId,
                ]], $excludeActorId);
            } catch (\Throwable $e) {
                Log::warning('OrderNotificationContext status change record failed: ' . $e->getMessage());
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($record);
        } else {
            $record();
        }
    }

    public static function resolveExcludeActorId(): ?int
    {
        $batch = self::currentBatch();
        if ($batch !== null) {
            return $batch->external ? null : $batch->excludeActorId;
        }

        // Outside an explicit batch: exclude authenticated interactive API user,
        // never exclude in console/cron/unauthenticated webhook runs.
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        if (Auth::guard('api')->check() || Auth::check()) {
            $accountUser = function_exists('getAccountUser') ? getAccountUser() : null;

            return $accountUser ? (int) $accountUser->id : null;
        }

        return null;
    }

    public static function flush(): void
    {
        self::$stack = [];
    }
}

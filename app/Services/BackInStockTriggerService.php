<?php

namespace App\Services;

use App\Models\AccountUser;
use App\Models\Order;
use App\Notifications\AppAlert;
use App\Services\Notifications\OrderNotificationService;
use App\Support\Orders\OrderReasons;
use App\Support\Orders\OrderStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

class BackInStockTriggerService
{
    public function __construct(
        private readonly OrderConfirmationSettingsService $settingsService
    ) {
    }

    /**
     * Trigger restock handling for out-of-stock confirmation orders when stock enters
     * the account's warehouses for the given product variation attribute IDs.
     *
     * @param  array<int, int|string>  $pvaIds
     */
    public function handleStockEntered(int $accountId, array $pvaIds, ?int $warehouseId = null): int
    {
        if ($accountId <= 0 || !Schema::hasTable('orders') || !Schema::hasColumn('orders', 'restocked_at')) {
            return 0;
        }

        $cleanPvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds), fn (int $id) => $id > 0)));
        if ($cleanPvaIds === []) {
            return 0;
        }

        try {
            // Confirm at least one of the entered PVAs now has positive stock in this account's warehouses.
            $enteredStock = $this->availableStockByPva($accountId, $cleanPvaIds);
            $positiveEnteredIds = array_keys(array_filter($enteredStock, fn (float $qty) => $qty > 0));
            if ($positiveEnteredIds === []) {
                return 0;
            }

            $settings = $this->settingsService->forAccount($accountId);
            $autoRequeue = (bool) ($settings['auto_requeue_restocked'] ?? true);

            // Find candidate orders in confirmation.out_of_stock (not postponed, not yet flagged restocked)
            // that contain at least one of the newly positive PVAs.
            $candidateQuery = Order::withoutGlobalScopes()
                ->where('orders.account_id', $accountId)
                ->whereNull('orders.deleted_at')
                ->where('orders.type', '!=', 'return')
                ->where('orders.order_status_id', OrderStatus::OUT_OF_STOCK)
                ->whereNull('orders.callback_at')
                ->whereNull('orders.restocked_at')
                ->whereRaw('NOT ' . OrderReasons::lastIsPostponedSql())
                ->whereExists(function ($sub) use ($positiveEnteredIds) {
                    $sub->selectRaw('1')
                        ->from('order_pva as op')
                        ->whereColumn('op.order_id', 'orders.id')
                        ->whereNull('op.deleted_at')
                        ->where('op.quantity', '>', 0)
                        ->where('op.order_status_id', '!=', OrderStatus::ABANDONED)
                        ->whereIn('op.product_variation_attribute_id', $positiveEnteredIds);
                });

            $candidates = $candidateQuery->get(['id', 'code', 'account_id', 'order_status_id', 'assigned_to', 'warehouse_id']);
            if ($candidates->isEmpty()) {
                return 0;
            }

            $orderIds = $candidates->pluck('id')->map(fn ($id) => (int) $id)->all();

            // Fetch all active (non-abandoned) line PVAs for those candidate orders in one query.
            $linesByOrder = DB::table('order_pva')
                ->whereIn('order_id', $orderIds)
                ->whereNull('deleted_at')
                ->where('quantity', '>', 0)
                ->where('order_status_id', '!=', OrderStatus::ABANDONED)
                ->get(['order_id', 'product_variation_attribute_id'])
                ->groupBy('order_id');

            $allOrderPvaIds = $linesByOrder->flatten(1)
                ->pluck('product_variation_attribute_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $allStock = $this->availableStockByPva($accountId, $allOrderPvaIds);
            $hasCommentTypeColumn = Schema::hasColumn('order_comment', 'type');
            $now = now();
            $flaggedCount = 0;

            foreach ($candidates as $order) {
                $lines = $linesByOrder->get($order->id);
                if (!$lines || $lines->isEmpty()) {
                    continue;
                }

                $allInStock = $lines->every(function ($line) use ($allStock) {
                    $pvaId = (int) $line->product_variation_attribute_id;
                    return ($allStock[$pvaId] ?? 0.0) > 0;
                });

                if (!$allInStock) {
                    continue;
                }

                $newStatus = $autoRequeue ? OrderStatus::PENDING : OrderStatus::OUT_OF_STOCK;

                DB::transaction(function () use ($order, $newStatus, $autoRequeue, $hasCommentTypeColumn, $now) {
                    $locked = Order::withoutGlobalScopes()
                        ->whereKey($order->id)
                        ->where('order_status_id', OrderStatus::OUT_OF_STOCK)
                        ->whereNull('restocked_at')
                        ->lockForUpdate()
                        ->first();

                    if (!$locked) {
                        return;
                    }

                    $locked->restocked_at = $now;
                    if ($autoRequeue) {
                        $locked->order_status_id = OrderStatus::PENDING;
                    }
                    $locked->save();

                    if ($autoRequeue) {
                        DB::table('order_pva')
                            ->where('order_id', $locked->id)
                            ->where('order_status_id', OrderStatus::OUT_OF_STOCK)
                            ->whereNull('deleted_at')
                            ->update([
                                'order_status_id' => OrderStatus::PENDING,
                                'updated_at' => $now,
                            ]);
                    }

                    if (Schema::hasTable('order_comment')) {
                        $commentActorId = $locked->assigned_to
                            ?: (function_exists('getAccountUser') ? getAccountUser()?->id : null)
                            ?: AccountUser::query()->where('account_id', $locked->account_id)->orderBy('id')->value('id');

                        if ($commentActorId) {
                            $commentRow = [
                                'order_id' => $locked->id,
                                'comment_id' => null,
                                'order_status_id' => $newStatus,
                                'account_user_id' => (int) $commentActorId,
                                'title' => $autoRequeue
                                    ? 'Stock réapprovisionné : commande replacée en attente de confirmation.'
                                    : 'Stock réapprovisionné : tous les articles sont de nouveau disponibles.',
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                            if ($hasCommentTypeColumn) {
                                $commentRow['type'] = 'auto_scoring';
                            }
                            DB::table('order_comment')->insert($commentRow);
                        }
                    }
                });

                $this->notifyRestocked($accountId, $order, $autoRequeue);
                $flaggedCount++;
            }

            return $flaggedCount;
        } catch (\Throwable $e) {
            Log::warning('BackInStockTriggerService failed: ' . $e->getMessage(), [
                'account_id' => $accountId,
                'pva_ids' => $cleanPvaIds,
                'warehouse_id' => $warehouseId,
            ]);

            return 0;
        }
    }

    /**
     * Compute account-scoped available stock for each PVA:
     * physical stock in account warehouses minus quantities reserved by open unpicked orders (statuses 1, 4, 5).
     *
     * @param  int[]  $pvaIds
     * @return array<int, float>
     */
    private function availableStockByPva(int $accountId, array $pvaIds): array
    {
        if ($pvaIds === []) {
            return [];
        }

        $physical = DB::table('warehouse_pva as wp')
            ->join('warehouses as w', 'w.id', '=', 'wp.warehouse_id')
            ->where('w.account_id', $accountId)
            ->whereNull('w.deleted_at')
            ->where('wp.statut', 1)
            ->whereIn('wp.product_variation_attribute_id', $pvaIds)
            ->groupBy('wp.product_variation_attribute_id')
            ->selectRaw('wp.product_variation_attribute_id, COALESCE(SUM(wp.quantity), 0) as qty')
            ->pluck('qty', 'product_variation_attribute_id');

        $reserved = DB::table('order_pva as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->where('o.account_id', $accountId)
            ->whereNull('o.deleted_at')
            ->whereNull('op.deleted_at')
            ->whereNull('o.pickup_id')
            ->whereNull('o.shipment_id')
            ->whereIn('o.order_status_id', [OrderStatus::PENDING, OrderStatus::CONFIRMED, OrderStatus::IN_PREPARATION])
            ->whereNotIn('op.order_status_id', [OrderStatus::ABANDONED, OrderStatus::OUT_OF_STOCK, OrderStatus::CANCELLED])
            ->whereIn('op.product_variation_attribute_id', $pvaIds)
            ->groupBy('op.product_variation_attribute_id')
            ->selectRaw('op.product_variation_attribute_id, COALESCE(SUM(op.quantity), 0) as qty')
            ->pluck('qty', 'product_variation_attribute_id');

        $result = [];
        foreach ($pvaIds as $pvaId) {
            $result[(int) $pvaId] = (float) ($physical[$pvaId] ?? 0) - (float) ($reserved[$pvaId] ?? 0);
        }

        return $result;
    }

    private function notifyRestocked(int $accountId, Order $order, bool $autoRequeue): void
    {
        try {
            $recipients = collect();
            if (!empty($order->assigned_to)) {
                $assignee = AccountUser::query()
                    ->where('id', (int) $order->assigned_to)
                    ->where('account_id', $accountId)
                    ->where('statut', 1)
                    ->first();
                if ($assignee) {
                    $recipients->push($assignee);
                }
            }

            if ($recipients->isEmpty()) {
                $recipients = OrderNotificationService::eligibleAlertRecipients($accountId, ['orders.confirm']);
            }

            if ($recipients->isEmpty()) {
                return;
            }

            $code = $order->code ?: ('#' . $order->id);
            $title = "Stock disponible : {$code}";
            $message = $autoRequeue
                ? "Les articles de la commande {$code} sont de retour en stock. Elle a été replacée en attente de confirmation."
                : "Les articles de la commande {$code} sont de retour en stock.";

            Notification::send(
                $recipients,
                new AppAlert($title, $message, "/dashboard/order/{$order->id}", 'orders', 'order')
            );
        } catch (\Throwable $e) {
            Log::warning('BackInStockTriggerService notification failed: ' . $e->getMessage(), [
                'order_id' => $order->id,
            ]);
        }
    }
}

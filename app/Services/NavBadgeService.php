<?php

namespace App\Services;

use App\Models\AccountUser;
use App\Models\Order;
use App\Models\Payment;
use App\Support\Orders\OrderListFilters;
use App\Support\Orders\OrderQueues;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class NavBadgeService
{
    public function __construct(private readonly AccessPermissionService $access) {}

    public function counts(AccountUser $actor): array
    {
        $id = (int) $actor->account_id;
        $data = [];
        if ($this->access->canAny($actor, ['orders.confirm', 'orders.view'])) {
            $scope = $this->access->scopeFor($actor, 'orders')['scope_type'];
            $data['pending_confirmation'] = $this->count($id, 'pending_confirmation', $scope, function () use ($actor, $id) {
                $orders = OrderListFilters::applyVisibility(Order::where('orders.account_id', $id), $actor);
                $options = ['account_id' => $id, 'settings' => app(OrderConfirmationSettingsService::class)->forAccount($id)];
                return OrderQueues::apply(clone $orders, 'confirmation.new', $options)->count()
                    + OrderQueues::apply(clone $orders, 'confirmation.callbacks_due', $options)->count();
            });
        }

        if ($this->access->canAny($actor, ['inventory.view'])) {
            $scope = $this->access->scopeFor($actor, 'inventory')['scope_type'];
            $warehouses = $scope === 'warehouses' ? $this->access->warehouseIdsFor($actor, 'inventory') : null;
            // Inventory has no individual owner. Never fall back to all warehouses.
            if ($scope === 'account' || $warehouses) {
                $data['low_stock_alerts'] = $this->count($id, 'low_stock_alerts', $scope,
                    fn () => $this->lowStock($id, $warehouses), 60);
                $data['in_transit_transfers'] = $this->count($id, 'in_transit_transfers', $scope,
                    fn () => DB::table('mouvements')->where('account_id', $id)->whereNull('deleted_at')
                        ->whereIn('mouvement_type_id', [1, 4])->where('transfer_status', 'in_transit')
                        ->when($warehouses, fn ($q) => $q->where(fn ($w) => $w
                            ->whereIn('from_warehouse', $warehouses)->orWhereIn('to_warehouse', $warehouses)))
                        ->count());
            }
        }

        if ($this->access->canAny($actor, ['payments.view'])) {
            $scope = $this->access->scopeFor($actor, 'payments')['scope_type'];
            if (in_array($scope, ['account', 'self', 'assigned'], true)) {
                $data['pending_payments'] = $this->count($id, 'pending_payments', $scope,
                    fn () => $this->pendingPayments($actor, $scope));
            }
        }
        return $data;
    }

    private function count(int $id, string $key, string $scope, callable $compute, int $ttl = 45): int
    {
        if ($scope !== 'account') {
            return $compute();
        }
        $cacheKey = "nav_badge:{$id}:{$key}";
        try {
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return (int) $cached;
            }
        } catch (Throwable) {
            return $compute();
        }

        $value = $compute();
        try {
            Cache::put($cacheKey, $value, $ttl);
        } catch (Throwable) {
            // Caching is optional.
        }
        return $value;
    }

    public static function forget(int $accountId, string ...$keys): void
    {
        DB::afterCommit(static function () use ($accountId, $keys) {
            foreach ($keys as $key) {
                try {
                    Cache::forget("nav_badge:{$accountId}:{$key}");
                } catch (Throwable) {
                    // Let the short TTL expire if the cache is unavailable.
                }
            }
        });
    }

    private function pendingPayments(AccountUser $actor, string $scope): int
    {
        // documents() filters the actual parent FK (payment_id) and excludes ledger events.
        // remaining_amount is computed by PaymentLedgerService, not a stored column.
        return Payment::documents()
            ->whereIn('statut', [PaymentLedgerService::STATUS_APPROVED, PaymentLedgerService::STATUS_PARTIAL])
            ->whereIn('account_user_id', fn ($q) => $q->select('id')->from('account_user')
                ->where('account_id', $actor->account_id)->where('statut', 1)
                ->when($scope !== 'account', fn ($q) => $q->where('id', $actor->id)))
            ->whereRaw("ROUND(COALESCE((SELECT SUM(l.commission) FROM paymentables l
                    WHERE l.payment_id = payments.id), 0), 2)
                > ROUND(COALESCE((SELECT SUM(c.settlement_amount) FROM payments c
                    WHERE c.payment_id = payments.id AND c.deleted_at IS NULL AND c.statut != 0
                    AND (c.payment_type = 'settlement' OR (c.payment_type = 'audit' AND c.event_type = 'reversed'))), 0)
                + COALESCE((SELECT SUM(CASE WHEN t.direction = 'in' THEN -t.amount ELSE t.amount END)
                    FROM transactions t WHERE t.transaction_type = ? AND t.transaction_id = payments.id
                    AND t.statut = 1 AND t.deleted_at IS NULL
                    AND (t.category IS NULL OR t.category != 'legacy_duplicate')), 0), 2)", [Payment::class])
            ->count();
    }

    private function lowStock(int $id, ?array $warehouses): int
    {
        $default = app(InventorySettingsService::class)->forAccount($id)['default_low_stock_threshold'];
        // Aggregate independently so multiple reservations never multiply warehouse balances.
        $stock = DB::table('warehouse_pva as wp')->join('warehouses as w', 'w.id', 'wp.warehouse_id')
            ->where('w.account_id', $id)->whereNull('w.deleted_at')->where('wp.statut', 1)
            ->whereRaw('COALESCE(w.warehouse_nature_id, 1) != 2')
            ->when($warehouses, fn ($q) => $q->whereIn('w.id', $warehouses))
            ->groupBy('wp.product_variation_attribute_id')
            ->selectRaw('wp.product_variation_attribute_id as pva_id, SUM(wp.quantity) as qty');

        $reserved = DB::table('order_pva as op')->join('orders as o', 'o.id', 'op.order_id')
            ->where('o.account_id', $id)->whereNull('o.deleted_at')->whereNull('op.deleted_at')
            ->whereRaw("COALESCE(o.type, 'sale') != 'return'")
            ->whereNull('o.pickup_id')->whereNull('o.shipment_id')->whereIn('o.order_status_id', [4, 5])
            ->where(fn ($q) => $q->whereNull('op.order_status_id')->orWhereNotIn('op.order_status_id', [2, 3, 8]))
            ->when($warehouses, fn ($q) => $q->whereIn('o.warehouse_id', $warehouses))
            ->groupBy('op.product_variation_attribute_id')
            ->selectRaw('op.product_variation_attribute_id as pva_id, SUM(op.quantity) as qty');

        return DB::table('product_variation_attribute as v')->join('products as p', 'p.id', 'v.product_id')
            ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $id))
            ->whereNull('p.deleted_at')->whereNull('v.deleted_at')->where('p.statut', 1)->where('v.statut', 1)
            ->leftJoinSub($stock, 's', 's.pva_id', 'v.id')->leftJoinSub($reserved, 'r', 'r.pva_id', 'v.id')
            ->whereRaw('COALESCE(s.qty, 0) - CASE WHEN r.qty > 0 THEN r.qty ELSE 0 END
                <= COALESCE(NULLIF(v.low_stock_threshold, 0), NULLIF(p.low_stock_threshold, 0), ?)', [$default])
            ->count();
    }
}

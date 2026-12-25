<?php

namespace Tests\Feature;

use App\Models\AccountUser;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderConfirmationSetting;
use App\Models\OrderPva;
use App\Models\Shipment;
use App\Models\Supplier;
use App\Models\SupplierOrderPva;
use App\Models\SupplierReceipt;
use App\Models\User;
use App\Models\WarehousePva;
use App\Notifications\AppAlert;
use App\Services\BackInStockTriggerService;
use App\Services\CatalogStockService;
use App\Services\StockMovementService;
use App\Services\SupplierProcurementService;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * S-CW-8 Confirmation rules, priority_mode, attempt exhaustion, risk_review queue,
 * and back-in-stock trigger via SupplierProcurementService, StockMovementService, and CatalogStockService.
 */
class ConfirmationRulesAndRestockTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';

    private User $user;
    private int $accountId;
    private int $agentId;
    private int $warehouseId;
    private int $brandSourceId;
    private int $cityId;
    private int $pvaId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';

        $user = User::where('email', self::EMAIL)->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }
        $this->user = $user;
        $this->accountId = (int) $accountUser->account_id;
        $this->agentId = (int) $accountUser->id;

        $warehouse = DB::table('warehouses')->where('account_id', $this->accountId)->whereNull('deleted_at')->value('id');
        $brandSource = DB::table('brand_source as bs')
            ->join('sources as s', 's.id', '=', 'bs.source_id')
            ->where('bs.account_id', $this->accountId)
            ->value('bs.id');
        $city = DB::table('cities')->whereNull('deleted_at')->value('id');
        $pva = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->where('au.account_id', $this->accountId)
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->select('pva.id', 'pva.product_id')
            ->first();

        if (! $warehouse || ! $brandSource || ! $city || ! $pva) {
            $this->markTestSkipped('Reference account needs warehouse, brand_source, city, and product variation.');
        }

        $this->warehouseId = (int) $warehouse;
        $this->brandSourceId = (int) $brandSource;
        $this->cityId = (int) $city;
        $this->pvaId = (int) $pva->id;
        $this->productId = (int) $pva->product_id;

        Passport::actingAs($user, [], 'api');
    }

    /** Flush in-memory Laravel DB::afterCommit callbacks while keeping the DatabaseTransactions rollback active. */
    private function flushAfterCommitCallbacks(): void
    {
        if (app()->bound('db.transactions')) {
            app('db.transactions')->commit(DB::getDefaultConnection(), 1, 0);
        }
    }

    private function createOrder(array $overrides = [], float $price = 200.0, int $qty = 1, ?int $pvaId = null): Order
    {
        $customerId = $overrides['customer_id'] ?? Customer::create([
            'account_id' => $this->accountId,
            'name' => 'Conf Test ' . uniqid(),
            'customer_type_id' => 1,
            'is_blacklisted' => false,
        ])->id;

        $order = Order::create(array_merge([
            'code' => 'TST-' . strtoupper(substr(uniqid(), -7)),
            'account_id' => $this->accountId,
            'customer_id' => $customerId,
            'warehouse_id' => $this->warehouseId,
            'brand_source_id' => $this->brandSourceId,
            'city_id' => $this->cityId,
            'payment_type_id' => 1,
            'payment_method_id' => 1,
            'order_status_id' => OrderStatus::PENDING,
            'type' => 'sale',
            'discount' => 0,
            'carrier_price' => 30,
        ], $overrides));

        OrderPva::create([
            'order_id' => $order->id,
            'product_variation_attribute_id' => $pvaId ?? $this->pvaId,
            'quantity' => $qty,
            'price' => $price,
            'realprice' => $price,
            'order_status_id' => (int) $order->order_status_id,
            'account_user_id' => $this->agentId,
        ]);

        return $order;
    }

    private function noAnswerReasonId(): int
    {
        $ids = config('orders.no_answer_comments', []);
        $id = DB::table('comments as c')
            ->join('comments as p', 'p.id', '=', 'c.comment_id')
            ->where('p.current_statut', OrderStatus::PENDING)
            ->where('c.statut', 1)
            ->whereNull('c.deleted_at')
            ->whereIn('c.id', $ids)
            ->value('c.id');

        if (! $id) {
            $this->markTestSkipped('No active "no answer" reason available in comments table.');
        }

        return (int) $id;
    }

    public function test_confirmation_settings_crud_and_validation(): void
    {
        // Defaults when no row exists
        OrderConfirmationSetting::where('account_id', $this->accountId)->delete();

        $defaults = $this->getJson('/api/orders/confirmation-settings')
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->json('data');

        $this->assertSame(4, $defaults['max_no_answer_attempts']);
        $this->assertSame(2, $defaults['retry_cooldown_hours']);
        $this->assertSame('callbacks_first', $defaults['priority_mode']);
        $this->assertSame('auto_archive', $defaults['exhausted_action']);
        $this->assertSame(50, $defaults['risk_return_rate_threshold']);
        $this->assertTrue($defaults['auto_requeue_restocked']);

        // Validation rejects out-of-range values
        $this->putJson('/api/orders/confirmation-settings', [
            'max_no_answer_attempts' => 99,
            'priority_mode' => 'invalid_mode',
        ])->assertStatus(422);

        // Save all 8 fields
        $payload = [
            'max_no_answer_attempts' => 3,
            'retry_cooldown_hours' => 0,
            'abandoned_recent_days' => 14,
            'claim_minutes' => 15,
            'priority_mode' => 'highest_value_first',
            'exhausted_action' => 'whatsapp_nudge',
            'risk_return_rate_threshold' => 40,
            'auto_requeue_restocked' => false,
        ];

        $this->putJson('/api/orders/confirmation-settings', $payload)
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data', $payload);

        // Persisted on subsequent GET
        $this->getJson('/api/orders/confirmation-settings')
            ->assertOk()
            ->assertJsonPath('data', $payload);
    }

    public function test_focus_mode_priority_mode_ordering_and_restocked_first(): void
    {
        // Park all existing open orders of this account behind another agent so only our test orders are eligible
        $colleague = DB::table('account_user')->where('account_id', $this->accountId)->where('id', '!=', $this->agentId)->value('id')
            ?? ($this->agentId + 999999);
        DB::table('orders')
            ->where('account_id', $this->accountId)
            ->whereIn('order_status_id', [OrderStatus::PENDING, OrderStatus::ABANDONED, OrderStatus::OUT_OF_STOCK])
            ->update(['assigned_to' => $colleague]);

        $lowOld = $this->createOrder(['created_at' => now()->subHours(5)], price: 100.0);
        $highMid = $this->createOrder(['created_at' => now()->subHours(3)], price: 1500.0);
        $midNew = $this->createOrder(['created_at' => now()->subHours(1)], price: 400.0);

        // 1. highest_value_first -> picks $highMid first
        $this->putJson('/api/orders/confirmation-settings', ['priority_mode' => 'highest_value_first'])->assertOk();
        $next = $this->postJson('/api/orders/queue/next')->assertOk()->json('data');
        $this->assertSame($highMid->id, $next['id']);
        $this->postJson("/api/orders/{$highMid->id}/release")->assertOk();

        // 2. oldest_first -> picks $lowOld first
        $this->putJson('/api/orders/confirmation-settings', ['priority_mode' => 'oldest_first'])->assertOk();
        $next = $this->postJson('/api/orders/queue/next')->assertOk()->json('data');
        $this->assertSame($lowOld->id, $next['id']);
        $this->postJson("/api/orders/{$lowOld->id}/release")->assertOk();

        // 3. newest_first -> picks $midNew first
        $this->putJson('/api/orders/confirmation-settings', ['priority_mode' => 'newest_first'])->assertOk();
        $next = $this->postJson('/api/orders/queue/next')->assertOk()->json('data');
        $this->assertSame($midNew->id, $next['id']);
        $this->postJson("/api/orders/{$midNew->id}/release")->assertOk();

        // 4. Restocked order beats even highest_value_first
        DB::table('orders')->where('id', $lowOld->id)->update(['restocked_at' => now()->subMinutes(5)]);
        $this->putJson('/api/orders/confirmation-settings', ['priority_mode' => 'highest_value_first'])->assertOk();
        $next = $this->postJson('/api/orders/queue/next')->assertOk()->json('data');
        $this->assertSame($lowOld->id, $next['id']);
    }

    public function test_max_no_answer_attempts_auto_archive_and_whatsapp_nudge(): void
    {
        $noAnswerId = $this->noAnswerReasonId();

        // Configure cap = 2 attempts, auto_archive, cooldown = 0
        $this->putJson('/api/orders/confirmation-settings', [
            'max_no_answer_attempts' => 2,
            'retry_cooldown_hours' => 0,
            'exhausted_action' => 'auto_archive',
        ])->assertOk();

        $order = $this->createOrder();

        // Attempt 1 -> NOT exhausted yet, visible in confirmation.no_answer
        $this->putJson("/api/orders/{$order->id}", [
            ['id' => $order->id, 'comment' => ['id' => $noAnswerId]],
        ])->assertOk();

        $order->refresh();
        $this->assertNull($order->exhausted_at);
        $list1 = $this->getJson('/api/orders?' . http_build_query([
            'queue' => 'confirmation.no_answer',
            'search' => $order->code,
        ]))->assertOk()->json('data');
        $this->assertCount(1, $list1);
        $this->assertTrue((bool) $list1[0]['is_final_attempt']);

        // Attempt 2 -> reaches cap=2 -> exhausted_at stamped -> auto_archive hides it from confirmation.no_answer
        $this->putJson("/api/orders/{$order->id}", [
            ['id' => $order->id, 'comment' => ['id' => $noAnswerId]],
        ])->assertOk();

        $order->refresh();
        $this->assertNotNull($order->exhausted_at);

        $list2 = $this->getJson('/api/orders?' . http_build_query([
            'queue' => 'confirmation.no_answer',
            'search' => $order->code,
        ]))->assertOk()->json('data');
        $this->assertCount(0, $list2);

        // Switch exhausted_action to whatsapp_nudge -> stays visible in confirmation.no_answer with exhausted_action=whatsapp_nudge
        $this->putJson('/api/orders/confirmation-settings', [
            'exhausted_action' => 'whatsapp_nudge',
        ])->assertOk();

        $list3 = $this->getJson('/api/orders?' . http_build_query([
            'queue' => 'confirmation.no_answer',
            'search' => $order->code,
        ]))->assertOk()->json('data');
        $this->assertCount(1, $list3);
        $this->assertNotNull($list3[0]['exhausted_at']);
        $this->assertSame('whatsapp_nudge', $list3[0]['exhausted_action']);

        // Exhausted order is excluded from Focus Mode even under whatsapp_nudge
        $colleague = DB::table('account_user')->where('account_id', $this->accountId)->where('id', '!=', $this->agentId)->value('id')
            ?? ($this->agentId + 999999);
        DB::table('orders')
            ->where('account_id', $this->accountId)
            ->where('id', '!=', $order->id)
            ->whereIn('order_status_id', [OrderStatus::PENDING, OrderStatus::ABANDONED, OrderStatus::OUT_OF_STOCK])
            ->update(['assigned_to' => $colleague]);

        $this->postJson('/api/orders/queue/next')->assertOk()->assertJsonPath('data', null);
    }

    public function test_risk_review_queue_routing_and_focus_mode_exclusion(): void
    {
        $this->putJson('/api/orders/confirmation-settings', [
            'risk_return_rate_threshold' => 50,
        ])->assertOk();

        // Park existing orders
        $colleague = DB::table('account_user')->where('account_id', $this->accountId)->where('id', '!=', $this->agentId)->value('id')
            ?? ($this->agentId + 999999);
        DB::table('orders')
            ->where('account_id', $this->accountId)
            ->whereIn('order_status_id', [OrderStatus::PENDING, OrderStatus::ABANDONED, OrderStatus::OUT_OF_STOCK])
            ->update(['assigned_to' => $colleague]);

        // 1. Blacklisted customer order
        $blacklistedCustomer = Customer::create([
            'account_id' => $this->accountId,
            'name' => 'Blacklisted Risk',
            'customer_type_id' => 1,
            'is_blacklisted' => true,
        ]);
        $blacklistedOrder = $this->createOrder(['customer_id' => $blacklistedCustomer->id]);

        // 2. High return-rate customer (2 returned out of 2 resolved -> 100% >= 50%)
        $highReturnCustomer = Customer::create([
            'account_id' => $this->accountId,
            'name' => 'High Return Risk',
            'customer_type_id' => 1,
            'is_blacklisted' => false,
        ]);
        $this->createOrder(['customer_id' => $highReturnCustomer->id, 'order_status_id' => OrderStatus::RETURNED]);
        $this->createOrder(['customer_id' => $highReturnCustomer->id, 'order_status_id' => OrderStatus::RETURNED]);
        $highReturnOrder = $this->createOrder(['customer_id' => $highReturnCustomer->id]);

        // 3. Clean customer order
        $cleanOrder = $this->createOrder();

        // Risk orders appear in confirmation.risk_review and NOT in confirmation.new
        $inQueue = function (string $queue, Order $order): bool {
            $rows = $this->getJson('/api/orders?' . http_build_query([
                'queue' => $queue,
                'search' => $order->code,
                'pagination' => ['per_page' => 50, 'current_page' => 0],
            ]))->assertOk()->json('data');

            return collect($rows)->contains(fn ($r) => (int) ($r['id'] ?? 0) === $order->id);
        };

        $this->assertTrue($inQueue('confirmation.risk_review', $blacklistedOrder));
        $this->assertTrue($inQueue('confirmation.risk_review', $highReturnOrder));
        $this->assertFalse($inQueue('confirmation.risk_review', $cleanOrder));

        $this->assertTrue($inQueue('confirmation.new', $cleanOrder));
        $this->assertFalse($inQueue('confirmation.new', $blacklistedOrder));
        $this->assertFalse($inQueue('confirmation.new', $highReturnOrder));

        // Queue counts include risk_review and match filtered total
        $counts = $this->getJson('/api/orders/queues/counts?workspace=confirmation')->assertOk()->json('data.counts');
        $this->assertArrayHasKey('risk_review', $counts);
        $this->assertGreaterThanOrEqual(2, $counts['risk_review']);

        // Focus Mode hands out ONLY the clean order and skips both risk orders
        $first = $this->postJson('/api/orders/queue/next')->assertOk()->json('data');
        $this->assertSame($cleanOrder->id, $first['id']);

        $second = $this->postJson('/api/orders/queue/next')->assertOk()->json('data');
        $this->assertNull($second);
    }

    /**
     * Prepare an isolated PVA with 0 stock across all account warehouses and an OUT_OF_STOCK order for it.
     *
     * @return array{order: Order, warehouse_pva: WarehousePva, target_warehouse_id: int}
     */
    private function setupOutOfStockOrderForRestock(int $targetWarehouseId): array
    {
        // Zero out any existing physical stock and open reservations for this PVA in this account
        $accountWarehouseIds = DB::table('warehouses')->where('account_id', $this->accountId)->pluck('id')->all();
        DB::table('warehouse_pva')
            ->whereIn('warehouse_id', $accountWarehouseIds)
            ->where('product_variation_attribute_id', $this->pvaId)
            ->update(['quantity' => 0]);

        DB::table('order_pva as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->where('o.account_id', $this->accountId)
            ->where('op.product_variation_attribute_id', $this->pvaId)
            ->whereNull('o.pickup_id')
            ->whereNull('o.shipment_id')
            ->whereIn('o.order_status_id', [OrderStatus::PENDING, OrderStatus::CONFIRMED, OrderStatus::IN_PREPARATION])
            ->update(['op.order_status_id' => OrderStatus::CANCELLED]);

        $whPva = WarehousePva::firstOrCreate(
            [
                'warehouse_id' => $targetWarehouseId,
                'product_variation_attribute_id' => $this->pvaId,
            ],
            ['quantity' => 0, 'statut' => 1]
        );
        $whPva->update(['quantity' => 0, 'statut' => 1]);

        $order = $this->createOrder([
            'order_status_id' => OrderStatus::OUT_OF_STOCK,
            'assigned_to' => $this->agentId,
            'callback_at' => null,
            'restocked_at' => null,
        ]);

        return ['order' => $order, 'warehouse_pva' => $whPva, 'target_warehouse_id' => $targetWarehouseId];
    }

    public function test_back_in_stock_trigger_via_catalog_stock_service_adjust(): void
    {
        Notification::fake();

        $this->putJson('/api/orders/confirmation-settings', [
            'auto_requeue_restocked' => true,
        ])->assertOk();

        if (! DB::table('default_codes')->where('controller', 'Mouvement')->exists()) {
            DB::table('default_codes')->insert([
                'name' => 'Mouvement',
                'controller' => 'Mouvement',
                'prefix' => 'MVT-',
                'counter' => 0,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $setup = $this->setupOutOfStockOrderForRestock($this->warehouseId);
        $order = $setup['order'];
        $whPva = $setup['warehouse_pva'];

        app(CatalogStockService::class)->adjust(
            accountId: $this->accountId,
            warehousePvaId: (int) $whPva->id,
            newQuantity: 10,
            reason: 'Manual restock count',
            accountUserId: $this->agentId,
        );

        // Execute DB::afterCommit hooks registered by CatalogStockService::adjust
        $this->flushAfterCommitCallbacks();

        $order->refresh();
        $this->assertNotNull($order->restocked_at);
        $this->assertSame(OrderStatus::PENDING, (int) $order->order_status_id);

        $this->assertDatabaseHas('order_comment', [
            'order_id' => $order->id,
            'order_status_id' => OrderStatus::PENDING,
        ]);

        $assignee = AccountUser::findOrFail($this->agentId);
        Notification::assertSentTo($assignee, AppAlert::class);
    }

    public function test_back_in_stock_trigger_via_supplier_procurement_service(): void
    {
        Notification::fake();

        $this->putJson('/api/orders/confirmation-settings', [
            'auto_requeue_restocked' => true,
        ])->assertOk();

        $procurement = app(SupplierProcurementService::class);
        $targetWarehouseId = $procurement->resolveTargetStockWarehouseId($this->warehouseId, $this->accountId);
        $setup = $this->setupOutOfStockOrderForRestock($targetWarehouseId);
        $order = $setup['order'];

        $supplierId = Supplier::where('account_id', $this->accountId)->value('id')
            ?? Supplier::create(['account_id' => $this->accountId, 'title' => 'Restock Supplier', 'statut' => 1])->id;

        $receipt = SupplierReceipt::create([
            'code' => 'SR' . strtoupper(substr(uniqid(), -6)),
            'supplier_id' => $supplierId,
            'warehouse_id' => $this->warehouseId,
            'account_user_id' => $this->agentId,
            'statut' => SupplierReceipt::STATUS_VALIDATED,
        ]);

        SupplierOrderPva::create([
            'supplier_order_id' => null,
            'supplier_receipt_id' => $receipt->id,
            'product_variation_attribute_id' => $this->pvaId,
            'quantity' => 5,
            'received_quantity' => 0,
            'cancelled_quantity' => 0,
            'hors_commande_quantity' => 0,
            'price' => 80,
            'account_user_id' => $this->agentId,
            'sop_type_id' => 1,
            'statut' => 2,
        ]);

        $procurement->syncStockForReceipt($receipt, $this->accountId, $this->agentId);
        $this->flushAfterCommitCallbacks();

        $order->refresh();
        $this->assertNotNull($order->restocked_at);
        $this->assertSame(OrderStatus::PENDING, (int) $order->order_status_id);

        $assignee = AccountUser::findOrFail($this->agentId);
        Notification::assertSentTo($assignee, AppAlert::class);
    }

    public function test_back_in_stock_trigger_via_stock_movement_service_return_shipment(): void
    {
        Notification::fake();

        // Also verify auto_requeue_restocked = false keeps OUT_OF_STOCK while stamping restocked_at & alerting
        $this->putJson('/api/orders/confirmation-settings', [
            'auto_requeue_restocked' => false,
        ])->assertOk();

        $movementService = app(StockMovementService::class);
        $targetWarehouseId = $movementService->resolveOperationalWarehouseId($this->warehouseId, $this->accountId);
        $setup = $this->setupOutOfStockOrderForRestock($targetWarehouseId);
        $waitingOrder = $setup['order'];

        // Create a returned order attached to a return shipment child
        $shipment = Shipment::create([
            'code' => 'SHP-RET-' . uniqid(),
            'account_user_id' => $this->agentId,
            'statut' => 1,
        ]);

        $returnedOrder = $this->createOrder([
            'order_status_id' => OrderStatus::RETURNED,
            'shipment_id' => $shipment->id,
        ], price: 200.0, qty: 3);
        $this->assertNotNull($returnedOrder->id);

        $movementService->syncReturnShipmentMovement($shipment, $this->warehouseId);
        $this->flushAfterCommitCallbacks();

        $waitingOrder->refresh();
        $this->assertNotNull($waitingOrder->restocked_at);
        $this->assertSame(OrderStatus::OUT_OF_STOCK, (int) $waitingOrder->order_status_id);

        $assignee = AccountUser::findOrFail($this->agentId);
        Notification::assertSentTo($assignee, AppAlert::class);
    }
}

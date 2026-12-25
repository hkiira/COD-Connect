<?php

namespace Tests\Feature;

use App\Jobs\ProcessWooCommerceWebhookJob;
use App\Models\AccountUser;
use App\Models\Order;
use App\Models\User;
use App\Models\WooCommerce\OrderLink;
use App\Models\WooCommerce\Store;
use App\Notifications\AppAlert;
use App\Services\Notifications\OrderNotificationService;
use App\Services\WooCommerce\SyncAlerts;
use App\Support\Orders\OrderPayment;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WooCommerceWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';
    private const BASE = 'https://shop.example.test/wp-json/wc/v3';
    private const CONSUMER_SECRET = 'cs_test_secret_123';
    private const WEBHOOK_SECRET = 'whsec_strict_hmac_456';

    private int $accountId;
    private int $storeId;
    private Store $store;
    private int $pvaId;
    private int $productId;
    private int $cityId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost', 'cache.default' => 'array']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';

        $user = User::where('email', self::EMAIL)->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }
        $this->accountId = (int) $accountUser->account_id;

        $pva = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->where('au.account_id', $this->accountId)
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->select('pva.id', 'pva.product_id', 'pva.variation_attribute_id')
            ->first();

        $brandSource = DB::table('brand_source')->where('account_id', $this->accountId)->value('id');
        $city = DB::table('cities')->value('id');
        if (! $pva || ! $brandSource || ! $city) {
            $this->markTestSkipped('The account needs a product with attributes, a brand source and a city.');
        }

        $this->pvaId = (int) $pva->id;
        $this->productId = (int) $pva->product_id;
        $this->cityId = (int) $city;

        $this->store = Store::create([
            'account_id' => $this->accountId,
            'name' => 'Webhook Test Store',
            'base_url' => self::BASE,
            'consumer_key' => 'ck_test',
            'consumer_secret' => self::CONSUMER_SECRET,
            'webhook_secret' => self::WEBHOOK_SECRET,
            'is_active' => true,
            'block_partial_item_imports' => true,
            'default_brand_source_id' => $brandSource,
            'wc_status_after_import' => 'completed',
        ]);
        $this->storeId = (int) $this->store->id;
    }

    private function sign(string $rawBody, string $secret = self::WEBHOOK_SECRET): string
    {
        return base64_encode(hash_hmac('sha256', $rawBody, $secret, true));
    }

    private function postSignedWebhook(array $payload, string $topic = 'order.created', ?string $secret = self::WEBHOOK_SECRET, string $query = '')
    {
        $rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
        ];
        if ($secret !== null) {
            $headers['HTTP_X_WC_WEBHOOK_SIGNATURE'] = $this->sign($rawBody, $secret);
        }

        return $this->call(
            'POST',
            "/api/wc/stores/{$this->storeId}/webhook{$query}",
            [],
            [],
            [],
            $headers,
            $rawBody
        );
    }

    private function wcOrder(int $id, ?array $items = null, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'status' => 'processing',
            'total' => '350',
            'discount_total' => '0',
            'currency' => 'MAD',
            'date_created' => '2026-10-11T12:00:00',
            'shipping_total' => '30',
            'payment_method' => 'cod',
            'payment_method_title' => 'Cash on delivery',
            'customer_note' => 'Livraison rapide svp',
            'billing' => [
                'first_name' => 'Mohamed',
                'last_name' => 'Amine',
                'phone' => '061234' . str_pad((string) ($id % 10000), 4, '0', STR_PAD_LEFT),
                'address_1' => 'Bd Zerktouni',
                'city' => (string) $this->cityId,
            ],
            'line_items' => $items ?? [
                ['id' => 1, 'product_id' => 500, 'variation_id' => 501, 'name' => 'Chaussure', 'sku' => 'CH-01', 'quantity' => 1, 'price' => '320'],
            ],
        ], $overrides);
    }

    private function linkDefaultVariation(): void
    {
        DB::table('woocommerce_variation_links')->insert([
            'account_id' => $this->accountId,
            'store_id' => $this->storeId,
            'wc_product_id' => 500,
            'wc_variation_id' => 501,
            'product_variation_attribute_id' => $this->pvaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_rejects_missing_invalid_or_query_body_secret(): void
    {
        // Missing X-WC-Webhook-Signature -> 401
        $this->postJson("/api/wc/stores/{$this->storeId}/webhook", ['id' => 101])
            ->assertStatus(401);

        // Legacy X-WC-Secret header alone is rejected on handle() -> 401
        $this->postJson("/api/wc/stores/{$this->storeId}/webhook", ['id' => 101], ['X-WC-Secret' => self::WEBHOOK_SECRET])
            ->assertStatus(401);

        // Invalid HMAC signature -> 403
        $this->postSignedWebhook(['id' => 101], 'order.created', 'wrong_secret')
            ->assertStatus(403);

        // Query parameter ?secret= is strictly rejected -> 403 even with valid signature
        $this->postSignedWebhook(['id' => 101], 'order.created', self::WEBHOOK_SECRET, '?secret=' . self::WEBHOOK_SECRET)
            ->assertStatus(403);

        // Body parameter {"secret": "..."} is strictly rejected -> 403 even with valid signature
        $this->postSignedWebhook(['id' => 101, 'secret' => self::WEBHOOK_SECRET])
            ->assertStatus(403);
    }

    public function test_valid_hmac_dispatches_queued_job_and_returns_202(): void
    {
        Queue::fake();

        $payload = $this->wcOrder(7702);
        $response = $this->postSignedWebhook($payload, 'order.created');

        $response->assertStatus(202)
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('topic', 'order.created')
            ->assertJsonPath('wc_order_id', 7702);

        Queue::assertPushedOn('woocommerce', ProcessWooCommerceWebhookJob::class, function (ProcessWooCommerceWebhookJob $job) {
            return $job->storeId === $this->storeId
                && $job->wcOrderId === 7702
                && $job->topic === 'order.created';
        });
    }

    public function test_ping_probe_acknowledges_with_200_without_dispatching_job(): void
    {
        Queue::fake();

        $this->postSignedWebhook(['webhook_id' => 42], 'action.woocommerce_webhook_ping')
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('store.id', $this->storeId);

        $this->postSignedWebhook(['test' => true], 'order.created')
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('store.id', $this->storeId);

        Queue::assertNothingPushed();
    }

    public function test_job_imports_matched_order_idempotently_under_cache_lock(): void
    {
        $this->linkDefaultVariation();

        $wcOrder = $this->wcOrder(7703);
        Http::fake([
            self::BASE . '/orders/7703' => Http::sequence()
                ->push($wcOrder)
                ->push(['id' => 7703, 'status' => 'completed'])
                ->push($wcOrder),
        ]);

        $job = new ProcessWooCommerceWebhookJob(
            storeId: $this->storeId,
            wcOrderId: 7703,
            topic: 'order.created',
            payload: $wcOrder,
        );

        $alerts = app(SyncAlerts::class);
        $job->handle($alerts);

        $this->assertDatabaseHas('woocommerce_order_links', [
            'store_id' => $this->storeId,
            'wc_order_id' => 7703,
        ]);

        // Re-running the same webhook job is idempotent (no duplicate order or link)
        $job->handle($alerts);

        $this->assertSame(
            1,
            OrderLink::where('store_id', $this->storeId)->where('wc_order_id', 7703)->count()
        );

        // Lock was released cleanly after execution
        $lock = Cache::lock("wc_webhook:{$this->storeId}:7703", 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_job_does_not_import_when_product_is_unmatched(): void
    {
        $unmatchedOrder = $this->wcOrder(7701, [
            ['id' => 1, 'product_id' => 9999, 'variation_id' => 9999, 'name' => 'Unlinked Item', 'sku' => '', 'quantity' => 1, 'price' => '100'],
        ]);

        Http::fake([
            self::BASE . '/orders/7701' => Http::response($unmatchedOrder),
        ]);

        (new ProcessWooCommerceWebhookJob(
            storeId: $this->storeId,
            wcOrderId: 7701,
            topic: 'order.created',
            payload: $unmatchedOrder,
        ))->handle(app(SyncAlerts::class));

        $this->assertDatabaseMissing('woocommerce_order_links', [
            'store_id' => $this->storeId,
            'wc_order_id' => 7701,
        ]);

        $this->assertDatabaseHas('woocommerce_sync_logs', [
            'store_id' => $this->storeId,
            'wc_id' => 7701,
            'status' => 'failed',
        ]);
    }

    public function test_order_cancelled_cancels_unshipped_order_and_blocks_confirmed_order(): void
    {
        $this->linkDefaultVariation();

        $pendingWc = $this->wcOrder(7710);
        $confirmedWc = $this->wcOrder(7711);

        Http::fake([
            self::BASE . '/orders/7710' => Http::sequence()
                ->push($pendingWc)
                ->push(['id' => 7710, 'status' => 'completed']),
            self::BASE . '/orders/7711' => Http::sequence()
                ->push($confirmedWc)
                ->push(['id' => 7711, 'status' => 'completed']),
        ]);

        $alerts = app(SyncAlerts::class);

        // Import both orders
        (new ProcessWooCommerceWebhookJob($this->storeId, 7710, 'order.created', $pendingWc))->handle($alerts);
        (new ProcessWooCommerceWebhookJob($this->storeId, 7711, 'order.created', $confirmedWc))->handle($alerts);

        $pendingOrderId = (int) OrderLink::where('store_id', $this->storeId)->where('wc_order_id', 7710)->value('order_id');
        $confirmedOrderId = (int) OrderLink::where('store_id', $this->storeId)->where('wc_order_id', 7711)->value('order_id');

        // Move second order to CONFIRMED (already processed)
        Order::withoutGlobalScopes()->whereKey($confirmedOrderId)->update(['order_status_id' => OrderStatus::CONFIRMED]);

        Notification::fake();

        // Cancel pending order -> auto-cancelled + OrderComment created
        $pendingCancelledPayload = $this->wcOrder(7710, null, ['status' => 'cancelled']);
        (new ProcessWooCommerceWebhookJob($this->storeId, 7710, 'order.cancelled', $pendingCancelledPayload))->handle($alerts);

        $this->assertSame(
            OrderStatus::CANCELLED,
            (int) Order::withoutGlobalScopes()->whereKey($pendingOrderId)->value('order_status_id')
        );
        $this->assertDatabaseHas('order_comment', [
            'order_id' => $pendingOrderId,
            'order_status_id' => OrderStatus::CANCELLED,
        ]);

        // Cancel confirmed order -> NOT auto-cancelled, skipped log + AppAlert sent
        $confirmedCancelledPayload = $this->wcOrder(7711, null, ['status' => 'cancelled']);
        (new ProcessWooCommerceWebhookJob($this->storeId, 7711, 'order.cancelled', $confirmedCancelledPayload))->handle($alerts);

        $this->assertSame(
            OrderStatus::CONFIRMED,
            (int) Order::withoutGlobalScopes()->whereKey($confirmedOrderId)->value('order_status_id')
        );
        $this->assertDatabaseHas('woocommerce_sync_logs', [
            'store_id' => $this->storeId,
            'wc_id' => 7711,
            'status' => 'skipped',
        ]);

        $eligible = OrderNotificationService::eligibleAlertRecipients($this->accountId, ['integrations.manage']);
        if ($eligible->isNotEmpty()) {
            Notification::assertSentTo($eligible->first(), AppAlert::class);
        }
    }

    public function test_order_updated_refreshes_unclaimed_pending_order_and_protects_claimed_order(): void
    {
        $this->linkDefaultVariation();

        $wcOrder = $this->wcOrder(7720);
        Http::fake([
            self::BASE . '/orders/7720' => Http::sequence()
                ->push($wcOrder)
                ->push(['id' => 7720, 'status' => 'completed']),
        ]);

        $alerts = app(SyncAlerts::class);
        (new ProcessWooCommerceWebhookJob($this->storeId, 7720, 'order.created', $wcOrder))->handle($alerts);

        $orderId = (int) OrderLink::where('store_id', $this->storeId)->where('wc_order_id', 7720)->value('order_id');

        // Unclaimed pending order gets updated note, discount, and prepaid payment mapping
        $updatedPayload = $this->wcOrder(7720, null, [
            'customer_note' => 'Updated note from WC',
            'discount_total' => '25.50',
            'payment_method' => 'stripe',
            'payment_method_title' => 'Credit Card (Stripe)',
        ]);
        (new ProcessWooCommerceWebhookJob($this->storeId, 7720, 'order.updated', $updatedPayload))->handle($alerts);

        $order = Order::withoutGlobalScopes()->findOrFail($orderId);
        $this->assertSame('Updated note from WC', $order->note);
        $this->assertEquals(25.50, (float) $order->discount);
        $this->assertSame(OrderPayment::TYPE_PREPAID, (int) $order->payment_type_id);
        $this->assertSame(OrderPayment::METHOD_CARD, (int) $order->payment_method_id);

        // Claim the order — subsequent order.updated must NOT overwrite local fields
        $agentId = (int) AccountUser::where('account_id', $this->accountId)->value('id');
        DB::table('orders')->where('id', $orderId)->update([
            'claimed_by' => $agentId,
            'claimed_until' => now()->addMinutes(10),
        ]);

        $secondUpdate = $this->wcOrder(7720, null, [
            'customer_note' => 'Should not overwrite',
            'discount_total' => '99.00',
        ]);
        (new ProcessWooCommerceWebhookJob($this->storeId, 7720, 'order.updated', $secondUpdate))->handle($alerts);

        $order->refresh();
        $this->assertSame('Updated note from WC', $order->note);
        $this->assertEquals(25.50, (float) $order->discount);
    }

    public function test_discover_stores_enforces_header_only_auth_and_rejects_query_body_secret(): void
    {
        $this->postJson('/api/wc/stores/discover')
            ->assertStatus(401);

        $this->postJson('/api/wc/stores/discover?secret=' . self::WEBHOOK_SECRET, ['site_url' => 'https://shop.example.test'])
            ->assertStatus(403);

        $this->postJson('/api/wc/stores/discover', ['secret' => self::WEBHOOK_SECRET, 'site_url' => 'https://shop.example.test'])
            ->assertStatus(403);

        // Valid X-WC-Secret header
        $this->postJson(
            '/api/wc/stores/discover',
            ['site_url' => 'https://shop.example.test'],
            ['X-WC-Secret' => self::WEBHOOK_SECRET]
        )
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.0.id', $this->storeId)
            ->assertJsonPath('data.0.name', 'Webhook Test Store');

        // Valid HMAC signature header
        $rawBody = json_encode(['site_url' => 'https://shop.example.test']);
        $this->call(
            'POST',
            '/api/wc/stores/discover',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_WC_WEBHOOK_SIGNATURE' => $this->sign($rawBody, self::WEBHOOK_SECRET),
            ],
            $rawBody
        )
            ->assertOk()
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.0.id', $this->storeId);
    }
}

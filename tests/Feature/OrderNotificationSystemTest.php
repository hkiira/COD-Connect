<?php

namespace Tests\Feature;

use App\Events\AsapDeliveryStatusUpdated;
use App\Listeners\HandleAsapDeliveryStatusUpdated;
use App\Models\AccountUser;
use App\Models\NotificationPreference;
use App\Models\NotificationPushToken;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AccessPermissionService;
use App\Services\Notifications\OrderNotificationContext;
use App\Services\Notifications\OrderNotificationService;
use App\Support\AccountContext;
use App\Support\Orders\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

class OrderNotificationSystemTest extends TestCase
{
    use DatabaseTransactions;

    private int $accountId;
    private int $customerId;
    private int $warehouseId;
    private int $cityId;
    private AccountUser $adminAu;
    private AccountUser $managerAu;
    private AccountUser $confirmAu;
    private AccountUser $prepareAu;
    private AccountUser $trackAu;
    private AccountUser $recoverAu;
    private AccountUser $accountantAu;
    private AccountUser $assignedViewOnlyAu;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        AccountContext::flush();
        OrderNotificationContext::flush();

        $accountWithProducts = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->join('brand_source as bs', 'bs.account_id', '=', 'au.account_id')
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->value('au.account_id');

        $baseAu = $accountWithProducts
            ? AccountUser::with('user')->where('account_id', $accountWithProducts)->where('statut', 1)->whereHas('user')->firstOrFail()
            : AccountUser::with('user')->where('statut', 1)->whereHas('user')->firstOrFail();
        $this->accountId = (int) $baseAu->account_id;

        $this->customerId = (int) (DB::table('customers')->where('account_id', $this->accountId)->value('id')
            ?: DB::table('customers')->value('id'));
        $this->warehouseId = (int) (DB::table('warehouses')->where('account_id', $this->accountId)->value('id')
            ?: DB::table('warehouses')->value('id'));
        $this->cityId = (int) DB::table('cities')->value('id');

        app(AccessPermissionService::class)->ensureCatalog();

        // Create isolated test account users with exact permission sets
        $this->adminAu = $this->makeAccountUserWithRole('admin', ['*']);
        $this->managerAu = $this->makeAccountUserWithRole('manager', ['workspace.view', 'orders.view']);
        $this->confirmAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.confirm']);
        $this->prepareAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.prepare']);
        $this->trackAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.track']);
        $this->recoverAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.recover']);
        $this->accountantAu = $this->makeAccountUserWithPermissions(['workspace.view', 'payments.view']);
        $this->assignedViewOnlyAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view']);
    }

    protected function tearDown(): void
    {
        OrderNotificationContext::flush();
        AccountContext::flush();
        parent::tearDown();
    }

    private function makeAccountUserWithRole(string $profile, array $directPermissions = []): AccountUser
    {
        $au = $this->createBareAccountUser();
        $role = Role::firstOrCreate(
            ['name' => $profile === 'admin' ? 'admin' : 'manager', 'guard_name' => 'api'],
            ['statut' => 1, 'access_profile' => $profile, 'auto_sync_permissions' => true]
        );
        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'model_type' => AccountUser::class,
            'model_id' => $au->id,
        ]);

        if ($directPermissions !== [] && ! in_array('*', $directPermissions, true)) {
            $this->grantDirectPermissions($au, $directPermissions);
        }

        return $au;
    }

    private function makeAccountUserWithPermissions(array $permissions): AccountUser
    {
        $au = $this->createBareAccountUser();
        $this->grantDirectPermissions($au, $permissions);

        return $au;
    }

    private function createBareAccountUser(): AccountUser
    {
        $unique = Str::random(8);
        $user = User::create([
            'name' => "Notif User {$unique}",
            'firstname' => 'Notif',
            'lastname' => $unique,
            'email' => "notif-{$unique}@example.test",
            'password' => bcrypt('password123'),
            'statut' => 1,
        ]);

        return AccountUser::create([
            'code' => 'NU-' . strtoupper($unique),
            'account_id' => $this->accountId,
            'user_id' => $user->id,
            'statut' => 1,
        ]);
    }

    private function grantDirectPermissions(AccountUser $au, array $permissionNames): void
    {
        $permIds = Permission::where('guard_name', 'api')
            ->whereIn('name', $permissionNames)
            ->pluck('id');

        foreach ($permIds as $pid) {
            DB::table('model_has_permissions')->insert([
                'permission_id' => $pid,
                'model_type' => AccountUser::class,
                'model_id' => $au->id,
            ]);
        }
    }

    private function makeOrder(int $statusId = OrderStatus::PENDING, ?int $assignedTo = null): Order
    {
        $order = new Order([
            'code' => 'TEST-' . strtoupper(Str::random(6)),
            'account_id' => $this->accountId,
            'customer_id' => $this->customerId,
            'warehouse_id' => $this->warehouseId,
            'city_id' => $this->cityId,
            'payment_type_id' => 1,
            'payment_method_id' => 1,
            'order_status_id' => $statusId,
            'carrier_price' => 35,
            'discount' => 0,
            'type' => 'sale',
        ]);
        if ($assignedTo !== null) {
            $order->assigned_to = $assignedTo;
        }
        $order->save();

        return $order;
    }

    private function allTestUsers(): array
    {
        return [
            $this->adminAu,
            $this->managerAu,
            $this->confirmAu,
            $this->prepareAu,
            $this->trackAu,
            $this->recoverAu,
            $this->accountantAu,
            $this->assignedViewOnlyAu,
        ];
    }

    private function notifCountFor(AccountUser $au): int
    {
        return $au->notifications()->count();
    }

    public function test_manual_order_creation_does_not_create_notifications(): void
    {
        Http::fake();
        $this->makeOrder(OrderStatus::PENDING);

        foreach ($this->allTestUsers() as $au) {
            $this->assertSame(0, $this->notifCountFor($au));
        }
        Http::assertNothingSent();
    }

    public function test_external_single_order_routes_to_admin_manager_confirm_and_assigned_only(): void
    {
        Http::fake();

        $order = $this->makeOrder(OrderStatus::PENDING, $this->assignedViewOnlyAu->id);

        OrderNotificationContext::asExternal(function () use ($order) {
            OrderNotificationContext::recordExternalOrderCreated(
                orderId: (int) $order->id,
                accountId: $this->accountId,
                sourceKey: 'woocommerce',
                sourceLabel: 'Shop MA',
            );
        }, 'woocommerce');

        // Eligible: admin, manager, confirm agent, assigned agent (with orders.view)
        $this->assertSame(1, $this->notifCountFor($this->adminAu));
        $this->assertSame(1, $this->notifCountFor($this->managerAu));
        $this->assertSame(1, $this->notifCountFor($this->confirmAu));
        $this->assertSame(1, $this->notifCountFor($this->assignedViewOnlyAu));

        // Ineligible: prepare, track, recover, accountant (no orders.view)
        $this->assertSame(0, $this->notifCountFor($this->prepareAu));
        $this->assertSame(0, $this->notifCountFor($this->trackAu));
        $this->assertSame(0, $this->notifCountFor($this->recoverAu));
        $this->assertSame(0, $this->notifCountFor($this->accountantAu));

        $notif = $this->confirmAu->notifications()->firstOrFail();
        $this->assertSame("/dashboard/order/{$order->id}", $notif->data['link']);
        $this->assertSame('orders', $notif->data['category']);
        $this->assertSame('order.created_external', $notif->data['event_key']);
        $this->assertFalse($notif->data['is_bulk']);
    }

    public function test_external_bulk_orders_group_per_recipient_between_summary_and_individual(): void
    {
        Http::fake();

        $order1 = $this->makeOrder(OrderStatus::PENDING, $this->assignedViewOnlyAu->id);
        $order2 = $this->makeOrder(OrderStatus::PENDING, null);
        $order3 = $this->makeOrder(OrderStatus::PENDING, null);

        OrderNotificationContext::asExternal(function () use ($order1, $order2, $order3) {
            foreach ([$order1, $order2, $order3] as $o) {
                OrderNotificationContext::recordExternalOrderCreated(
                    orderId: (int) $o->id,
                    accountId: $this->accountId,
                    sourceKey: 'tiktok',
                    sourceLabel: 'TikTok',
                );
            }
        }, 'tiktok');

        // Confirm agent & admin see all 3 -> 1 summary notification linking to filtered orders list
        $this->assertSame(1, $this->notifCountFor($this->confirmAu));
        $confirmNotif = $this->confirmAu->notifications()->firstOrFail();
        $this->assertSame('order.created_external_bulk', $confirmNotif->data['event_key']);
        $this->assertSame(3, $confirmNotif->data['params']['count']);
        $this->assertSame('/dashboard/order?status=1', $confirmNotif->data['link']);
        $this->assertTrue($confirmNotif->data['is_bulk']);

        // Assigned agent only qualifies for order1 (1 order) -> individual direct link!
        $this->assertSame(1, $this->notifCountFor($this->assignedViewOnlyAu));
        $assignedNotif = $this->assignedViewOnlyAu->notifications()->firstOrFail();
        $this->assertSame('order.created_external', $assignedNotif->data['event_key']);
        $this->assertSame("/dashboard/order/{$order1->id}", $assignedNotif->data['link']);
        $this->assertFalse($assignedNotif->data['is_bulk']);
    }

    public function test_only_four_major_statuses_trigger_notifications_with_correct_routing_and_no_self_notification(): void
    {
        Http::fake();

        $order = $this->makeOrder(OrderStatus::PENDING, $this->assignedViewOnlyAu->id);

        // Non-major status: IN_PREPARATION (5) -> ZERO notifications
        OrderNotificationContext::batch(function () use ($order) {
            $order->update(['order_status_id' => OrderStatus::IN_PREPARATION]);
        }, excludeActorId: $this->adminAu->id, external: false);

        foreach ($this->allTestUsers() as $au) {
            $this->assertSame(0, $this->notifCountFor($au));
        }

        // Major status: CONFIRMED (4) by admin -> admin excluded (no self-notification),
        // manager + prepare + assigned receive it; confirm/track/recover/accountant do NOT
        OrderNotificationContext::batch(function () use ($order) {
            $order->update(['order_status_id' => OrderStatus::CONFIRMED]);
        }, excludeActorId: $this->adminAu->id, external: false);

        $this->assertSame(0, $this->notifCountFor($this->adminAu), 'Actor must not self-notify on dashboard action');
        $this->assertSame(1, $this->notifCountFor($this->managerAu));
        $this->assertSame(1, $this->notifCountFor($this->prepareAu));
        $this->assertSame(1, $this->notifCountFor($this->assignedViewOnlyAu));
        $this->assertSame(0, $this->notifCountFor($this->confirmAu));
        $this->assertSame(0, $this->notifCountFor($this->trackAu));
        $this->assertSame(0, $this->notifCountFor($this->recoverAu));
        $this->assertSame(0, $this->notifCountFor($this->accountantAu));

        // Major status: IN_TROUBLE (9) via external carrier sync -> ALL eligible including admin receive it
        OrderNotificationContext::asExternal(function () use ($order) {
            $order->update(['order_status_id' => OrderStatus::IN_TROUBLE]);
        }, 'afra');

        $this->assertSame(1, $this->notifCountFor($this->adminAu));
        $this->assertSame(2, $this->notifCountFor($this->managerAu));
        $this->assertSame(1, $this->notifCountFor($this->trackAu));
        $this->assertSame(1, $this->notifCountFor($this->recoverAu));
        $this->assertSame(2, $this->notifCountFor($this->assignedViewOnlyAu));
        $this->assertSame(1, $this->notifCountFor($this->prepareAu)); // still 1 (did not receive IN_TROUBLE)
        $this->assertSame(0, $this->notifCountFor($this->accountantAu));
    }

    public function test_multistep_transitions_collapse_within_batch_and_rollback_emits_nothing(): void
    {
        Http::fake();

        $order1 = $this->makeOrder(OrderStatus::PENDING);
        $order2 = $this->makeOrder(OrderStatus::IN_DELIVERY);

        // Multi-step: order1 goes 1 -> 4 -> 8 (net = 8 Cancelled only); order2 goes 6 -> 7 -> 10 (net = 10 Paid, non-major -> none)
        OrderNotificationContext::asExternal(function () use ($order1, $order2) {
            $order1->update(['order_status_id' => OrderStatus::CONFIRMED]);
            $order1->update(['order_status_id' => OrderStatus::CANCELLED]);

            $order2->update(['order_status_id' => OrderStatus::DELIVERED]);
            $order2->update(['order_status_id' => OrderStatus::PAID]);
        }, 'carrier');

        // Prepare agent must have 0 (order1 ended Cancelled, not Confirmed)
        $this->assertSame(0, $this->notifCountFor($this->prepareAu));
        // Track agent receives exactly 1 notification (Cancelled for order1, NOT Delivered for order2)
        $this->assertSame(1, $this->notifCountFor($this->trackAu));
        $notif = $this->trackAu->notifications()->firstOrFail();
        $this->assertSame(OrderStatus::CANCELLED, $notif->data['status_id']);
        $this->assertSame($order1->id, $notif->data['order_id']);

        // Rolled back transaction emits nothing
        $order3 = $this->makeOrder(OrderStatus::PENDING);
        try {
            OrderNotificationContext::asExternal(function () use ($order3) {
                DB::transaction(function () use ($order3) {
                    $order3->update(['order_status_id' => OrderStatus::DELIVERED]);
                    throw new \RuntimeException('Simulated rollback');
                });
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(1, $this->notifCountFor($this->trackAu), 'Rollback must not emit notifications');
    }

    public function test_expo_push_only_fires_for_urgent_events_respects_toggle_and_deactivates_dead_tokens(): void
    {
        Http::fake([
            'https://exp.host/*' => Http::response([
                'data' => [
                    ['status' => 'ok', 'id' => 'ticket-1'],
                    ['status' => 'error', 'message' => 'Not registered', 'details' => ['error' => 'DeviceNotRegistered']],
                ],
            ], 200),
        ]);

        // Admin has push ON with 2 tokens; Manager has push OFF
        NotificationPreference::create([
            'account_user_id' => $this->adminAu->id,
            'mobile_push_enabled' => true,
            'locale' => 'en',
        ]);
        NotificationPreference::create([
            'account_user_id' => $this->managerAu->id,
            'mobile_push_enabled' => false,
        ]);

        NotificationPushToken::create([
            'account_user_id' => $this->adminAu->id,
            'token' => 'ExponentPushToken[valid-token-1]',
            'platform' => 'android',
            'is_active' => true,
        ]);
        NotificationPushToken::create([
            'account_user_id' => $this->adminAu->id,
            'token' => 'ExponentPushToken[dead-token-2]',
            'platform' => 'android',
            'is_active' => true,
        ]);
        NotificationPushToken::create([
            'account_user_id' => $this->managerAu->id,
            'token' => 'ExponentPushToken[manager-muted]',
            'platform' => 'ios',
            'is_active' => true,
        ]);

        $order = $this->makeOrder(OrderStatus::PENDING);

        // Non-urgent major status: CONFIRMED (4) -> bell created, NO Expo push
        OrderNotificationContext::asExternal(function () use ($order) {
            $order->update(['order_status_id' => OrderStatus::CONFIRMED]);
        });
        $this->assertSame(1, $this->notifCountFor($this->adminAu));
        Http::assertNothingSent();

        // Non-urgent major status: DELIVERED (7) -> bell created, NO Expo push
        OrderNotificationContext::asExternal(function () use ($order) {
            $order->update(['order_status_id' => OrderStatus::DELIVERED]);
        });
        $this->assertSame(2, $this->notifCountFor($this->adminAu));
        Http::assertNothingSent();

        // Urgent status: IN_TROUBLE (9) -> Expo push sent ONLY to admin's tokens (manager muted)
        OrderNotificationContext::asExternal(function () use ($order) {
            $order->update(['order_status_id' => OrderStatus::IN_TROUBLE]);
        });

        // Manager still gets in-app bell notification even with mobile_push_enabled=false
        $this->assertSame(3, $this->notifCountFor($this->managerAu));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $body = $request->data();
            $tokens = array_column($body, 'to');

            return str_contains($request->url(), 'exp.host')
                && count($body) === 2
                && in_array('ExponentPushToken[valid-token-1]', $tokens, true)
                && in_array('ExponentPushToken[dead-token-2]', $tokens, true)
                && ! in_array('ExponentPushToken[manager-muted]', $tokens, true)
                && str_contains($body[0]['title'], 'In trouble'); // localized to admin's 'en' preference
        });

        // Dead token was automatically deactivated
        $this->assertDatabaseHas('notification_push_tokens', [
            'token' => 'ExponentPushToken[valid-token-1]',
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('notification_push_tokens', [
            'token' => 'ExponentPushToken[dead-token-2]',
            'is_active' => 0,
        ]);
    }

    public function test_preferences_push_tokens_tabs_pagination_and_poll_api_endpoints(): void
    {
        Http::fake();
        Passport::actingAs($this->adminAu->user, [], 'api');

        // 1. Preferences default & update
        $this->getJson('/api/notifications/preferences')
            ->assertOk()
            ->assertJsonPath('data.order_created_external', true)
            ->assertJsonPath('data.mobile_push_enabled', true);

        $this->putJson('/api/notifications/preferences', [
            'order_status_confirmed' => false,
            'sound_enabled' => false,
            'browser_desktop_enabled' => true,
            'mobile_push_enabled' => false,
            'locale' => 'ar',
        ])->assertOk()
            ->assertJsonPath('data.order_status_confirmed', false)
            ->assertJsonPath('data.sound_enabled', false)
            ->assertJsonPath('data.browser_desktop_enabled', true)
            ->assertJsonPath('data.mobile_push_enabled', false)
            ->assertJsonPath('data.locale', 'ar');

        // Confirm preference actually suppresses confirmed notifications for adminAu
        $o1 = $this->makeOrder(OrderStatus::PENDING);
        OrderNotificationContext::asExternal(function () use ($o1) {
            $o1->update(['order_status_id' => OrderStatus::CONFIRMED]);
        });
        $this->assertSame(0, $this->notifCountFor($this->adminAu));

        // 2. Push token registration & validation
        $this->postJson('/api/notifications/push-tokens', ['token' => 'invalid-token'])
            ->assertStatus(422);

        $this->postJson('/api/notifications/push-tokens', [
            'token' => 'ExponentPushToken[api-device-xyz]',
            'platform' => 'android',
            'device_name' => 'Pixel 8',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('notification_push_tokens', [
            'account_user_id' => $this->adminAu->id,
            'token' => 'ExponentPushToken[api-device-xyz]',
            'is_active' => 1,
        ]);

        $this->deleteJson('/api/notifications/push-tokens', [
            'token' => 'ExponentPushToken[api-device-xyz]',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('notification_push_tokens', [
            'token' => 'ExponentPushToken[api-device-xyz]',
            'is_active' => 0,
        ]);

        // 3. Generate mixed notifications (orders + statuses) for tab filtering & pagination
        $beforePoll = now()->subSeconds(5)->toIso8601String();
        $o2 = $this->makeOrder(OrderStatus::PENDING);
        $o3 = $this->makeOrder(OrderStatus::IN_DELIVERY);
        OrderNotificationContext::asExternal(function () use ($o2) {
            OrderNotificationContext::recordExternalOrderCreated($o2->id, $this->accountId, 'woocommerce', 'Store A');
        });
        OrderNotificationContext::asExternal(function () use ($o3) {
            $o3->update(['order_status_id' => OrderStatus::DELIVERED]);
        });
        OrderNotificationContext::asExternal(function () use ($o2) {
            $o2->update(['order_status_id' => OrderStatus::CANCELLED]);
        });

        // List all with per_page=2 -> page 1 has 2 items, has_more=true
        $page1 = $this->getJson('/api/notifications?tab=all&per_page=2&page=1')
            ->assertOk()
            ->assertJsonPath('unread', 3)
            ->assertJsonPath('counts.all', 3)
            ->assertJsonPath('counts.unread', 3)
            ->assertJsonPath('counts.orders', 1)
            ->assertJsonPath('counts.statuses', 2)
            ->assertJsonPath('meta.has_more', true)
            ->json();

        $this->assertCount(2, $page1['data']);

        // Tab=orders returns only 1 item
        $ordersTab = $this->getJson('/api/notifications?tab=orders')->assertOk()->json();
        $this->assertCount(1, $ordersTab['data']);
        $this->assertSame('orders', $ordersTab['data'][0]['category']);

        // Tab=statuses returns 2 items
        $statusesTab = $this->getJson('/api/notifications?tab=statuses')->assertOk()->json();
        $this->assertCount(2, $statusesTab['data']);

        // Poll endpoint returns recent unread + has_order_updates=true
        $poll = $this->getJson('/api/notifications/poll?since=' . urlencode($beforePoll))
            ->assertOk()
            ->assertJsonPath('unread', 3)
            ->assertJsonPath('has_order_updates', true)
            ->json();
        $this->assertCount(3, $poll['recent']);

        // Mark 1 as read -> unread becomes 2
        $firstId = $page1['data'][0]['id'];
        $this->postJson("/api/notifications/{$firstId}/read")
            ->assertOk()
            ->assertJsonPath('unread', 2);

        // Mark all as read -> unread becomes 0
        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('unread', 0);
    }

    public function test_prune_command_deletes_only_notifications_older_than_90_days(): void
    {
        $oldId = (string) Str::uuid();
        $recentId = (string) Str::uuid();

        DB::table('notifications')->insert([
            [
                'id' => $oldId,
                'type' => \App\Notifications\OrderNotification::class,
                'notifiable_type' => AccountUser::class,
                'notifiable_id' => $this->adminAu->id,
                'data' => json_encode(['title' => 'Old']),
                'read_at' => null,
                'created_at' => now()->subDays(91),
                'updated_at' => now()->subDays(91),
            ],
            [
                'id' => $recentId,
                'type' => \App\Notifications\OrderNotification::class,
                'notifiable_type' => AccountUser::class,
                'notifiable_id' => $this->adminAu->id,
                'data' => json_encode(['title' => 'Recent']),
                'read_at' => null,
                'created_at' => now()->subDays(89),
                'updated_at' => now()->subDays(89),
            ],
        ]);

        Artisan::call('notifications:prune', ['--days' => 90]);

        $this->assertDatabaseMissing('notifications', ['id' => $oldId]);
        $this->assertDatabaseHas('notifications', ['id' => $recentId]);
    }

    public function test_baseline_poll_seeds_recent_ids_and_prevents_replay_on_subsequent_poll(): void
    {
        Http::fake();
        Passport::actingAs($this->adminAu->user, [], 'api');

        $o1 = $this->makeOrder(OrderStatus::PENDING);
        $o2 = $this->makeOrder(OrderStatus::PENDING);
        $o3 = $this->makeOrder(OrderStatus::PENDING);

        // Create 3 separate pre-existing unread notifications right before the client opens the app
        foreach ([$o1, $o2, $o3] as $o) {
            OrderNotificationContext::asExternal(function () use ($o) {
                OrderNotificationContext::recordExternalOrderCreated($o->id, $this->accountId, 'woocommerce', 'Store');
            });
        }

        // Poll #1 (baseline, no `since`): returns baseline_ids containing all 3 recent unread UUIDs
        $baseline = $this->getJson('/api/notifications/poll')
            ->assertOk()
            ->assertJsonPath('unread', 3)
            ->json();

        $this->assertNotEmpty($baseline['server_time']);
        $this->assertCount(3, $baseline['baseline_ids']);
        $this->assertSame([], $baseline['recent']);

        // Poll #2 using server_time as cursor: every notification returned in the 2s overlap window
        // is already in baseline_ids, so the client sees 0 brand-new alerts.
        $second = $this->getJson('/api/notifications/poll?since=' . urlencode($baseline['server_time']))
            ->assertOk()
            ->json();

        $seen = array_flip($baseline['baseline_ids']);
        $fresh = array_values(array_filter($second['recent'], fn (array $item) => ! isset($seen[$item['id']])));
        $this->assertCount(0, $fresh, 'Pre-existing unread notifications must not replay on poll #2');
    }

    public function test_inactive_or_soft_deleted_users_never_receive_notifications_or_push(): void
    {
        Http::fake();

        $inactiveAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.confirm']);
        $inactiveAu->user->update(['statut' => 0]);

        $deletedAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.confirm']);
        $deletedAu->user->delete();

        NotificationPushToken::create([
            'account_user_id' => $inactiveAu->id,
            'token' => 'ExponentPushToken[inactive-user-token]',
            'platform' => 'android',
            'is_active' => true,
        ]);
        NotificationPushToken::create([
            'account_user_id' => $deletedAu->id,
            'token' => 'ExponentPushToken[deleted-user-token]',
            'platform' => 'android',
            'is_active' => true,
        ]);

        $order = $this->makeOrder(OrderStatus::PENDING);
        OrderNotificationContext::asExternal(function () use ($order) {
            OrderNotificationContext::recordExternalOrderCreated($order->id, $this->accountId, 'woocommerce', 'Shop');
        });

        $this->assertSame(0, $this->notifCountFor($inactiveAu), 'Inactive user must not receive notifications');
        $this->assertSame(0, $this->notifCountFor($deletedAu), 'Soft-deleted user must not receive notifications');
        $this->assertSame(1, $this->notifCountFor($this->confirmAu), 'Active confirm agent still receives notification');
        Http::assertNothingSent();
    }

    public function test_push_token_deactivation_works_across_accounts_for_same_user_only(): void
    {
        $otherAccountId = (int) (DB::table('accounts')->where('id', '!=', $this->accountId)->value('id') ?: 0);
        if ($otherAccountId === 0) {
            $otherAccountId = (int) DB::table('accounts')->insertGetId([
                'name' => 'Notif Test Account B',
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Same underlying User belongs to both Account A ($this->adminAu) and Account B ($secondMembership)
        $secondMembership = AccountUser::create([
            'code' => 'NU-B-' . strtoupper(Str::random(6)),
            'account_id' => $otherAccountId,
            'user_id' => $this->adminAu->user_id,
            'statut' => 1,
        ]);
        $this->grantDirectPermissions($secondMembership, ['workspace.view', 'orders.view']);

        $deviceToken = 'ExponentPushToken[shared-device-multi-acc]';
        $otherUserToken = 'ExponentPushToken[other-user-device-token]';

        NotificationPushToken::create([
            'account_user_id' => $this->adminAu->id,
            'token' => $deviceToken,
            'platform' => 'android',
            'is_active' => true,
        ]);
        NotificationPushToken::create([
            'account_user_id' => $this->managerAu->id,
            'token' => $otherUserToken,
            'platform' => 'android',
            'is_active' => true,
        ]);

        // Acting as the user switched to Account B (X-Account-Id: $otherAccountId)
        Passport::actingAs($this->adminAu->user, [], 'api');
        $this->withHeaders(['X-Account-Id' => (string) $otherAccountId])
            ->deleteJson('/api/notifications/push-tokens', ['token' => $deviceToken])
            ->assertOk();

        // Device token registered on Account A must now be inactive (no cross-account push leak)
        $this->assertDatabaseHas('notification_push_tokens', [
            'token' => $deviceToken,
            'is_active' => 0,
        ]);

        // Another user's token cannot be deactivated by this user
        $this->withHeaders(['X-Account-Id' => (string) $otherAccountId])
            ->deleteJson('/api/notifications/push-tokens', ['token' => $otherUserToken])
            ->assertOk();
        $this->assertDatabaseHas('notification_push_tokens', [
            'token' => $otherUserToken,
            'is_active' => 1,
        ]);
    }

    public function test_http_endpoints_manual_store_bulk_update_next_api_and_tiktok_import(): void
    {
        Http::fake([
            'https://exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 't1']]], 200),
        ]);

        // Register a push token on confirmAu and adminAu to verify real endpoint push behavior
        NotificationPushToken::create([
            'account_user_id' => $this->adminAu->id,
            'token' => 'ExponentPushToken[http-admin-token]',
            'platform' => 'android',
            'is_active' => true,
        ]);

        // Locate a valid active product + active variation + brand_source in this account
        $pva = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->where('au.account_id', $this->accountId)
            ->where('p.statut', 1)
            ->where('pva.statut', 1)
            ->whereNull('pva.deleted_at')
            ->whereNull('p.deleted_at')
            ->select('pva.id', 'pva.product_id', 'pva.variation_attribute_id')
            ->first();
        $brandSourceId = DB::table('brand_source')->where('account_id', $this->accountId)->value('id');
        $confirmCommentId = DB::table('comments as c')
            ->leftJoin('comments as p', 'p.id', '=', 'c.comment_id')
            ->whereNotNull('c.comment_id')
            ->where('c.statut', 1)
            ->whereRaw('COALESCE(c.new_statut, p.current_statut) = ?', [OrderStatus::CONFIRMED])
            ->value('c.id');
        $inTroubleCommentId = DB::table('comments as c')
            ->leftJoin('comments as p', 'p.id', '=', 'c.comment_id')
            ->whereNotNull('c.comment_id')
            ->where('c.statut', 1)
            ->whereRaw('COALESCE(c.new_statut, p.current_statut) = ?', [OrderStatus::IN_TROUBLE])
            ->value('c.id');

        $this->assertNotNull($pva, 'Expected a product variation in the test account');
        $this->assertNotNull($brandSourceId, 'Expected a brand_source in the test account');
        $this->assertNotNull($confirmCommentId, 'Expected a confirm comment targeting status 4');
        $this->assertNotNull($inTroubleCommentId, 'Expected an in-trouble comment targeting status 9');

        $attrIds = DB::table('variation_attributes')
            ->where('variation_attribute_id', $pva->variation_attribute_id)
            ->pluck('attribute_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        Passport::actingAs($this->adminAu->user, [], 'api');
        $headers = ['X-Account-Id' => (string) $this->accountId];

        // 1. Manual dashboard order creation via POST /api/orders -> MUST emit 0 notifications and 0 pushes
        $uniquePhone1 = '0699' . random_int(100000, 999999);
        $this->withHeaders($headers)->postJson('/api/orders', [[
            'customer' => [
                'name' => 'Manual Customer',
                'phones' => [['title' => $uniquePhone1, 'principal' => true]],
                'addresses' => [['title' => 'Rue Test 1', 'city_id' => $this->cityId, 'principal' => true]],
            ],
            'warehouse_id' => $this->warehouseId,
            'brand_source_id' => (int) $brandSourceId,
            'payment_type_id' => 1,
            'payment_method_id' => 1,
            'order_status_id' => OrderStatus::PENDING,
            'sync_google_sheet' => false,
            'products' => [[
                'id' => (int) $pva->product_id,
                'quantity' => 1,
                'price' => 199,
                'attributes' => $attrIds,
            ]],
        ]])->assertOk()->assertJsonPath('statut', 1);

        foreach ($this->allTestUsers() as $au) {
            $this->assertSame(0, $this->notifCountFor($au), 'Manual POST /api/orders must emit 0 notifications');
        }
        Http::assertNothingSent();

        // 2a. Single dashboard status update via PUT /api/orders/{id} (Pending -> Confirmed #4)
        // Admin is the actor -> excluded; prepareAu & managerAu receive 1 individual notification (non-urgent -> 0 pushes)
        $orderSingle = $this->makeOrder(OrderStatus::PENDING);
        $this->withHeaders($headers)->putJson("/api/orders/{$orderSingle->id}", [
            ['id' => $orderSingle->id, 'comment' => ['id' => (int) $confirmCommentId, 'title' => 'Confirmée HTTP']],
        ])->assertOk()->assertJsonPath('statut', 1);

        $this->assertSame(0, $this->notifCountFor($this->adminAu), 'Acting admin must not self-notify on PUT /api/orders');
        $this->assertSame(1, $this->notifCountFor($this->prepareAu));
        $prepareNotif = $this->prepareAu->notifications()->firstOrFail();
        $this->assertFalse((bool) $prepareNotif->data['is_bulk']);
        $this->assertSame("/dashboard/order/{$orderSingle->id}", $prepareNotif->data['link']);
        Http::assertNothingSent();

        // 2b. Bulk dashboard status update via PUT /api/orders/{id} (2 orders -> En souffrance #9)
        // Admin is excluded; trackAu / recoverAu / managerAu receive 1 bulk summary linking to ?status=9
        $orderA = $this->makeOrder(OrderStatus::IN_DELIVERY);
        $orderB = $this->makeOrder(OrderStatus::IN_DELIVERY);
        $this->withHeaders($headers)->putJson("/api/orders/{$orderA->id}", [
            ['id' => $orderA->id, 'comment' => ['id' => (int) $inTroubleCommentId, 'title' => 'En souffrance A']],
            ['id' => $orderB->id, 'comment' => ['id' => (int) $inTroubleCommentId, 'title' => 'En souffrance B']],
        ])->assertOk()->assertJsonPath('statut', 1);

        $this->assertSame(0, $this->notifCountFor($this->adminAu), 'Acting admin must not self-notify on bulk PUT /api/orders');
        $this->assertSame(1, $this->notifCountFor($this->trackAu));
        $trackNotif = $this->trackAu->notifications()->firstOrFail();
        $this->assertTrue((bool) $trackNotif->data['is_bulk']);
        $this->assertSame(2, $trackNotif->data['params']['count']);
        $this->assertSame('/dashboard/order?status=9', $trackNotif->data['link']);

        // 3. External storefront API via POST /api/next/create_order -> notifies ALL eligible INCLUDING adminAu + sends urgent push
        $uniquePhone2 = '0688' . random_int(100000, 999999);
        $nextCreate = $this->withHeaders($headers)->postJson('/api/next/create_order', [
            'name' => 'Storefront Client',
            'phoneNumber' => $uniquePhone2,
            'city_id' => $this->cityId,
            'address' => 'Storefront Ave',
            'brand_source_id' => (int) $brandSourceId,
            'products' => [[
                'id' => (int) $pva->product_id,
                'quantity' => 1,
                'attributes' => $attrIds,
            ]],
        ])->assertOk()->json();

        $nextOrderId = (int) ($nextCreate['id'] ?? 0);
        $this->assertGreaterThan(0, $nextOrderId);
        $this->assertSame(1, $this->notifCountFor($this->adminAu), 'External NextController::create_order must notify API user too');
        $this->assertSame(1, $this->notifCountFor($this->confirmAu));
        $confirmNotif = $this->confirmAu->notifications()->firstOrFail();
        $this->assertSame('order.created_external', $confirmNotif->data['event_key']);
        $this->assertSame('storefront', $confirmNotif->data['source']);
        $this->assertSame("/dashboard/order/{$nextOrderId}", $confirmNotif->data['link']);
        Http::assertSentCount(1);

        // 4. TikTok/Excel import via POST /api/order-imports/{batch}/create-orders (2 orders)
        $batch = \App\Models\OrderImportBatch::create([
            'account_id' => $this->accountId,
            'account_user_id' => $this->adminAu->id,
            'original_filename' => 'tiktok-leads.xlsx',
            'source' => 'tiktok',
            'status' => \App\Models\OrderImportBatch::STATUS_READY,
            'headers' => ['name', 'phone', 'address', 'city', 'quantity', 'price'],
            'mapping' => [],
            'defaults' => ['warehouse_id' => $this->warehouseId, 'brand_source_id' => (int) $brandSourceId],
        ]);
        foreach ([1, 2] as $rowNum) {
            $phone = '0677' . random_int(100000, 999999);
            \App\Models\OrderImportRow::create([
                'batch_id' => $batch->id,
                'row_number' => $rowNum,
                'status' => \App\Models\OrderImportRow::STATUS_READY,
                'raw_data' => ['name' => "TikTok Lead {$rowNum}", 'phone' => $phone],
                'normalized_data' => [
                    'name' => "TikTok Lead {$rowNum}",
                    'phone' => $phone,
                    'address' => "Rue TikTok {$rowNum}",
                    'city_id' => $this->cityId,
                    'warehouse_id' => $this->warehouseId,
                    'brand_source_id' => (int) $brandSourceId,
                    'product_id' => (int) $pva->product_id,
                    'product_variation_attribute_id' => (int) $pva->id,
                    'attributes' => $attrIds,
                    'quantity' => 1,
                    'price' => 250,
                    'carrier_price' => 0,
                ],
                'product_id' => (int) $pva->product_id,
                'product_variation_attribute_id' => (int) $pva->id,
                'city_id' => $this->cityId,
                'quantity' => 1,
                'price' => 250,
            ]);
        }

        $this->withHeaders($headers)
            ->postJson("/api/order-imports/{$batch->id}/create-orders", ['force_all' => true])
            ->assertOk()
            ->assertJsonPath('data.counts.created', 2);

        // Acting admin excluded on manual import; confirmAu receives 1 bulk summary (count=2, source=tiktok)
        $this->assertSame(1, $this->notifCountFor($this->adminAu), 'Acting admin excluded from manual TikTok import');
        $this->assertSame(2, $this->notifCountFor($this->confirmAu));
        $tiktokNotif = $this->confirmAu->notifications()->latest('created_at')->firstOrFail();
        $this->assertSame('order.created_external_bulk', $tiktokNotif->data['event_key']);
        $this->assertSame('tiktok', $tiktokNotif->data['source']);
        $this->assertSame(2, $tiktokNotif->data['params']['count']);
        $this->assertSame('/dashboard/order?status=1', $tiktokNotif->data['link']);
    }

    public function test_chained_confirmation_to_preparation_preserves_confirmed_while_other_chains_deduplicate(): void
    {
        Http::fake();

        // 1. Single order auto-chaining 1 -> 4 -> 5 (e.g. OrderConfirmationSyncService)
        // MUST preserve Confirmée (#4) for prepareAu, managerAu, and assignedViewOnlyAu (actor excluded)
        $orderSingle = $this->makeOrder(OrderStatus::PENDING, $this->assignedViewOnlyAu->id);

        OrderNotificationContext::batch(function () use ($orderSingle) {
            $orderSingle->update(['order_status_id' => OrderStatus::CONFIRMED]);
            $orderSingle->update(['order_status_id' => OrderStatus::IN_PREPARATION]);
        }, excludeActorId: $this->adminAu->id, external: false);

        $this->assertSame(0, $this->notifCountFor($this->adminAu), 'Acting admin must not self-notify');
        $this->assertSame(1, $this->notifCountFor($this->prepareAu), '1->4->5 must preserve Confirmée (#4) for preparation agents');
        $this->assertSame(1, $this->notifCountFor($this->managerAu));
        $this->assertSame(1, $this->notifCountFor($this->assignedViewOnlyAu));
        $this->assertSame(0, $this->notifCountFor($this->confirmAu));
        $this->assertSame(0, $this->notifCountFor($this->trackAu));

        $prepareNotif = $this->prepareAu->notifications()->firstOrFail();
        $this->assertSame(OrderStatus::CONFIRMED, $prepareNotif->data['status_id']);
        $this->assertSame(OrderStatus::PENDING, $prepareNotif->data['params']['old_status_id']);
        $this->assertSame('order_status_confirmed', $prepareNotif->data['type']);
        $this->assertSame("/dashboard/order/{$orderSingle->id}", $prepareNotif->data['link']);
        $this->assertFalse((bool) $prepareNotif->data['is_bulk']);

        // 2. Bulk orders chaining 1 -> 4 -> 5 collapse into 1 summary Confirmée (#4) notification
        $bulkA = $this->makeOrder(OrderStatus::PENDING);
        $bulkB = $this->makeOrder(OrderStatus::PENDING);

        OrderNotificationContext::batch(function () use ($bulkA, $bulkB) {
            $bulkA->update(['order_status_id' => OrderStatus::CONFIRMED]);
            $bulkA->update(['order_status_id' => OrderStatus::IN_PREPARATION]);
            $bulkB->update(['order_status_id' => OrderStatus::CONFIRMED]);
            $bulkB->update(['order_status_id' => OrderStatus::IN_PREPARATION]);
        }, excludeActorId: $this->adminAu->id, external: false);

        $this->assertSame(2, $this->notifCountFor($this->prepareAu));
        $bulkNotif = $this->prepareAu->notifications()->where('id', '!=', $prepareNotif->id)->firstOrFail();
        $this->assertTrue((bool) $bulkNotif->data['is_bulk']);
        $this->assertSame(2, $bulkNotif->data['params']['count']);
        $this->assertSame(OrderStatus::CONFIRMED, $bulkNotif->data['status_id']);
        $this->assertSame('/dashboard/order?status=4', $bulkNotif->data['link']);

        // 3. Chained 1 -> 4 -> 8 MUST still emit ONLY Annulée (#8) (not Confirmée)
        $orderCancelled = $this->makeOrder(OrderStatus::PENDING);
        OrderNotificationContext::asExternal(function () use ($orderCancelled) {
            $orderCancelled->update(['order_status_id' => OrderStatus::CONFIRMED]);
            $orderCancelled->update(['order_status_id' => OrderStatus::CANCELLED]);
        }, 'carrier');

        $this->assertSame(2, $this->notifCountFor($this->prepareAu), '1->4->8 must NOT emit Confirmée');
        $this->assertSame(1, $this->notifCountFor($this->trackAu), '1->4->8 must emit ONLY Annulée');
        $cancelNotif = $this->trackAu->notifications()->firstOrFail();
        $this->assertSame(OrderStatus::CANCELLED, $cancelNotif->data['status_id']);

        // 4. Round-trip 4 -> 1 -> 4, direct 4 -> 5, and 4 -> 1 -> 4 -> 5 MUST emit nothing
        $orderRoundTrip = $this->makeOrder(OrderStatus::CONFIRMED);
        $orderAlreadyConfirmed = $this->makeOrder(OrderStatus::CONFIRMED);
        $orderRoundTripToPrep = $this->makeOrder(OrderStatus::CONFIRMED);

        OrderNotificationContext::asExternal(function () use ($orderRoundTrip, $orderAlreadyConfirmed, $orderRoundTripToPrep) {
            $orderRoundTrip->update(['order_status_id' => OrderStatus::PENDING]);
            $orderRoundTrip->update(['order_status_id' => OrderStatus::CONFIRMED]);

            $orderAlreadyConfirmed->update(['order_status_id' => OrderStatus::IN_PREPARATION]);

            $orderRoundTripToPrep->update(['order_status_id' => OrderStatus::PENDING]);
            $orderRoundTripToPrep->update(['order_status_id' => OrderStatus::CONFIRMED]);
            $orderRoundTripToPrep->update(['order_status_id' => OrderStatus::IN_PREPARATION]);
        }, 'sync');

        $this->assertSame(2, $this->notifCountFor($this->prepareAu), '4->1->4, 4->5, and 4->1->4->5 must emit nothing');
        $this->assertSame(1, $this->notifCountFor($this->trackAu));
    }

    public function test_asap_delivery_webhook_listener_handles_mojibake_status_titles_and_notifies_recipients(): void
    {
        Http::fake([
            'https://exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'asap-ticket-1']]], 200),
        ]);

        // Reproduce the exact mojibake titles present in the live MySQL database
        DB::table('order_statuses')->where('id', OrderStatus::DELIVERED)->update(['title' => 'Livr??e']);
        DB::table('order_statuses')->where('id', OrderStatus::CANCELLED)->update(['title' => 'Annul??e']);
        DB::table('order_statuses')->where('id', OrderStatus::ABANDONED)->update(['title' => 'Abandonn??e']);
        DB::table('order_statuses')->where('id', OrderStatus::IN_PREPARATION)->update(['title' => 'En pr??paration']);

        NotificationPushToken::create([
            'account_user_id' => $this->adminAu->id,
            'token' => 'ExponentPushToken[asap-admin-token]',
            'platform' => 'android',
            'is_active' => true,
        ]);

        $listener = app(HandleAsapDeliveryStatusUpdated::class);

        // 1. "Livré" -> updates order_status_id to DELIVERED (#7) and emits Livrée notification (non-urgent -> no push)
        $orderDelivered = $this->makeOrder(OrderStatus::IN_DELIVERY, $this->assignedViewOnlyAu->id);
        $listener->handle(new AsapDeliveryStatusUpdated(
            code: $orderDelivered->code,
            state: 'Livré',
            timestamp: time(),
            note: 'Remis au client',
        ));

        $orderDelivered->refresh();
        $this->assertSame(OrderStatus::DELIVERED, (int) $orderDelivered->order_status_id);
        $this->assertStringContainsString('ASAP Delivery update: Livré', (string) $orderDelivered->note);
        $this->assertSame(1, $this->notifCountFor($this->adminAu));
        $this->assertSame(1, $this->notifCountFor($this->trackAu));
        $this->assertSame(1, $this->notifCountFor($this->recoverAu));
        $this->assertSame(1, $this->notifCountFor($this->assignedViewOnlyAu));
        $this->assertSame(0, $this->notifCountFor($this->prepareAu));
        $deliveredNotif = $this->trackAu->notifications()->firstOrFail();
        $this->assertSame(OrderStatus::DELIVERED, $deliveredNotif->data['status_id']);
        Http::assertNothingSent();

        // 2. "Annulé" -> updates order_status_id to CANCELLED (#8), emits Annulée notification + urgent Expo push
        $orderCancelled = $this->makeOrder(OrderStatus::IN_DELIVERY);
        $listener->handle(new AsapDeliveryStatusUpdated(
            code: $orderCancelled->code,
            state: 'Annulé',
            timestamp: time(),
            note: 'Client absent',
        ));

        $orderCancelled->refresh();
        $this->assertSame(OrderStatus::CANCELLED, (int) $orderCancelled->order_status_id);
        $this->assertSame(2, $this->notifCountFor($this->adminAu));
        $this->assertSame(2, $this->notifCountFor($this->trackAu));
        Http::assertSentCount(1);

        // 3. "Refusé" (#2) and "Programmé" (#5) update status cleanly without emitting major-status notifications
        $orderRefused = $this->makeOrder(OrderStatus::IN_DELIVERY);
        $listener->handle(new AsapDeliveryStatusUpdated($orderRefused->code, 'Refusé', time(), null));
        $this->assertSame(OrderStatus::ABANDONED, (int) $orderRefused->fresh()->order_status_id);

        $orderScheduled = $this->makeOrder(OrderStatus::CONFIRMED);
        $listener->handle(new AsapDeliveryStatusUpdated($orderScheduled->code, 'Programmé', time(), null));
        $this->assertSame(OrderStatus::IN_PREPARATION, (int) $orderScheduled->fresh()->order_status_id);

        // 4. "Reporté" -> IN_TROUBLE (#9) notifies tracking/recovery/admin
        $orderTroubled = $this->makeOrder(OrderStatus::IN_DELIVERY);
        $listener->handle(new AsapDeliveryStatusUpdated($orderTroubled->code, 'Reporté', time(), 'Demain'));
        $this->assertSame(OrderStatus::IN_TROUBLE, (int) $orderTroubled->fresh()->order_status_id);
        $this->assertSame(3, $this->notifCountFor($this->trackAu));

        // 5. Unmapped state falls back to title lookup and records meta without changing status when unknown
        $orderUnknown = $this->makeOrder(OrderStatus::IN_DELIVERY);
        $listener->handle(new AsapDeliveryStatusUpdated($orderUnknown->code, 'Statut Inconnu ASAP', time(), 'Test note'));
        $orderUnknown->refresh();
        $this->assertSame(OrderStatus::IN_DELIVERY, (int) $orderUnknown->order_status_id);
        $meta = json_decode((string) $orderUnknown->meta, true);
        $this->assertSame('Statut Inconnu ASAP', $meta['asap_delivery_state'] ?? null);
        $this->assertSame(3, $this->notifCountFor($this->trackAu));
    }

    public function test_notification_dispatch_uses_constant_o1_queries_regardless_of_recipient_count(): void
    {
        Http::fake();

        // Add an explicit allow override + deny override user to verify batch RBAC parity with single-user resolution
        $overrideAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.track']);
        $viewPermId = Permission::where('guard_name', 'api')->where('name', 'orders.view')->value('id');
        $confirmPermId = Permission::where('guard_name', 'api')->where('name', 'orders.confirm')->value('id');
        $this->assertNotNull($viewPermId);
        $this->assertNotNull($confirmPermId);

        DB::table('access_permission_overrides')->insert([
            [
                'account_id' => $this->accountId,
                'account_user_id' => $overrideAu->id,
                'permission_id' => $viewPermId,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'account_id' => $this->accountId,
                'account_user_id' => $overrideAu->id,
                'permission_id' => $confirmPermId,
                'effect' => 'allow',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Verify batchAccessForAccountUsers() matches permissionNamesFor() + isAdmin() identically
        $accessService = app(AccessPermissionService::class);
        $sampleUsers = collect([...$this->allTestUsers(), $overrideAu]);
        $batched = $accessService->batchAccessForAccountUsers($this->accountId, $sampleUsers);

        foreach ($sampleUsers as $au) {
            $expectedPerms = $accessService->permissionNamesFor($au);
            sort($expectedPerms);
            $actualPerms = $batched['permissions'][(int) $au->id] ?? [];
            sort($actualPerms);

            $this->assertSame($expectedPerms, $actualPerms, "Batched permissions must match permissionNamesFor() for AU #{$au->id}");
            $this->assertSame($accessService->isAdmin($au), $batched['admins'][(int) $au->id] ?? null, "Batched isAdmin must match isAdmin() for AU #{$au->id}");
        }

        // Measure SQL query count for notifying with the baseline account users
        $order1 = $this->makeOrder(OrderStatus::IN_DELIVERY);
        $service = app(OrderNotificationService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->notifyStatusChanges([[
            'order_id' => (int) $order1->id,
            'account_id' => $this->accountId,
            'initial_status_id' => OrderStatus::IN_DELIVERY,
            'final_status_id' => OrderStatus::DELIVERED,
        ]], null);
        $queriesBaseline = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Denied orders.view override user MUST NOT receive the notification
        $this->assertSame(0, $this->notifCountFor($overrideAu));
        $this->assertSame(1, $this->notifCountFor($this->trackAu));

        // Add 20 additional eligible active AccountUsers to the same account
        $extraUsers = [];
        for ($i = 0; $i < 20; $i++) {
            $extraUsers[] = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'orders.track']);
        }

        $order2 = $this->makeOrder(OrderStatus::IN_DELIVERY);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->notifyStatusChanges([[
            'order_id' => (int) $order2->id,
            'account_id' => $this->accountId,
            'initial_status_id' => OrderStatus::IN_DELIVERY,
            'final_status_id' => OrderStatus::DELIVERED,
        ]], null);
        $queriesWith20MoreUsers = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Every one of the 20 new users must have received the bulk-inserted notification
        foreach ($extraUsers as $extraAu) {
            $this->assertSame(1, $this->notifCountFor($extraAu));
        }

        // Query count must be strictly O(1) — identical before and after adding 20 recipients!
        $this->assertSame(
            $queriesBaseline,
            $queriesWith20MoreUsers,
            "Notification dispatch must stay O(1) in SQL queries (baseline={$queriesBaseline}, +20 users={$queriesWith20MoreUsers})"
        );
        $this->assertLessThanOrEqual(
            30,
            $queriesWith20MoreUsers,
            "Expected batched notification dispatch to use <= 30 queries, used {$queriesWith20MoreUsers}"
        );
    }

    public function test_expo_push_service_reads_config_services_and_sends_bearer_token(): void
    {
        $this->assertSame('https://exp.host/--/api/v2/push/send', config('services.expo_push.url'));
        $this->assertArrayHasKey('access_token', config('services.expo_push', []));

        config([
            'services.expo_push.url' => 'https://expo-custom.example.test/push',
            'services.expo_push.access_token' => 'secret-expo-token-123',
        ]);

        Http::fake([
            'https://expo-custom.example.test/push' => Http::response([
                'data' => [['status' => 'ok']],
            ], 200),
        ]);

        $summary = app(\App\Services\Notifications\ExpoPushService::class)->sendBatch([[
            'to' => 'ExponentPushToken[cfg-test-1]',
            'title' => 'Alert',
            'body' => 'Body',
        ]]);

        $this->assertSame(['sent' => 1, 'deactivated' => 0, 'failed' => 0], $summary);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://expo-custom.example.test/push'
                && $request->hasHeader('Authorization', 'Bearer secret-expo-token-123');
        });
    }

    public function test_legacy_app_alert_senders_exclude_inactive_users_and_enforce_permissions(): void
    {
        // Account user with only orders.view (NO integrations.manage)
        $ordersOnlyAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view']);
        // Account user with integrations.manage
        $integrationsAu = $this->makeAccountUserWithPermissions(['workspace.view', 'integrations.manage']);
        // Inactive linked user despite active account_user
        $inactiveAu = $this->makeAccountUserWithPermissions(['workspace.view', 'orders.view', 'integrations.manage']);
        $inactiveAu->user()->update(['statut' => 0]);

        $store = \App\Models\WooCommerce\Store::create([
            'account_id' => $this->accountId,
            'name' => 'Alert Scope Store',
            'base_url' => 'https://alert-scope.example.test/wp-json/wc/v3',
            'consumer_key' => 'ck_alert',
            'consumer_secret' => 'cs_alert',
            'is_active' => true,
        ]);

        // 1. WooCommerce SyncAlerts requires integrations.manage and excludes inactive users
        $alerts = app(\App\Services\WooCommerce\SyncAlerts::class);
        $alerts->ordersWaitingForProducts($store, [99001]);

        $this->assertSame(1, $integrationsAu->notifications()->where('data->category', 'WooCommerce')->count());
        $this->assertSame(0, $ordersOnlyAu->notifications()->where('data->category', 'WooCommerce')->count());
        $this->assertSame(0, $inactiveAu->notifications()->where('data->category', 'WooCommerce')->count());

        // 2. AfraShippingService::alert linking to /dashboard/order/{id} requires orders.view
        $afra = app(\App\Services\AfraShippingService::class);
        $afra->alert($this->accountId, 'Afra order', 'Check order', '/dashboard/order/12345');

        $this->assertSame(1, $ordersOnlyAu->notifications()->where('data->category', 'Afra')->count());
        $this->assertSame(0, $integrationsAu->notifications()->where('data->category', 'Afra')->count());
        $this->assertSame(0, $inactiveAu->notifications()->where('data->category', 'Afra')->count());

        // 3. AfraShippingService::alert linking to carrier settings requires integrations.manage
        $afra->alert($this->accountId, 'Afra settings', 'Check Afra', '/dashboard/carrier/26/afra');

        $this->assertSame(1, $integrationsAu->notifications()->where('data->title', 'Afra settings')->count());
        $this->assertSame(0, $ordersOnlyAu->notifications()->where('data->title', 'Afra settings')->count());
        $this->assertSame(0, $inactiveAu->notifications()->where('data->title', 'Afra settings')->count());
    }
}


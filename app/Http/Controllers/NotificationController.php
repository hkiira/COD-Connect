<?php

namespace App\Http\Controllers;

use App\Models\AccountUser;
use App\Models\NotificationPreference;
use App\Models\NotificationPushToken;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Schema;

/** The dashboard & mobile notification center: list, lightweight poll, read states, preferences, and Expo push tokens. */
class NotificationController extends Controller
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $tab = $this->normalizeTab((string) ($request->query('tab') ?? $request->query('filter') ?? 'all'));
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) $request->query('per_page', self::DEFAULT_PER_PAGE)));
        $page = max(1, (int) $request->query('page', 1));

        $query = $user->notifications()->getQuery()->latest('created_at');
        $this->applyTabFilter($query, $tab);

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $items = collect($paginator->items())->map(fn (DatabaseNotification $n) => $this->formatNotification($n))->values();

        $allCount = $user->notifications()->count();
        $unreadCount = $user->unreadNotifications()->count();
        $ordersQuery = $user->notifications()->getQuery();
        $this->applyTabFilter($ordersQuery, 'orders');
        $ordersCount = $ordersQuery->count();

        $statusesQuery = $user->notifications()->getQuery();
        $this->applyTabFilter($statusesQuery, 'statuses');
        $statusesCount = $statusesQuery->count();

        return response()->json([
            'unread' => $unreadCount,
            'counts' => [
                'all' => $allCount,
                'unread' => $unreadCount,
                'orders' => $ordersCount,
                'statuses' => $statusesCount,
            ],
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
                'tab' => $tab,
            ],
        ]);
    }

    /**
     * Lightweight polling endpoint (10–15s): returns unread count, latest notification cursor,
     * and any new unread notifications around/after `since` (with a 2s overlap window to avoid
     * 1-second MySQL timestamp precision races; clients deduplicate by notification UUID).
     */
    public function poll(Request $request): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $limit = max(1, min(25, (int) $request->query('limit', 15)));
        $now = now();
        $unreadCount = $user->unreadNotifications()->count();
        $latest = $user->notifications()->latest('created_at')->first(['id', 'created_at']);

        $recent = collect();
        $baselineIds = [];
        $sinceRaw = $request->query('since');
        if (is_string($sinceRaw) && trim($sinceRaw) !== '') {
            try {
                $since = Carbon::parse($sinceRaw)
                    ->timezone(config('app.timezone'))
                    ->subSeconds(2);
                $recent = $user->unreadNotifications()
                    ->where('created_at', '>=', $since)
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (DatabaseNotification $n) => $this->formatNotification($n))
                    ->values();
            } catch (\Throwable) {
                $recent = collect();
            }
        } else {
            // Seed client deduplication across the overlap window so pre-existing unread
            // notifications created right before page load never replay as new alerts.
            $baselineIds = $user->unreadNotifications()
                ->where('created_at', '>=', $now->copy()->subSeconds(10))
                ->latest('created_at')
                ->limit(50)
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all();
            if ($latest?->id && ! in_array((string) $latest->id, $baselineIds, true)) {
                $baselineIds[] = (string) $latest->id;
            }
        }

        $hasOrderUpdates = $recent->contains(function (array $item) {
            $category = strtolower((string) ($item['category'] ?? ''));

            return in_array($category, ['orders', 'statuses', 'woocommerce'], true)
                || ! empty($item['order_id'])
                || ! empty($item['status_id']);
        });

        return response()->json([
            'unread' => $unreadCount,
            'latest_id' => $latest?->id,
            'latest_at' => $latest?->created_at?->toIso8601String(),
            'server_time' => $now->toIso8601String(),
            'baseline_ids' => $baselineIds,
            'recent' => $recent,
            'has_order_updates' => $hasOrderUpdates,
        ]);
    }

    public function markRead(string $id): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $user->notifications()->whereKey($id)->firstOrFail()->markAsRead();

        return response()->json([
            'success' => true,
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $tab = $this->normalizeTab((string) ($request->input('tab') ?? $request->query('tab') ?? 'all'));
        $query = $user->unreadNotifications()->getQuery();
        if ($tab === 'orders' || $tab === 'statuses') {
            $this->applyTabFilter($query, $tab);
        }
        $query->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    public function preferences(): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $prefs = NotificationPreference::forAccountUser((int) $user->id);
        $activePushDevices = Schema::hasTable('notification_push_tokens')
            ? NotificationPushToken::query()->where('account_user_id', $user->id)->where('is_active', true)->count()
            : 0;

        return response()->json([
            'data' => $prefs,
            'meta' => [
                'active_push_devices' => $activePushDevices,
            ],
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'order_created_external' => 'sometimes|boolean',
            'order_status_confirmed' => 'sometimes|boolean',
            'order_status_delivered' => 'sometimes|boolean',
            'order_status_cancelled' => 'sometimes|boolean',
            'order_status_in_trouble' => 'sometimes|boolean',
            'sound_enabled' => 'sometimes|boolean',
            'browser_desktop_enabled' => 'sometimes|boolean',
            'mobile_push_enabled' => 'sometimes|boolean',
            'locale' => 'sometimes|string|in:fr,en,ar',
        ]);

        $record = NotificationPreference::query()->updateOrCreate(
            ['account_user_id' => $user->id],
            $validated
        );

        return response()->json([
            'success' => true,
            'data' => NotificationPreference::normalize($record->fresh()),
        ]);
    }

    public function registerPushToken(Request $request): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'token' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (! is_string($value) || ! NotificationPushToken::isValidExpoToken($value)) {
                        $fail('Invalid Expo push token format.');
                    }
                },
            ],
            'platform' => 'nullable|string|in:android,ios,web',
            'device_name' => 'nullable|string|max:120',
            'locale' => 'nullable|string|in:fr,en,ar',
        ]);

        $token = trim((string) $validated['token']);

        // A physical device token always belongs to the most recently signed-in account_user on that device.
        $record = NotificationPushToken::query()->updateOrCreate(
            ['token' => $token],
            [
                'account_user_id' => $user->id,
                'platform' => $validated['platform'] ?? null,
                'device_name' => $validated['device_name'] ?? null,
                'is_active' => true,
                'last_used_at' => now(),
            ]
        );

        if (! empty($validated['locale']) && Schema::hasTable('notification_preferences')) {
            NotificationPreference::query()->updateOrCreate(
                ['account_user_id' => $user->id],
                ['locale' => $validated['locale']]
            );
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $record->id,
                'platform' => $record->platform,
                'is_active' => (bool) $record->is_active,
            ],
        ]);
    }

    public function unregisterPushToken(Request $request): JsonResponse
    {
        $user = $this->currentAccountUser();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'token' => 'required|string|max:255',
        ]);

        // Deactivate across all account memberships belonging to the same authenticated User so
        // switching from Account A -> Account B (with push disabled) never leaks Account A pushes.
        $membershipIds = AccountUser::query()
            ->where('user_id', $user->user_id)
            ->pluck('id')
            ->all();

        NotificationPushToken::query()
            ->whereIn('account_user_id', $membershipIds !== [] ? $membershipIds : [$user->id])
            ->where('token', trim((string) $validated['token']))
            ->update(['is_active' => false]);

        return response()->json(['success' => true]);
    }

    private function currentAccountUser(): ?AccountUser
    {
        return getAccountUser();
    }

    private function normalizeTab(string $tab): string
    {
        return in_array($tab, ['all', 'unread', 'orders', 'statuses'], true) ? $tab : 'all';
    }

    private function applyTabFilter(Builder $query, string $tab): void
    {
        if ($tab === 'unread') {
            $query->whereNull('read_at');

            return;
        }

        if ($tab === 'orders') {
            $query->where(function (Builder $q) {
                $q->where('data->category', 'orders')
                    ->orWhere('data->type', 'order_created_external')
                    ->orWhere('data->type', 'order')
                    ->orWhere('data->category', 'WooCommerce');
            });

            return;
        }

        if ($tab === 'statuses') {
            $query->where(function (Builder $q) {
                $q->where('data->category', 'statuses')
                    ->orWhereIn('data->type', [
                        'order_status_confirmed',
                        'order_status_delivered',
                        'order_status_cancelled',
                        'order_status_in_trouble',
                    ]);
            });
        }
    }

    /** @return array<string, mixed> */
    private function formatNotification(DatabaseNotification $n): array
    {
        $data = is_array($n->data) ? $n->data : [];

        return [
            'id' => $n->id,
            'created_at' => $n->created_at?->toIso8601String(),
            'read_at' => $n->read_at?->toIso8601String(),
            ...$data,
        ];
    }
}

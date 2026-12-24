<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class NotificationPreference extends Model
{
    public const EVENT_ORDER_CREATED_EXTERNAL = 'order_created_external';
    public const EVENT_STATUS_CONFIRMED = 'order_status_confirmed';
    public const EVENT_STATUS_DELIVERED = 'order_status_delivered';
    public const EVENT_STATUS_CANCELLED = 'order_status_cancelled';
    public const EVENT_STATUS_IN_TROUBLE = 'order_status_in_trouble';

    public const DEFAULTS = [
        'order_created_external' => true,
        'order_status_confirmed' => true,
        'order_status_delivered' => true,
        'order_status_cancelled' => true,
        'order_status_in_trouble' => true,
        'sound_enabled' => true,
        'browser_desktop_enabled' => false,
        'mobile_push_enabled' => true,
        'locale' => 'fr',
    ];

    public const BOOLEAN_KEYS = [
        'order_created_external',
        'order_status_confirmed',
        'order_status_delivered',
        'order_status_cancelled',
        'order_status_in_trouble',
        'sound_enabled',
        'browser_desktop_enabled',
        'mobile_push_enabled',
    ];

    protected $table = 'notification_preferences';

    protected $fillable = [
        'account_user_id',
        'order_created_external',
        'order_status_confirmed',
        'order_status_delivered',
        'order_status_cancelled',
        'order_status_in_trouble',
        'sound_enabled',
        'browser_desktop_enabled',
        'mobile_push_enabled',
        'locale',
    ];

    protected $casts = [
        'account_user_id' => 'integer',
        'order_created_external' => 'boolean',
        'order_status_confirmed' => 'boolean',
        'order_status_delivered' => 'boolean',
        'order_status_cancelled' => 'boolean',
        'order_status_in_trouble' => 'boolean',
        'sound_enabled' => 'boolean',
        'browser_desktop_enabled' => 'boolean',
        'mobile_push_enabled' => 'boolean',
    ];

    public function accountUser()
    {
        return $this->belongsTo(AccountUser::class);
    }

    /** @return array<string, mixed> */
    public static function forAccountUser(int $accountUserId): array
    {
        if (! Schema::hasTable('notification_preferences')) {
            return self::DEFAULTS;
        }

        $record = static::query()->where('account_user_id', $accountUserId)->first();

        return self::normalize($record);
    }

    /**
     * Batch-loads normalized preferences for multiple account users in a single query.
     *
     * @param  int[]  $accountUserIds
     * @return array<int, array<string, mixed>>
     */
    public static function mapForAccountUsers(array $accountUserIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $accountUserIds)));
        $map = [];
        foreach ($ids as $id) {
            $map[$id] = self::DEFAULTS;
        }

        if ($ids === [] || ! Schema::hasTable('notification_preferences')) {
            return $map;
        }

        $rows = static::query()->whereIn('account_user_id', $ids)->get();
        foreach ($rows as $row) {
            $map[(int) $row->account_user_id] = self::normalize($row);
        }

        return $map;
    }

    /** @return array<string, mixed> */
    public static function normalize(?self $record): array
    {
        if (! $record) {
            return self::DEFAULTS;
        }

        $result = self::DEFAULTS;
        foreach (self::BOOLEAN_KEYS as $key) {
            $result[$key] = (bool) $record->{$key};
        }
        $locale = (string) ($record->locale ?: 'fr');
        $result['locale'] = in_array($locale, ['fr', 'en', 'ar'], true) ? $locale : 'fr';

        return $result;
    }

    /** @param array<string, mixed> $prefs */
    public static function isEventEnabled(array $prefs, string $eventType): bool
    {
        if (! array_key_exists($eventType, self::DEFAULTS)) {
            return true;
        }

        return (bool) ($prefs[$eventType] ?? self::DEFAULTS[$eventType]);
    }
}

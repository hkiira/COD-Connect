<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationPushToken extends Model
{
    protected $table = 'notification_push_tokens';

    protected $fillable = [
        'account_user_id',
        'token',
        'platform',
        'device_name',
        'is_active',
        'last_used_at',
    ];

    protected $casts = [
        'account_user_id' => 'integer',
        'is_active' => 'boolean',
        'last_used_at' => 'datetime',
    ];

    public function accountUser()
    {
        return $this->belongsTo(AccountUser::class);
    }

    public static function isValidExpoToken(string $token): bool
    {
        return (bool) preg_match('/^(ExponentPushToken|ExpoPushToken)\[[^\]]+\]$/', trim($token));
    }
}

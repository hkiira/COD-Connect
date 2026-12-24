<?php

use Illuminate\Support\Facades\Auth;

if (!function_exists('formatPhoneNumber')) {
    function formatPhoneNumber($phone)
    {
        // Remove all non-numeric characters (spaces, dashes, plus signs, etc.)
        $phone = preg_replace('/[^0-9]/', '', (string) $phone);

        // Handle Moroccan country code (00212 / 212) including optional trunk 0
        if (str_starts_with($phone, '002120') && strlen($phone) === 14) {
            $phone = '0' . substr($phone, 6);
        } elseif (str_starts_with($phone, '00212')) {
            $phone = '0' . substr($phone, 5);
        } elseif (str_starts_with($phone, '2120') && strlen($phone) === 13) {
            $phone = '0' . substr($phone, 4);
        } elseif (str_starts_with($phone, '212')) {
            $phone = '0' . substr($phone, 3);
        }

        // If it's 9 digits and starts with 5, 6, 7, or 8, prepend 0
        if (strlen($phone) === 9 && in_array($phone[0], ['5', '6', '7', '8'])) {
            $phone = '0' . $phone;
        }

        return $phone;
    }
}

if (!function_exists('forgetAccountUserCache')) {
    function forgetAccountUserCache(): void
    {
        if (app()->bound('request')) {
            $req = request();
            if ($req instanceof \Illuminate\Http\Request) {
                $req->attributes->remove('_cached_account_user');
            }
        }
    }
}

function getAccountUser()
{
    $user = Auth::user() ?? (Auth::guard('api')->check() ? Auth::guard('api')->user() : null);
    $pinnedAccountId = class_exists(\App\Support\AccountContext::class) ? \App\Support\AccountContext::id() : null;

    $req = (app()->bound('request') && request() instanceof \Illuminate\Http\Request) ? request() : null;
    $cacheKey = null;
    if ($req) {
        $connection = class_exists(\Illuminate\Support\Facades\DB::class) ? \Illuminate\Support\Facades\DB::getDefaultConnection() : 'default';
        $cacheKey = ($user ? (string) $user->getAuthIdentifier() : 'guest') . ':' . ($pinnedAccountId ?? 'none') . ':' . $connection;
        $cached = $req->attributes->get('_cached_account_user');
        if (is_array($cached) && ($cached['key'] ?? null) === $cacheKey) {
            return $cached['value'];
        }
    }

    $result = null;
    if ($user) {
        if ($pinnedAccountId) {
            $result = $user->accountUsers()->where('account_id', $pinnedAccountId)->first();
        }
        if (!$result) {
            $result = $user->accountUsers()->first();
        }
    }

    if (!$result && $pinnedAccountId) {
        $result = \App\Models\AccountUser::where('account_id', $pinnedAccountId)->where('statut', 1)->first()
            ?? \App\Models\AccountUser::where('account_id', $pinnedAccountId)->first();
    }

    if ($req && $cacheKey !== null) {
        $req->attributes->set('_cached_account_user', ['key' => $cacheKey, 'value' => $result]);
    }

    return $result;
}
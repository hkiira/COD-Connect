<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Maps a raw/localized city string (FR, AR, Darija, typo) to a canonical cities.id.
 * Global rows have account_id = null; account-specific rows override global ones.
 */
class CityAlias extends Model
{
    protected $table = 'city_aliases';

    protected $fillable = [
        'account_id',
        'city_id',
        'alias',
        'normalized_alias',
        'locale',
    ];

    protected $casts = [
        'account_id' => 'integer',
        'city_id' => 'integer',
    ];

    public function city()
    {
        return $this->belongsTo(City::class, 'city_id');
    }

    public function scopeVisibleTo($query, ?int $accountId)
    {
        return $query->where(function ($q) use ($accountId) {
            $q->whereNull('account_id');
            if ($accountId !== null) {
                $q->orWhere('account_id', $accountId);
            }
        });
    }
}

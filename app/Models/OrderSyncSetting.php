<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderSyncSetting extends Model
{
    protected $fillable = [
        'account_id',
        'enabled',
        'carrier_id',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'carrier_id' => 'integer',
    ];

    public function carrier()
    {
        return $this->belongsTo(Carrier::class);
    }
}

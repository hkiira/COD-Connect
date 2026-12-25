<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderSyncSetting extends Model
{
    protected $fillable = [
        'account_id',
        'enabled',
        'carrier_id',
        'last_run_at',
        'last_status',
        'last_failed_at',
        'last_error',
        'last_order_id',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'carrier_id' => 'integer',
        'last_run_at' => 'datetime',
        'last_failed_at' => 'datetime',
        'last_order_id' => 'integer',
    ];

    public function carrier()
    {
        return $this->belongsTo(Carrier::class);
    }
}

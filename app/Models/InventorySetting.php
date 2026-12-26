<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventorySetting extends Model
{
    protected $table = 'inventory_settings';

    protected $fillable = [
        'account_id',
        'block_negative_stock',
        'allow_negative_stock_override',
        'default_low_stock_threshold',
    ];

    protected $casts = [
        'account_id' => 'integer',
        'block_negative_stock' => 'boolean',
        'allow_negative_stock_override' => 'boolean',
        'default_low_stock_threshold' => 'integer',
    ];
}

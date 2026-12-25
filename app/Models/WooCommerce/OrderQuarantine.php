<?php

namespace App\Models\WooCommerce;

use App\Models\City;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

/**
 * Holds WooCommerce orders that could not be imported automatically
 * (e.g. unmapped city or partial item match) until an operator resolves them.
 */
class OrderQuarantine extends Model
{
    use BelongsToAccount;

    public const REASON_NEEDS_CITY_MAPPING = 'needs_city_mapping';
    public const REASON_PARTIAL_ITEMS = 'partial_items';

    protected $table = 'woocommerce_order_quarantines';

    protected $fillable = [
        'store_id',
        'account_id',
        'wc_order_id',
        'reason',
        'raw_city',
        'customer_name',
        'customer_phone',
        'total',
        'currency',
        'payload',
        'resolved_city_id',
        'resolved_at',
    ];

    protected $casts = [
        'store_id' => 'integer',
        'account_id' => 'integer',
        'wc_order_id' => 'integer',
        'total' => 'decimal:2',
        'payload' => 'array',
        'resolved_city_id' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function store()
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    public function resolvedCity()
    {
        return $this->belongsTo(City::class, 'resolved_city_id');
    }
}

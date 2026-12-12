<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderImportRow extends Model
{
    public const STATUS_UNPREPARED = 'unprepared';
    public const STATUS_READY = 'ready';
    public const STATUS_CREATED = 'created';
    public const STATUS_ERROR = 'error';
    public const STATUS_DUPLICATE = 'duplicate';

    protected $fillable = [
        'batch_id',
        'row_number',
        'external_id',
        'raw_data',
        'normalized_data',
        'product_id',
        'product_variation_attribute_id',
        'city_id',
        'quantity',
        'price',
        'status',
        'errors',
        'order_id',
    ];

    protected $casts = [
        'raw_data' => 'array',
        'normalized_data' => 'array',
        'errors' => 'array',
        'price' => 'decimal:2',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(OrderImportBatch::class, 'batch_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variation(): BelongsTo
    {
        return $this->belongsTo(ProductVariationAttribute::class, 'product_variation_attribute_id');
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

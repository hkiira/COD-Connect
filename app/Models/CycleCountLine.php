<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CycleCountLine extends Model
{
    protected $table = 'cycle_count_lines';

    protected $fillable = [
        'session_id',
        'account_id',
        'product_variation_attribute_id',
        'warehouse_pva_id',
        'expected_quantity',
        'counted_quantity',
        'variance_quantity',
        'unit_cost',
        'cost_source',
        'variance_value',
        'reason',
        'counted_by',
        'counted_at',
        'posted_delta',
        'stock_before_post',
        'stock_after_post',
    ];

    protected $casts = [
        'expected_quantity' => 'decimal:2',
        'counted_quantity' => 'decimal:2',
        'variance_quantity' => 'decimal:2',
        'unit_cost' => 'decimal:4',
        'variance_value' => 'decimal:2',
        'counted_at' => 'datetime',
        'posted_delta' => 'decimal:2',
        'stock_before_post' => 'decimal:2',
        'stock_after_post' => 'decimal:2',
    ];

    public function session()
    {
        return $this->belongsTo(CycleCountSession::class, 'session_id');
    }

    public function productVariationAttribute()
    {
        return $this->belongsTo(ProductVariationAttribute::class, 'product_variation_attribute_id');
    }

    public function warehousePva()
    {
        return $this->belongsTo(WarehousePva::class, 'warehouse_pva_id');
    }

    public function countedByUser()
    {
        return $this->belongsTo(AccountUser::class, 'counted_by');
    }
}

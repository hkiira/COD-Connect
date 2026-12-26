<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierPvaPriceHistory extends Model
{
    protected $table = 'supplier_pva_price_history';

    protected $fillable = [
        'account_id',
        'supplier_id',
        'product_variation_attribute_id',
        'previous_price',
        'new_price',
        'change_pct',
        'source_type',
        'source_id',
        'account_user_id',
        'notes',
    ];

    protected $casts = [
        'account_id' => 'integer',
        'supplier_id' => 'integer',
        'product_variation_attribute_id' => 'integer',
        'previous_price' => 'decimal:4',
        'new_price' => 'decimal:4',
        'change_pct' => 'decimal:2',
        'source_id' => 'integer',
        'account_user_id' => 'integer',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function productVariationAttribute()
    {
        return $this->belongsTo(ProductVariationAttribute::class, 'product_variation_attribute_id');
    }

    public function accountUser()
    {
        return $this->belongsTo(AccountUser::class, 'account_user_id');
    }
}

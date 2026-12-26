<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes; // Import the SoftDeletes trait

class SupplierOrderPva extends Model
{
    use SoftDeletes;
    protected $dates = ['deleted_at'];
    protected $table = 'supplier_order_pva';
    protected $fillable = [
        'supplier_order_id',
        'supplier_receipt_id',
        'product_variation_attribute_id',
        'receipt_id',
        'quantity',
        'expected_quantity',
        'damaged_quantity',
        'received_quantity',
        'cancelled_quantity',
        'hors_commande_quantity',
        'discrepancy_reason',
        'discrepancy_note',
        'price',
        'po_unit_price',
        'price_variance_pct',
        'account_user_id',
        'sop_type_id',
        'statut',
        'wac_before',
        'wac_after',
        'stock_before_wac',
    ];

    protected $casts = [
        'expected_quantity' => 'float',
        'damaged_quantity' => 'float',
        'po_unit_price' => 'decimal:4',
        'price_variance_pct' => 'decimal:2',
    ];

    public function supplierOrder()
    {
        return $this->belongsTo(SupplierOrder::class);
    }

    public function supplierReceipt()
    {
        return $this->belongsTo(SupplierReceipt::class);
    }

    public function productVariationAttribute()
    {
        return $this->belongsTo(ProductVariationAttribute::class, 'product_variation_attribute_id', 'id');
    }

    public function orderAllocations()
    {
        return $this->hasMany(SupplierOrderReceiptAllocation::class, 'supplier_order_pva_id');
    }

    public function receiptAllocations()
    {
        return $this->hasMany(SupplierOrderReceiptAllocation::class, 'supplier_receipt_pva_id');
    }
}

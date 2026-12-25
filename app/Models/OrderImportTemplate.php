<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderImportTemplate extends Model
{
    use BelongsToAccount;

    protected $table = 'order_import_templates';

    protected $fillable = [
        'account_id',
        'name',
        'source',
        'mapping',
        'header_mapping',
        'default_warehouse_id',
        'default_brand_source_id',
        'default_carrier_price',
        'created_by_account_user_id',
    ];

    protected $casts = [
        'account_id' => 'integer',
        'mapping' => 'array',
        'header_mapping' => 'array',
        'default_warehouse_id' => 'integer',
        'default_brand_source_id' => 'integer',
        'default_carrier_price' => 'decimal:2',
        'created_by_account_user_id' => 'integer',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'default_warehouse_id');
    }

    public function brandSource(): BelongsTo
    {
        return $this->belongsTo(BrandSource::class, 'default_brand_source_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AccountUser::class, 'created_by_account_user_id');
    }
}

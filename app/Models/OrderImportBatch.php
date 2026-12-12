<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderImportBatch extends Model
{
    use BelongsToAccount;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_READY = 'ready';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'account_id',
        'created_by_account_user_id',
        'source',
        'original_filename',
        'source_sheet',
        'headers',
        'mapping',
        'mapping_source',
        'defaults',
        'status',
    ];

    protected $casts = [
        'headers' => 'array',
        'mapping' => 'array',
        'defaults' => 'array',
    ];

    public function rows(): HasMany
    {
        return $this->hasMany(OrderImportRow::class, 'batch_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AccountUser::class, 'created_by_account_user_id');
    }
}

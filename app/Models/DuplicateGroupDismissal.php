<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

class DuplicateGroupDismissal extends Model
{
    use BelongsToAccount;

    protected $table = 'duplicate_group_dismissals';

    protected $fillable = [
        'account_id',
        'group_key',
        'order_signature',
        'order_ids',
        'reason',
        'dismissed_by',
        'dismissed_at',
    ];

    protected $casts = [
        'order_ids' => 'array',
        'dismissed_at' => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function dismissedBy()
    {
        return $this->belongsTo(AccountUser::class, 'dismissed_by');
    }
}

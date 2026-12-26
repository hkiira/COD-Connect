<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CycleCountSession extends Model
{
    use SoftDeletes;

    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_REVIEW = 'review';
    public const STATUS_POSTED = 'posted';
    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'cycle_count_sessions';

    protected $fillable = [
        'account_id',
        'code',
        'warehouse_id',
        'operational_warehouse_id',
        'scope_type',
        'scope_filters',
        'status',
        'notes',
        'started_by',
        'started_at',
        'approved_by',
        'approved_at',
        'cancelled_by',
        'cancelled_at',
        'posted_mouvement_in_id',
        'posted_mouvement_out_id',
        'total_items',
        'counted_items',
        'variance_items',
        'net_variance_qty',
        'variance_value',
    ];

    protected $casts = [
        'scope_filters' => 'array',
        'started_at' => 'datetime',
        'approved_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'total_items' => 'integer',
        'counted_items' => 'integer',
        'variance_items' => 'integer',
        'net_variance_qty' => 'decimal:2',
        'variance_value' => 'decimal:2',
    ];

    public function lines()
    {
        return $this->hasMany(CycleCountLine::class, 'session_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function operationalWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'operational_warehouse_id');
    }

    public function startedByUser()
    {
        return $this->belongsTo(AccountUser::class, 'started_by');
    }

    public function approvedByUser()
    {
        return $this->belongsTo(AccountUser::class, 'approved_by');
    }

    public function cancelledByUser()
    {
        return $this->belongsTo(AccountUser::class, 'cancelled_by');
    }

    public function postedMouvementIn()
    {
        return $this->belongsTo(Mouvement::class, 'posted_mouvement_in_id');
    }

    public function postedMouvementOut()
    {
        return $this->belongsTo(Mouvement::class, 'posted_mouvement_out_id');
    }
}

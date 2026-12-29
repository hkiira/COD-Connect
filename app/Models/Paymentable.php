<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Paymentable extends Model
{
    protected $table = 'paymentables';
    use HasFactory;
    protected $fillable = [
        'account_user_id',
        'paymentable_id',
        'paymentable_type',
        'payment_id',
        'amount',
        'base_amount',
        'is_manual_override',
        'commission',
        'compensationable_id',
        'created_at',
        'updated_at',
        'statut',
        'line_type',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'base_amount' => 'decimal:2',
        'is_manual_override' => 'boolean',
        'commission' => 'decimal:2',
    ];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function compensationable()
    {
        return $this->belongsTo(Compensationable::class);
    }
    public function accountUserOrderStatus()
    {
        return $this->belongsTo(AccountUserOrderStatus::class, 'paymentable_id', 'id');
    }

    public function accountUser()
    {
        return $this->belongsTo(AccountUser::class);
    }

    // Define the morphTo relationship
    public function paymentable()
    {
        return $this->morphTo()->morphWith([
            AccountUserOrderStatus::class => ['order'],
            OrderComment::class => ['order'],
        ]);
    }

    public function getLineAmountAttribute($value)
    {
        return $this->commission;
    }
}

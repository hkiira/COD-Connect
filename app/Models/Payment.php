<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes; // Import the SoftDeletes trait

class Payment extends Model
{
    use SoftDeletes;
    protected $dates = ['deleted_at'];

    protected $fillable = [
        'id',
        'code',
        'description',
        'payment_id',
        'date_debut',
        'date_end',
        'payment_method_id',
        'account_user_id',
        'created_at',
        'updated_at',
        'statut',
        'payment_type',
        'payee_type',
        'payee_id',
        'batch_code',
        'settlement_amount',
        'settlement_reference',
        'event_type',
    ];

    protected $casts = [
        'date_debut' => 'date:Y-m-d',
        'date_end' => 'date:Y-m-d',
        'settlement_amount' => 'decimal:2',
    ];
    public function parentPayment()
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
    // Relation avec les payments enfants
    public function childPayments()
    {
        return $this->hasMany(Payment::class, 'payment_id');
    }

    public function settlements()
    {
        return $this->childPayments()->where('payment_type', 'settlement');
    }

    public function ledgerTransactions()
    {
        return $this->morphMany(Transaction::class, 'transaction');
    }

    public function auditEvents()
    {
        return $this->childPayments()->where('payment_type', 'audit');
    }
    public function paymentables()
    {
        return $this->hasMany(Paymentable::class, 'payment_id');
    }
    public function accountUser()
    {
        return $this->belongsTo(AccountUser::class);
    }

    public function payee()
    {
        return $this->morphTo(__FUNCTION__, 'payee_type', 'payee_id')->morphWith([
            AccountUser::class => ['user'], AccountCarrier::class => ['carrier'],
        ]);
    }

    public function scopeRoot($query)
    {
        return $query->whereNull('payment_id');
    }

    public function scopeDocuments($query)
    {
        return $query->whereNull('payment_id')->where(function ($query) {
            $query->whereNull('payment_type')
                ->orWhereNotIn('payment_type', ['settlement', 'audit']);
        });
    }
    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }
    public function orderPvas()
    {
        return $this->morphedByMany(OrderPva::class, 'paymentable');
    }

    public function orders()
    {
        return $this->morphedByMany(Order::class, 'paymentable');
    }

    public function accountUserOrderStatus()
    {
        return $this->morphedByMany(AccountUserOrderStatus::class, 'paymentable');
    }
}

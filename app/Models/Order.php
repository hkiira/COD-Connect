<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use SoftDeletes;
    use BelongsToAccount;
    protected $dates = ['deleted_at'];

    protected $fillable = [
        'code',
        'meta',
        'shipping_code',
        'customer_id',
        'payment_type_id',
        'warehouse_id',
        'payment_method_id',
        'brand_source_id',
        'pickup_id',
        'order_status_id',
        'invoice_id',
        'shipment_id',
        'offerable_variation_id',
        'adresse',
        'carrier_price',
        'real_carrier_price',
        'created_at',
        'updated_at',
        'note',
        'city_id',
        'account_id',
        'order_id',
        'type', // sale | return | exchange (was silently dropped, every order was stored as a sale)
        'discount',
        'sync'
    ];

    // assigned_to, callback_at, claimed_*, restocked_at and exhausted_at are set by the workspace endpoints/services only, never from a request payload
    protected $casts = [
        'assigned_at' => 'datetime',
        'callback_at' => 'datetime',
        'claimed_until' => 'datetime',
        'restocked_at' => 'datetime',
        'exhausted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // a callback and a focus-mode claim belong to the status they were set in (only written when there is one)
        static::saving(function (Order $order) {
            if ($order->exists && $order->isDirty('order_status_id')) {
                $previousStatus = (int) $order->getRawOriginal('order_status_id');
                $nextStatus = (int) $order->order_status_id;

                if (! $order->isDirty('callback_at') && $order->getRawOriginal('callback_at') !== null) {
                    $order->callback_at = null;
                }
                if ($order->getRawOriginal('claimed_by') !== null) {
                    $order->claimed_by = null;
                    $order->claimed_until = null;
                }
                if (! $order->isDirty('restocked_at')
                    && $order->getRawOriginal('restocked_at') !== null
                    && in_array($nextStatus, [
                        \App\Support\Orders\OrderStatus::CONFIRMED,
                        \App\Support\Orders\OrderStatus::CANCELLED,
                        \App\Support\Orders\OrderStatus::DELIVERED,
                        \App\Support\Orders\OrderStatus::PAID,
                    ], true)) {
                    $order->restocked_at = null;
                }
                if (! $order->isDirty('exhausted_at')
                    && $order->getRawOriginal('exhausted_at') !== null
                    && $previousStatus === \App\Support\Orders\OrderStatus::ABANDONED
                    && in_array($nextStatus, [
                        \App\Support\Orders\OrderStatus::CONFIRMED,
                        \App\Support\Orders\OrderStatus::PENDING,
                    ], true)) {
                    $order->exhausted_at = null;
                }
            }
        });
    }

    // Relation avec la commande parente (si applicable)
    public function parentOrder()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
    // Relation avec les commandes enfants
    public function childOrders()
    {
        return $this->hasMany(Order::class, 'order_id');
    }
    public function city()
    {
        return $this->belongsTo(City::class);
    }
    public function paymentType()
    {
        return $this->belongsTo(PaymentType::class);
    }
    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }
    public function offerableVariation()
    {
        return $this->belongsTo(OfferableVariation::class);
    }
    public function brandSource()
    {
        return $this->belongsTo(BrandSource::class);
    }
    public function pickup()
    {
        return $this->belongsTo(Pickup::class);
    }
    public function orderStatus()
    {
        return $this->belongsTo(OrderStatus::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
    public function shipment()
    {
        return $this->belongsTo(Shipment::class);
    }

    public function orderPvas()
    {
        return $this->hasMany(OrderPva::class);
    }

    public function activeOrderPvas()
    {
        return $this->hasMany(OrderPva::class)
            ->whereNotIn('order_status_id', [2, 3])
            ->where('quantity', '>', 0);
    }
    public function inactiveOrderPvas()
    {
        return $this->hasMany(OrderPva::class)->whereIn('order_status_id', [2, 3]);
    }
    public function accountUserOrderStatus()
    {
        return $this->hasMany(AccountUserOrderStatus::class);
    }
    public function orderStatuses()
    {
        return $this->belongsToMany(OrderStatus::class, 'account_user_order_status');
    }
    public function accountUsers()
    {
        return $this->belongsToMany(AccountUser::class, 'account_user_order_status');
    }
    public function userCreated()
    {
        return $this->belongsToMany(AccountUser::class, 'account_user_order_status')
            ->wherePivotIn('order_status_id', [1, 4])
            ->withPivot('id', 'order_status_id');
    }
    public function comments()
    {
        return $this->belongsToMany(Comment::class, 'order_comment')
            ->orderByPivot('created_at', 'desc')
            ->withPivot('order_status_id', 'account_user_id', 'title');
    }

    public function review()
    {
        return $this->hasOne(Review::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function payments()
    {
        return $this->morphToMany(Payment::class, 'paymentable');
    }
    public function account()
    {
        return $this->belongsTo(Account::class);
    }
    public function activePhones()
    {
        return $this->morphToMany(Phone::class, 'phoneable')
            ->wherePivot('statut', 1);
    }
    public function images()
    {
        return $this->morphToMany(Image::class, 'imageable');
    }
    public function activeAddresses()
    {
        return $this->morphToMany(Address::class, 'addressable')
            ->wherePivot('statut', 1);
    }

    public function phones()
    {
        return $this->morphToMany(Phone::class, 'phoneable');
    }
    public function addresses()
    {
        return $this->morphToMany(Address::class, 'addressable');
    }

    public function productVariationAttributes()
    {
        return $this->belongsToMany(ProductVariationAttribute::class, 'order_pva')
            ->withPivot('order_status_id', 'price', 'quantity', 'realprice', 'quantity');
    }


    public function activePvas()
    {
        return $this->belongsToMany(ProductVariationAttribute::class, 'order_pva')
            ->withPivot('id', 'order_status_id', 'price', 'quantity', 'damaged_quantity', 'realprice', 'initial_price', 'discount')
            ->wherePivotNotIn('order_status_id', [2, 3])
            ->wherePivot('quantity', '>', 0)
            ->wherePivotNull('deleted_at');
    }

    public function inactivePvas()
    {
        return $this->belongsToMany(ProductVariationAttribute::class, 'order_pva')
            ->withPivot('id', 'order_status_id', 'price', 'quantity', 'realprice', 'initial_price', 'discount')
            ->wherePivotIn('order_status_id', [2, 3]);
    }

    public function orderComments()
    {
        return $this->hasMany(OrderComment::class);
    }
    public function lastOrderComments()
    {
        return $this->hasMany(OrderComment::class)
            ->orderBy('created_at', 'Desc');
    }
    public function StatusOrderComments()
    {
        return $this->belongsToMany(OrderStatus::class, 'order_comments');
    }

    public function calculateActivePvasTotalValue()
    {
        return $this->activePvas->sum(function ($pva) {
            return $pva->pivot->price * $pva->pivot->quantity;
        });
    }
    public function calculateActivePvasQte()
    {
        return $this->activePvas->sum(function ($pva) {
            return $pva->pivot->quantity;
        });
    }

    public function orderPvaTtitle()
    {
        return $this->activePvas->map(function ($pva) {
            $product = ["product" => $pva->product->title];
            $product['attributes'] = $pva->variationAttribute->childVariationAttributes->map(function ($child) {
                return $child->attribute->title;
            })->toArray();
            return $product;
        });
    }

    public function reviewAnswers()
    {
        return $this->hasManyThrough(ReviewAnswer::class, Review::class);
    }

    /** The agent responsible for the order. */
    public function assignee()
    {
        return $this->belongsTo(AccountUser::class, 'assigned_to');
    }

    /** The agent who has the order open in focus mode, until claimed_until. */
    public function claimer()
    {
        return $this->belongsTo(AccountUser::class, 'claimed_by');
    }

    public function afraOperation()
    {
        return $this->hasOne(AfraOrderOperation::class);
    }

    public function woocommerceOrderLink()
    {
        return $this->hasOne(\App\Models\WooCommerce\OrderLink::class, 'order_id');
    }
}

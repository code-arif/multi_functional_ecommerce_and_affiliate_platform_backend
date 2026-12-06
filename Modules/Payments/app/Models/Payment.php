<?php

namespace Modules\Payments\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;

class Payment extends Model
{
    use HasUuid;
    protected $fillable = [
        'order_id',
        'payment_method',
        'payment_status',
        'gateway',
        'status',
        'transaction_id',
        'amount',
        'fee',
        'net',
        'currency',
        'gateway_response',
        'payment_method_details',
        'paid_at',
        'expires_at',
    ];

    protected $casts = [
        'amount'           => 'decimal:2',
        'fee'              => 'decimal:2',
        'net'              => 'decimal:2',
        'gateway_response' => 'array',
        'paid_at'          => 'datetime',
        'expires_at'       => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(\Modules\Orders\Models\Order::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}

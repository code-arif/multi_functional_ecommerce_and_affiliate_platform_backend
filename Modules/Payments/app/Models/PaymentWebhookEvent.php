<?php

namespace Modules\Payments\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;
use Modules\Orders\Models\Order;

class PaymentWebhookEvent extends Model
{
    use HasUuid;

    public const STATUS_RECEIVED  = 'received';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_IGNORED   = 'ignored';
    public const STATUS_DUPLICATE = 'duplicate';
    public const STATUS_DISPUTED  = 'disputed';
    public const STATUS_FAILED    = 'failed';

    protected $fillable = [
        'provider',
        'event_id',
        'event_type',
        'signature_valid',
        'payload',
        'status',
        'payment_id',
        'order_id',
        'error',
        'processed_at',
    ];

    protected $casts = [
        'signature_valid' => 'boolean',
        'payload'         => 'array',
        'processed_at'    => 'datetime',
    ];

    protected $hidden = [
        'id',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function scopeOfStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }
}

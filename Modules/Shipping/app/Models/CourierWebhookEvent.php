<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;

/**
 * P4.3 — one row per courier callback, written before any state change.
 *
 * `(courier_id, event_id)` is unique, so a replay is a no-op: the provider can
 * retry as often as it likes without moving the shipment twice.
 */
class CourierWebhookEvent extends Model
{
    use HasUuid;

    public const STATUS_RECEIVED  = 'received';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_IGNORED   = 'ignored';
    public const STATUS_DUPLICATE = 'duplicate';
    public const STATUS_FAILED    = 'failed';

    protected $fillable = [
        'courier_id',
        'event_id',
        'event_type',
        'signature_valid',
        'payload',
        'status',
        'shipment_id',
        'error',
        'processed_at',
    ];

    protected $casts = [
        'signature_valid' => 'boolean',
        'payload'         => 'array',
        'processed_at'    => 'datetime',
    ];

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}

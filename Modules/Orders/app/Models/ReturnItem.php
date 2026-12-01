<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;

class ReturnItem extends Model
{
    use HasUuid;

    public const QC_PENDING     = 'pending';
    public const QC_RESTOCKABLE = 'restockable';
    public const QC_DAMAGED     = 'damaged';
    public const QC_MISSING     = 'missing';

    protected $fillable = [
        'return_request_id',
        'order_item_id',
        'quantity',
        'condition_reported',
        'qc_outcome',
        'restocked_quantity',
        'unit_refund_amount',
    ];

    protected $casts = [
        'quantity'           => 'integer',
        'restocked_quantity' => 'integer',
        'unit_refund_amount' => 'decimal:2',
    ];

    public function returnRequest(): BelongsTo
    {
        return $this->belongsTo(ReturnRequest::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}

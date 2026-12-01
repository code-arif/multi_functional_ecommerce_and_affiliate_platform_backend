<?php

namespace Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;
use Modules\Orders\Models\Order;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\Shipment;
use Modules\Vendor\Models\Vendor;

class CodCollection extends Model
{
    use HasUuid;

    public const STATUS_PENDING              = 'pending';
    public const STATUS_COLLECTED_BY_COURIER = 'collected_by_courier';
    public const STATUS_REMITTED_TO_PLATFORM = 'remitted_to_platform';
    public const STATUS_SETTLED_TO_VENDOR    = 'settled_to_vendor';
    public const STATUS_REFUND_ADJUSTED      = 'refund_adjusted';

    protected $fillable = [
        'order_id',
        'vendor_id',
        'shipment_id',
        'courier_id',
        'expected_amount',
        'collected_amount',
        'courier_fee',
        'net_remittable_amount',
        'settlement_status',
        'collected_at',
        'courier_remitted_at',
        'vendor_settled_at',
        'reference_code',
        'notes',
    ];

    protected $casts = [
        'expected_amount'       => 'decimal:2',
        'collected_amount'      => 'decimal:2',
        'courier_fee'           => 'decimal:2',
        'net_remittable_amount' => 'decimal:2',
        'collected_at'          => 'datetime',
        'courier_remitted_at'   => 'datetime',
        'vendor_settled_at'     => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }
}

<?php

namespace Modules\Promotions\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\HasUuid;
use Modules\Orders\Models\OrderItem;

class FlashSaleReservation extends Model
{
    use HasUuid;

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_CONSUMED = 'consumed';

    public const STATUS_RELEASED = 'released';

    protected $fillable = [
        'flash_sale_item_id',
        'user_id',
        'cart_item_id',
        'quantity',
        'released_quantity',
        'status',
        'order_id',
        'order_item_id',
        'expires_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'released_quantity' => 'integer',
        'expires_at' => 'datetime',
    ];

    public function item()
    {
        return $this->belongsTo(FlashSaleItem::class, 'flash_sale_item_id');
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function scopeHolding($query)
    {
        return $query->whereIn('status', [self::STATUS_RESERVED, self::STATUS_CONSUMED]);
    }

    /**
     * Units still held by this reservation (claimed but not yet given back).
     */
    public function outstandingQuantity(): int
    {
        return max(0, (int) $this->quantity - (int) $this->released_quantity);
    }

    /**
     * Reservations that still hold units: some may have been partially returned.
     */
    public function scopeOutstanding($query)
    {
        return $query->holding()->whereColumn('released_quantity', '<', 'quantity');
    }
}

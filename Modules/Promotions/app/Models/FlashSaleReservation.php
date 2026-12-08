<?php

namespace Modules\Promotions\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\HasUuid;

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
        'status',
        'order_id',
        'expires_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'expires_at' => 'datetime',
    ];

    public function item()
    {
        return $this->belongsTo(FlashSaleItem::class, 'flash_sale_item_id');
    }

    public function scopeHolding($query)
    {
        return $query->whereIn('status', [self::STATUS_RESERVED, self::STATUS_CONSUMED]);
    }
}

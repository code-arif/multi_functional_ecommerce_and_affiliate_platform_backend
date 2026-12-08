<?php

namespace Modules\Promotions\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\HasUuid;
use Modules\Product\Models\Product;

class FlashSaleItem extends Model
{
    use HasUuid;

    protected $fillable = [
        'promotion_id',
        'product_id',
        'variant_id',
        'sale_price',
        'stock_pool',
        'sold_count',
        'per_user_limit',
        'is_active',
    ];

    protected $casts = [
        'sale_price' => 'decimal:2',
        'stock_pool' => 'integer',
        'sold_count' => 'integer',
        'per_user_limit' => 'integer',
        'is_active' => 'boolean',
    ];

    protected $appends = [
        'remaining',
        'is_exhausted',
    ];

    public function promotion()
    {
        return $this->belongsTo(Promotion::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function reservations()
    {
        return $this->hasMany(FlashSaleReservation::class);
    }

    public function getRemainingAttribute(): int
    {
        return max(0, (int) $this->stock_pool - (int) $this->sold_count);
    }

    public function getIsExhaustedAttribute(): bool
    {
        return $this->remaining <= 0;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}

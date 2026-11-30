<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUuid;
use Modules\Shipping\Services\ShippingService;

class ShippingRate extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $fillable = [
        'shipping_zone_id',
        'courier_id',
        'name',
        'method',
        'base_rate',
        'rate_per_kg',
        'rate_per_item',
        'free_shipping_min',
        'max_weight',
        'estimated_days_min',
        'estimated_days_max',
        'conditions',
        'is_active',
    ];

    protected $casts = [
        'base_rate'          => 'decimal:2',
        'rate_per_kg'        => 'decimal:2',
        'rate_per_item'      => 'decimal:2',
        'free_shipping_min'  => 'decimal:2',
        'max_weight'         => 'decimal:2',
        'estimated_days_min' => 'integer',
        'estimated_days_max' => 'integer',
        'conditions'         => 'array',
        'is_active'          => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeByMethod($query, string $method)
    {
        return $query->where('method', $method);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(ShippingZone::class, 'shipping_zone_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    protected static function boot(): void
    {
        parent::boot();

        static::saved(fn () => ShippingService::clearRateCache());
        static::deleted(fn () => ShippingService::clearRateCache());
    }

    /**
     * Calculate shipping cost for given weight, item count, and optional order subtotal.
     */
    public function calculateCost(float $weight = 0, int $itemCount = 1, ?float $subtotal = null): float
    {
        if ($subtotal !== null && $this->isFreeShipping($subtotal)) {
            return 0.0;
        }

        $cost = (float) $this->base_rate
            + (max(0, $weight) * (float) $this->rate_per_kg)
            + (max(0, $itemCount) * (float) $this->rate_per_item);

        return round($cost, 2);
    }

    public function isFreeShipping(float $subtotal): bool
    {
        return $this->free_shipping_min !== null && $subtotal >= (float) $this->free_shipping_min;
    }

    public function getEstimatedDeliveryText(): string
    {
        if (!$this->estimated_days_min) {
            return 'N/A';
        }
        if (!$this->estimated_days_max || $this->estimated_days_min === $this->estimated_days_max) {
            return "{$this->estimated_days_min} day(s)";
        }
        return "{$this->estimated_days_min}-{$this->estimated_days_max} day(s)";
    }
}

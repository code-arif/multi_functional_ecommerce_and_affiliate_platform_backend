<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Modules\Core\Traits\HasUuid;
use Modules\Shipping\Services\ShippingService;

class Courier extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'display_name',
        'description',
        'website',
        'tracking_url_template',
        'contact_phone',
        'contact_email',
        'supported_services',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'supported_services' => 'array',
        'is_active'          => 'boolean',
        'sort_order'         => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $courier) {
            if (empty($courier->slug)) {
                $courier->slug = Str::slug($courier->name);
            }
        });

        static::saved(fn () => ShippingService::clearRateCache());
        static::deleted(fn () => ShippingService::clearRateCache());
    }

    public function buildTrackingUrl(?string $trackingCode): ?string
    {
        if (!$this->tracking_url_template || !$trackingCode) {
            return null;
        }

        return str_replace('{tracking_number}', urlencode($trackingCode), $this->tracking_url_template);
    }
}

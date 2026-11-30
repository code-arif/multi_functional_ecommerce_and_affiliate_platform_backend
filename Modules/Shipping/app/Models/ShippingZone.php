<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Modules\Core\Traits\HasUuid;
use Modules\Shipping\Services\ShippingService;

class ShippingZone extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'countries',
        'states',
        'cities',
        'postal_codes',
        'is_active',
    ];

    protected $casts = [
        'countries'    => 'array',
        'states'       => 'array',
        'cities'       => 'array',
        'postal_codes' => 'array',
        'is_active'    => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class);
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $zone) {
            if (empty($zone->slug)) {
                $zone->slug = Str::slug($zone->name);
            }
        });

        static::saved(fn () => ShippingService::clearRateCache());
        static::deleted(fn () => ShippingService::clearRateCache());
    }

    /**
     * Check if this zone covers a given country, state, city, or postal code (case-insensitive).
     */
    public function coversLocation(
        ?string $country,
        ?string $state = null,
        ?string $city = null,
        ?string $postalCode = null
    ): bool {
        if (!empty($this->countries)) {
            if (!$country) {
                return false;
            }
            $normalizedCountries = array_map(fn ($v) => mb_strtolower(trim((string) $v)), $this->countries);
            if (!in_array(mb_strtolower(trim($country)), $normalizedCountries, true)) {
                return false;
            }
        }

        if (!empty($this->states)) {
            if (!$state) {
                return false;
            }
            $normalizedStates = array_map(fn ($v) => mb_strtolower(trim((string) $v)), $this->states);
            if (!in_array(mb_strtolower(trim($state)), $normalizedStates, true)) {
                return false;
            }
        }

        if (!empty($this->cities)) {
            if (!$city) {
                return false;
            }
            $normalizedCities = array_map(fn ($v) => mb_strtolower(trim((string) $v)), $this->cities);
            if (!in_array(mb_strtolower(trim($city)), $normalizedCities, true)) {
                return false;
            }
        }

        if (!empty($this->postal_codes) && $postalCode) {
            $needle = mb_strtolower(trim($postalCode));
            $matchedPostal = false;
            foreach ($this->postal_codes as $pattern) {
                $clean = mb_strtolower(trim((string) $pattern));
                if ($clean === $needle || (str_ends_with($clean, '*') && str_starts_with($needle, rtrim($clean, '*')))) {
                    $matchedPostal = true;
                    break;
                }
            }
            if (!$matchedPostal) {
                return false;
            }
        }

        return true;
    }
}

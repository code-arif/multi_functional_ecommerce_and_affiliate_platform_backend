<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUuid;
use Modules\Vendor\Models\Vendor;

class Warehouse extends Model
{
    use HasUuid;
    use HasFactory, SoftDeletes;

    public const TYPE_VENDOR = 'vendor_warehouse';
    public const TYPE_PLATFORM_HUB = 'platform_hub';
    public const TYPE_SORTATION_CENTER = 'sortation_center';

    protected $fillable = [
        'vendor_id',
        'name',
        'slug',
        'code',
        'fulfillment_type',
        'priority',
        'cutoff_time',
        'operating_days',
        'address_line_1',
        'address_line_2',
        'city',
        'state',
        'postal_code',
        'country',
        'latitude',
        'longitude',
        'contact_name',
        'contact_phone',
        'is_active',
        'is_default',
    ];

    protected $casts = [
        'priority'       => 'integer',
        'operating_days' => 'array',
        'latitude'       => 'decimal:7',
        'longitude'      => 'decimal:7',
        'is_active'      => 'boolean',
        'is_default'     => 'boolean',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(WarehouseStock::class);
    }

    public function inventoryLogs(): HasMany
    {
        return $this->hasMany(InventoryLog::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeDefault($query)
    {
        return $query->where('is_default', true);
    }

    public function scopeByVendor($query, $vendorId)
    {
        return $query->where('vendor_id', $vendorId);
    }

    public function scopePlatformHubs($query)
    {
        return $query->whereNull('vendor_id')
            ->orWhereIn('fulfillment_type', [self::TYPE_PLATFORM_HUB, self::TYPE_SORTATION_CENTER]);
    }

    public function getFullAddressAttribute(): string
    {
        $parts = array_filter([
            $this->address_line_1,
            $this->address_line_2,
            $this->city,
            $this->state,
            $this->postal_code,
            $this->country,
        ]);

        return implode(', ', $parts);
    }
}

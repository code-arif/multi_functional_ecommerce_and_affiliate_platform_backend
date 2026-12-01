<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Traits\HasUuid;
use Modules\Inventory\Models\Warehouse;

class OrderPackage extends Model
{
    use HasUuid;

    protected $table = 'order_packages';

    protected $fillable = [
        'order_id',
        'vendor_id',
        'warehouse_id',
        'package_number',
        'status',
        'courier_name',
        'tracking_number',
        'weight',
        'dimensions',
        'notes',
        'packed_at',
        'ready_to_ship_at',
        'shipped_at',
        'delivered_at',
        'label_printed_at',
    ];

    protected $casts = [
        'weight'           => 'decimal:2',
        'dimensions'       => 'array',
        'packed_at'        => 'datetime',
        'ready_to_ship_at' => 'datetime',
        'shipped_at'       => 'datetime',
        'delivered_at'     => 'datetime',
        'label_printed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'package_id');
    }

    public function shipment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\Modules\Shipping\Models\Shipment::class, 'order_package_id');
    }

    public static function generatePackageNumber(): string
    {
        $prefix = 'PKG-' . now()->format('Y') . '-';
        $last = static::where('package_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->value('package_number');

        $seq = $last ? ((int) substr($last, -6)) + 1 : 1;

        return sprintf('%s%06d', $prefix, $seq);
    }
}

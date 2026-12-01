<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Vendor\Models\Vendor;

class WarehouseStock extends Model
{
    use HasUuid;

    protected $table = 'warehouse_stocks';

    protected $fillable = [
        'warehouse_id',
        'vendor_id',
        'product_id',
        'variant_id',
        'variant_key',
        'on_hand_quantity',
        'reserved_quantity',
        'low_stock_threshold',
        'bin_location',
    ];

    protected $casts = [
        'warehouse_id'        => 'integer',
        'vendor_id'           => 'integer',
        'product_id'          => 'integer',
        'variant_id'          => 'integer',
        'variant_key'         => 'integer',
        'on_hand_quantity'    => 'integer',
        'reserved_quantity'   => 'integer',
        'low_stock_threshold' => 'integer',
    ];

    protected $appends = ['available_quantity'];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function getAvailableQuantityAttribute(): int
    {
        return max(0, (int) $this->on_hand_quantity - (int) $this->reserved_quantity);
    }
}

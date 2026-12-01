<?php

namespace Modules\Shipping\Models;

use Modules\Inventory\Models\Warehouse;
use Modules\Orders\Models\Order;
use Modules\Vendor\Models\Vendor;
use Modules\Shipping\Models\Courier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Modules\Core\Traits\HasUuid;

class PickupRequest extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $fillable = [
        'vendor_id',
        'warehouse_id',
        'courier_id',
        'status',
        'pickup_date',
        'pickup_time_from',
        'pickup_time_to',
        'address',
        'contact_name',
        'contact_phone',
        'notes',
        'parcels',
        'reference_code',
        'scheduled_at',
        'picked_up_at',
        'cancelled_at',
    ];

    protected $casts = [
        'parcels'         => 'array',
        'pickup_date'     => 'date',
        'pickup_time_from' => 'datetime:H:i',
        'pickup_time_to'  => 'datetime:H:i',
        'scheduled_at'    => 'datetime',
        'picked_up_at'    => 'datetime',
        'cancelled_at'    => 'datetime',
    ];

    // ─── Status Constants ─────────────────────────────────────────

    const STATUS_PENDING    = 'pending';
    const STATUS_SCHEDULED  = 'scheduled';
    const STATUS_PICKED_UP  = 'picked_up';
    const STATUS_CANCELLED  = 'cancelled';
    const STATUS_FAILED     = 'failed';

    // ─── Relationships ────────────────────────────────────────────

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(
            Order::class,
            'pickup_request_orders',
            'pickup_request_id',
            'order_id'
        )->withPivot('order_package_id')->withTimestamps();
    }

    // ─── Boot ─────────────────────────────────────────────────────

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $request) {
            if (empty($request->reference_code)) {
                $request->reference_code = 'PICK-' . strtoupper(Str::random(8));
            }
        });
    }
}

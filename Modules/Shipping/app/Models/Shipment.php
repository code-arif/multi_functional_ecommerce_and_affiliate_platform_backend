<?php

namespace Modules\Shipping\Models;

use Modules\Inventory\Models\Warehouse;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderPackage;
use Modules\Vendor\Models\Vendor;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\ShippingRate;
use Modules\Shipping\Models\TrackingHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUuid;

class Shipment extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $fillable = [
        'order_id',
        'order_package_id',
        'vendor_id',
        'warehouse_id',
        'courier_id',
        'shipping_rate_id',
        'tracking_number',
        'carrier_tracking_code',
        'status',
        'method',
        'weight',
        'shipping_cost',
        'sender_name',
        'sender_phone',
        'sender_address',
        'recipient_name',
        'recipient_phone',
        'recipient_address',
        'notes',
        'meta',
        'shipped_at',
        'delivered_at',
        'delivery_otp_hash',
        'delivery_otp_sent_at',
        'delivery_otp_expires_at',
        'delivery_otp_attempts',
    ];

    protected $hidden = [
        'delivery_otp_hash',
    ];

    protected $casts = [
        'weight'        => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'meta'          => 'array',
        'shipped_at'             => 'datetime',
        'delivered_at'           => 'datetime',
        'delivery_otp_sent_at'   => 'datetime',
        'delivery_otp_expires_at'=> 'datetime',
        'delivery_otp_attempts'  => 'integer',
    ];

    // ─── Status Constants ─────────────────────────────────────────

    const STATUS_PENDING       = 'pending';
    const STATUS_PROCESSING    = 'processing';
    const STATUS_PICKED_UP     = 'picked_up';
    const STATUS_IN_TRANSIT    = 'in_transit';
    const STATUS_OUT_FOR_DELIVERY = 'out_for_delivery';
    const STATUS_DELIVERED     = 'delivered';
    const STATUS_FAILED        = 'failed';
    const STATUS_RETURNED      = 'returned';
    const STATUS_CANCELLED     = 'cancelled';

    const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_PICKED_UP,
        self::STATUS_IN_TRANSIT,
        self::STATUS_OUT_FOR_DELIVERY,
        self::STATUS_DELIVERED,
        self::STATUS_FAILED,
        self::STATUS_RETURNED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Explicit state-machine transitions to protect integrity under concurrent updates/webhooks.
     *
     * @return array<int, string>
     */
    public static function allowedNextStatuses(string $currentStatus): array
    {
        return match ($currentStatus) {
            self::STATUS_PENDING => [
                self::STATUS_PENDING,
                self::STATUS_PROCESSING,
                self::STATUS_PICKED_UP,
                self::STATUS_IN_TRANSIT,
                self::STATUS_CANCELLED,
            ],
            self::STATUS_PROCESSING => [
                self::STATUS_PROCESSING,
                self::STATUS_PICKED_UP,
                self::STATUS_IN_TRANSIT,
                self::STATUS_OUT_FOR_DELIVERY,
                // Couriers regularly skip intermediate scans and post a single terminal event.
                self::STATUS_DELIVERED,
                self::STATUS_FAILED,
                self::STATUS_RETURNED,
                self::STATUS_CANCELLED,
            ],
            self::STATUS_PICKED_UP => [
                self::STATUS_PICKED_UP,
                self::STATUS_IN_TRANSIT,
                self::STATUS_OUT_FOR_DELIVERY,
                self::STATUS_DELIVERED,
                self::STATUS_FAILED,
                self::STATUS_RETURNED,
            ],
            self::STATUS_IN_TRANSIT => [
                self::STATUS_IN_TRANSIT,
                self::STATUS_OUT_FOR_DELIVERY,
                self::STATUS_DELIVERED,
                self::STATUS_FAILED,
                self::STATUS_RETURNED,
            ],
            self::STATUS_OUT_FOR_DELIVERY => [
                self::STATUS_OUT_FOR_DELIVERY,
                self::STATUS_DELIVERED,
                self::STATUS_FAILED,
                self::STATUS_RETURNED,
            ],
            self::STATUS_FAILED => [
                self::STATUS_FAILED,
                self::STATUS_PROCESSING,
                self::STATUS_IN_TRANSIT,
                self::STATUS_OUT_FOR_DELIVERY,
                self::STATUS_DELIVERED,
                self::STATUS_RETURNED,
                self::STATUS_CANCELLED,
            ],
            self::STATUS_DELIVERED => [
                self::STATUS_DELIVERED,
                self::STATUS_RETURNED,
            ],
            self::STATUS_RETURNED => [
                self::STATUS_RETURNED,
            ],
            self::STATUS_CANCELLED => [
                self::STATUS_CANCELLED,
            ],
            default => self::STATUSES,
        };
    }

    public function canTransitionTo(string $targetStatus): bool
    {
        return in_array($targetStatus, self::allowedNextStatuses($this->status), true);
    }

    // ─── Scopes ──────────────────────────────────────────────────

    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeInTransit($query)
    {
        return $query->where('status', self::STATUS_IN_TRANSIT);
    }

    public function scopeDelivered($query)
    {
        return $query->where('status', self::STATUS_DELIVERED);
    }

    // ─── Relationships ────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderPackage(): BelongsTo
    {
        return $this->belongsTo(OrderPackage::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public function shippingRate(): BelongsTo
    {
        return $this->belongsTo(ShippingRate::class);
    }

    public function trackingHistories(): HasMany
    {
        return $this->hasMany(TrackingHistory::class);
    }

    // ─── Status Transitions ───────────────────────────────────────

    public function markAsShipped(?string $trackingNumber = null): void
    {
        $this->update([
            'status'             => self::STATUS_IN_TRANSIT,
            'tracking_number'    => $trackingNumber ?? $this->tracking_number,
            'shipped_at'         => now(),
        ]);

        $this->addTrackingEntry(self::STATUS_IN_TRANSIT, 'Shipment is in transit.');
    }

    public function markAsDelivered(): void
    {
        $this->update([
            'status'       => self::STATUS_DELIVERED,
            'delivered_at' => now(),
        ]);

        $this->addTrackingEntry(self::STATUS_DELIVERED, 'Package has been delivered.');
    }

    public function markAsFailed(string $reason): void
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'notes'  => $reason,
        ]);

        $this->addTrackingEntry(self::STATUS_FAILED, $reason);
    }

    public function addTrackingEntry(string $status, string $description, ?string $location = null): TrackingHistory
    {
        return $this->trackingHistories()->create([
            'status'      => $status,
            'description' => $description,
            'location'    => $location,
            'tracked_at'  => now(),
        ]);
    }
}

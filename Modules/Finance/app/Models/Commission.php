<?php

namespace Modules\Finance\Models;

use Modules\Orders\Models\Order;
use Modules\Vendor\Models\Vendor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;

class Commission extends Model
{
    use HasUuid;
    protected $fillable = [
        'order_id',
        'return_request_id',
        'vendor_id',
        'order_total',
        'commission_base',
        'commission_rate',
        'commission_type',
        'commission_source',
        'commission_amount',
        'net_earning',
        'reversed_amount',
        'status',
        'approved_at',
        'reversed_at',
        'reversal_notes',
        'approved_by',
    ];

    protected $casts = [
        'order_total'       => 'decimal:2',
        'commission_base'   => 'decimal:2',
        'commission_rate'   => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'net_earning'       => 'decimal:2',
        'reversed_amount'   => 'decimal:2',
        'approved_at'       => 'datetime',
        'reversed_at'       => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function returnRequest(): BelongsTo
    {
        return $this->belongsTo(\Modules\Orders\Models\ReturnRequest::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function getIsApprovedAttribute(): bool
    {
        return $this->status === 'approved';
    }

    public function getIsPendingAttribute(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Calculate the commission amount based on order total and vendor rate.
     */
    public static function calculate(float $orderTotal, float $rate, string $type = 'percentage'): float
    {
        return match ($type) {
            'percentage' => round($orderTotal * ($rate / 100), 2),
            'fixed'      => round(min($rate, $orderTotal), 2),
            default      => round($orderTotal * ($rate / 100), 2),
        };
    }
}

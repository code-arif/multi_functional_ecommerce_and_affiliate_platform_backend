<?php

namespace Modules\Orders\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Services\SequenceService;
use Modules\Core\Traits\HasUuid;
use Modules\Inventory\Models\Warehouse;
use Modules\Shipping\Models\Shipment;
use Modules\Vendor\Models\Vendor;

class ReturnRequest extends Model
{
    use HasUuid;
    use SoftDeletes;

    public const STATUS_REQUESTED             = 'requested';
    public const STATUS_VENDOR_APPROVED       = 'vendor_approved';
    public const STATUS_REJECTED              = 'rejected';
    public const STATUS_PICKUP_SCHEDULED      = 'pickup_scheduled';
    public const STATUS_IN_TRANSIT            = 'in_transit';
    public const STATUS_RECEIVED_AT_WAREHOUSE = 'received_at_warehouse';
    public const STATUS_QC_PASSED             = 'qc_passed';
    public const STATUS_QC_FAILED             = 'qc_failed';
    public const STATUS_REFUNDED              = 'refunded';
    public const STATUS_DISPUTED              = 'disputed';
    public const STATUS_CANCELLED             = 'cancelled';

    public const STATUSES = [
        self::STATUS_REQUESTED,
        self::STATUS_VENDOR_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_PICKUP_SCHEDULED,
        self::STATUS_IN_TRANSIT,
        self::STATUS_RECEIVED_AT_WAREHOUSE,
        self::STATUS_QC_PASSED,
        self::STATUS_QC_FAILED,
        self::STATUS_REFUNDED,
        self::STATUS_DISPUTED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'rma_number',
        'order_id',
        'user_id',
        'vendor_id',
        'warehouse_id',
        'status',
        'reason_code',
        'reason_details',
        'evidence_images',
        'resolution_type',
        'refund_amount',
        'refunded_amount',
        'return_shipment_id',
        'return_tracking_number',
        'vendor_notes',
        'admin_notes',
        'qc_notes',
        'inspected_by',
        'approved_at',
        'received_at',
        'inspected_at',
        'refunded_at',
        'disputed_at',
    ];

    protected $casts = [
        'evidence_images' => 'array',
        'refund_amount'   => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'approved_at'     => 'datetime',
        'received_at'     => 'datetime',
        'inspected_at'    => 'datetime',
        'refunded_at'     => 'datetime',
        'disputed_at'     => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function returnShipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'return_shipment_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReturnItem::class);
    }

    public static function generateRmaNumber(): string
    {
        $year = now()->format('Y');
        $prefix = 'RMA-' . $year . '-';
        $sequenceService = app(SequenceService::class);

        $sequence = $sequenceService->next("rma:{$year}", function () use ($prefix) {
            $last = static::withTrashed()
                ->where('rma_number', 'like', $prefix . '%')
                ->orderByDesc('id')
                ->value('rma_number');

            return SequenceService::extractTrailingNumber($last);
        });

        return $sequenceService->formatDocumentNumber($prefix, $sequence, 6);
    }
}

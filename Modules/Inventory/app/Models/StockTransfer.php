<?php

namespace Modules\Inventory\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Services\SequenceService;
use Modules\Core\Traits\HasUuid;
use Modules\Vendor\Models\Vendor;

class StockTransfer extends Model
{
    use HasUuid;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_IN_TRANSIT = 'in_transit';
    public const STATUS_RECEIVED = 'received';
    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'stock_transfers';

    protected $fillable = [
        'transfer_number',
        'vendor_id',
        'from_warehouse_id',
        'to_warehouse_id',
        'status',
        'notes',
        'dispatched_at',
        'received_at',
        'cancelled_at',
        'created_by',
        'received_by',
    ];

    protected $casts = [
        'dispatched_at' => 'datetime',
        'received_at'   => 'datetime',
        'cancelled_at'  => 'datetime',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public static function generateTransferNumber(): string
    {
        $year = now()->format('Y');
        $prefix = 'TRF-' . $year . '-';
        $sequenceService = app(SequenceService::class);

        $sequence = $sequenceService->next("transfers:{$year}", function () use ($prefix) {
            $last = static::where('transfer_number', 'like', $prefix . '%')
                ->orderByDesc('id')
                ->value('transfer_number');

            return SequenceService::extractTrailingNumber($last);
        });

        return $sequenceService->formatDocumentNumber($prefix, $sequence, 6);
    }
}

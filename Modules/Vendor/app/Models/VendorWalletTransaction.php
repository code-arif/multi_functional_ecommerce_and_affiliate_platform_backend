<?php

namespace Modules\Vendor\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\HasUuid;
use Modules\Vendor\Exceptions\ImmutableLedgerEntryException;

/**
 * Append-only wallet ledger.
 *
 * Amounts, balances and references are immutable once written. A correction is a
 * new compensating entry, not an edit. Only the payout lifecycle `status` may
 * transition (pending → completed); nothing else may change, and rows may never
 * be deleted.
 */
class VendorWalletTransaction extends Model
{
    use HasUuid;
    protected $fillable = [
        'vendor_id',
        'type',
        'amount',
        'balance_before',
        'balance_after',
        'description',
        'reference_type',
        'reference_id',
        'status',
    ];

    protected $casts = [
        'amount'         => 'decimal:2',
        'balance_before' => 'decimal:2',
        'balance_after'  => 'decimal:2',
    ];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry): void {
            $mutable = ['status', 'updated_at'];
            $changed = array_diff(array_keys($entry->getDirty()), $mutable);

            if ($changed !== []) {
                throw new ImmutableLedgerEntryException(
                    'Wallet ledger entries are append-only; cannot change: ' . implode(', ', $changed)
                );
            }
        });

        static::deleting(function (): void {
            throw new ImmutableLedgerEntryException('Wallet ledger entries cannot be deleted.');
        });
    }
}

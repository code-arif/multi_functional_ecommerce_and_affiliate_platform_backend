<?php

namespace Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;
use Modules\Payments\Models\Payment;

class PaymentReconciliationMismatch extends Model
{
    use HasUuid;

    /** A provider row our database has no payment for. */
    public const TYPE_MISSING_IN_APP = 'missing_in_app';
    /** A paid payment the provider's settlement report never mentioned. */
    public const TYPE_MISSING_AT_PROVIDER = 'missing_at_provider';
    public const TYPE_AMOUNT_MISMATCH   = 'amount_mismatch';
    public const TYPE_CURRENCY_MISMATCH = 'currency_mismatch';
    /** The same provider transaction id appears twice in one report. */
    public const TYPE_DUPLICATE_PROVIDER_ROW = 'duplicate_provider_row';

    protected $fillable = [
        'run_id',
        'type',
        'provider_transaction_id',
        'payment_id',
        'provider_amount',
        'app_amount',
        'provider_currency',
        'app_currency',
        'details',
        'resolved_at',
        'resolved_by',
        'resolution_note',
    ];

    protected $casts = [
        'provider_amount' => 'decimal:2',
        'app_amount'      => 'decimal:2',
        'details'         => 'array',
        'resolved_at'     => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(PaymentReconciliationRun::class, 'run_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }
}

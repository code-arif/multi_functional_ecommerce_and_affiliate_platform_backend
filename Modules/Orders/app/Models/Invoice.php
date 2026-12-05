<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Services\SequenceService;
use Modules\Core\Traits\HasUuid;

class Invoice extends Model
{
    use HasUuid;

    protected $fillable = [
        'invoice_number',
        'order_id',
        'subtotal',
        'shipping_charge',
        'discount_amount',
        'tax_amount',
        'total_amount',
        'status',
        'notes',
        'issued_at',
        'paid_at',
    ];

    protected $casts = [
        'subtotal'        => 'decimal:2',
        'shipping_charge' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount'      => 'decimal:2',
        'total_amount'    => 'decimal:2',
        'issued_at'       => 'datetime',
        'paid_at'         => 'datetime',
    ];

    protected static function booted(): void
    {
        // An invoice is a frozen snapshot of an order at issue time: once it
        // exists, none of the money fields (or the number/order it belongs to)
        // may be rewritten. Status transitions (issued -> paid/void) and notes
        // are the only mutable attributes.
        static::updating(function (self $invoice) {
            foreach ([
                'invoice_number', 'order_id',
                'subtotal', 'shipping_charge', 'discount_amount', 'tax_amount', 'total_amount',
                'issued_at',
            ] as $field) {
                if ($invoice->isDirty($field)) {
                    $invoice->{$field} = $invoice->getOriginal($field);
                }
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public static function generateInvoiceNumber(): string
    {
        $year = now()->format('Y');
        $prefix = config('orders.invoice_number_prefix', 'INV') . '-' . $year . '-';
        $sequenceService = app(SequenceService::class);

        $sequence = $sequenceService->next("invoices:{$year}", function () use ($prefix) {
            $last = static::where('invoice_number', 'like', $prefix . '%')
                ->orderByDesc('id')
                ->value('invoice_number');

            return SequenceService::extractTrailingNumber($last);
        });

        return $sequenceService->formatDocumentNumber($prefix, $sequence, 6);
    }
}

<?php

namespace Modules\Orders\Services;

use Modules\Orders\Models\Invoice;
use Modules\Orders\Models\Order;

class InvoiceService
{
    /**
     * Generate an invoice for an order (idempotent).
     */
    public function generateFor(Order $order): Invoice
    {
        if ($order->relationLoaded('invoice') && $order->invoice) {
            return $order->invoice;
        }

        $existing = Invoice::where('order_id', $order->id)->first();

        if ($existing) {
            return $existing;
        }

        $invoice = $order->invoice()->create([
            'invoice_number'   => Invoice::generateInvoiceNumber(),
            'subtotal'         => $order->subtotal,
            'shipping_charge'  => $order->shipping_charge,
            'discount_amount'  => $order->discount_amount,
            'tax_amount'       => $order->tax_amount,
            'total_amount'     => $order->total_amount,
            'status'           => 'issued',
            'issued_at'        => now(),
        ]);

        return $invoice->fresh();
    }

    /**
     * Keep the invoice in sync when the order status / payment changes.
     *
     * The money snapshot is frozen at issue time, so only the status and the
     * paid/voided timestamps may move here — never the amounts.
     */
    public function syncWithOrder(Order $order): void
    {
        $invoice = $order->invoice ?? $this->generateFor($order);

        $data = [];

        if ($order->payment_status === 'paid' && $invoice->status !== 'paid') {
            $data['status']  = 'paid';
            $data['paid_at'] = $order->paid_at ?? now();
        }

        if ($order->status === 'cancelled' && $invoice->status !== 'void') {
            $data['status'] = 'void';
        }

        if ($data !== []) {
            $invoice->update($data);
        }
    }

    /**
     * Render the invoice as a PDF document (DomPDF).
     */
    public function renderPdf(Invoice $invoice): \Barryvdh\DomPDF\PDF
    {
        $invoice->loadMissing('order');

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('orders::invoice', [
            'invoice' => $invoice,
            'order'   => $invoice->order,
        ])->setPaper('a4');
    }
}

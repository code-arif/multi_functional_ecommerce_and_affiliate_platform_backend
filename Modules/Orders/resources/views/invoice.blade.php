<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice {{ $invoice->invoice_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11pt; color: #222; margin: 28px; }
        h1 { font-size: 18pt; margin: 0 0 4px; }
        .muted { color: #666; font-size: 9pt; }
        .row { display: table; width: 100%; margin-bottom: 12px; }
        .col { display: table-cell; vertical-align: top; }
        table { width: 100%; border-collapse: collapse; margin-top: 14px; }
        th, td { border: 1px solid #ddd; padding: 6px 8px; }
        th { background: #f3f3f3; text-align: left; }
        .right { text-align: right; }
        .totals td { border: none; padding: 3px 8px; }
        .grand { font-weight: bold; border-top: 2px solid #222; }
        .status { display: inline-block; padding: 2px 8px; border-radius: 3px; background: #eee; font-size: 9pt; }
    </style>
</head>
<body>
    <div class="row">
        <div class="col">
            <h1>Invoice</h1>
            <div class="muted">{{ $invoice->invoice_number }}</div>
            <div class="muted">Issued {{ $invoice->issued_at?->format('d M Y, H:i') }}</div>
        </div>
        <div class="col right">
            <div class="status">{{ strtoupper($invoice->status) }}</div>
            <div class="muted" style="margin-top:6px;">Order {{ $order?->order_number }}</div>
        </div>
    </div>

    <div class="row">
        <div class="col">
            <strong>Bill to</strong><br>
            {{ $order?->shipping_name }}<br>
            {{ $order?->shipping_address_line1 }}<br>
            {{ $order?->shipping_city }}, {{ $order?->shipping_country }}<br>
            {{ $order?->shipping_phone }}
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>Description</th>
                <th class="right" style="width:90px;">Amount</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Merchandise subtotal</td>
                <td class="right">{{ number_format((float) $invoice->subtotal, 2) }}</td>
            </tr>
            <tr>
                <td>Shipping</td>
                <td class="right">{{ number_format((float) $invoice->shipping_charge, 2) }}</td>
            </tr>
            <tr>
                <td>Discount</td>
                <td class="right">-{{ number_format((float) $invoice->discount_amount, 2) }}</td>
            </tr>
            <tr>
                <td>Tax</td>
                <td class="right">{{ number_format((float) $invoice->tax_amount, 2) }}</td>
            </tr>
        </tbody>
        <tfoot>
            <tr class="grand">
                <td>Total</td>
                <td class="right">{{ number_format((float) $invoice->total_amount, 2) }}</td>
            </tr>
        </tfoot>
    </table>

    @if ($invoice->paid_at)
        <p class="muted" style="margin-top:12px;">Paid on {{ $invoice->paid_at->format('d M Y, H:i') }}.</p>
    @endif

    @if ($invoice->notes)
        <p class="muted" style="margin-top:12px;">Notes: {{ $invoice->notes }}</p>
    @endif

    <p class="muted" style="margin-top:24px;">This document is an immutable snapshot of the order at issue time. Amounts will not change.</p>
</body>
</html>
EOF
echo created
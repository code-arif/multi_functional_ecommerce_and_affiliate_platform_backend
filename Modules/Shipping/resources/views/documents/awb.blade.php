<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>AWB {{ $tracking }}</title>
    <style>
        @page { margin: 0; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8pt; color: #111; margin: 0; padding: 10pt; }
        .head { border-bottom: 2px solid #111; padding-bottom: 5pt; margin-bottom: 6pt; }
        .head td { vertical-align: top; }
        .courier { font-size: 12pt; font-weight: bold; }
        .label { font-size: 7pt; letter-spacing: 2pt; color: #555; text-transform: uppercase; }
        .tracking { font-family: DejaVu Sans Mono, monospace; font-size: 13pt; font-weight: bold; letter-spacing: 1pt;
                    border: 2px solid #111; padding: 6pt 4pt; text-align: center; margin: 6pt 0; }
        .box { border: 1px solid #bbb; padding: 5pt; margin-bottom: 5pt; }
        .box .label { margin-bottom: 2pt; }
        .big { font-size: 10pt; font-weight: bold; }
        table.meta { width: 100%; border-collapse: collapse; margin-top: 4pt; }
        table.meta td { padding: 3pt 2pt; border-top: 1px solid #ddd; font-size: 7.5pt; }
        table.meta td.k { color: #555; width: 42%; }
        .cod { border: 2px solid #111; padding: 5pt; text-align: center; margin: 5pt 0; }
        .cod .amount { font-size: 12pt; font-weight: bold; }
        .foot { margin-top: 8pt; border-top: 1px solid #ddd; padding-top: 3pt; font-size: 6pt; color: #666; }
    </style>
</head>
<body>
    <table class="head" style="width:100%;">
        <tr>
            <td>
                <div class="courier">{{ $courier_name }}</div>
                <div class="label">Shipping label</div>
            </td>
            <td style="text-align:right;">
                <div class="label">Package</div>
                <div class="big">{{ $package_index }} / {{ $package_total }}</div>
            </td>
        </tr>
    </table>

    <div class="tracking">{{ $tracking ?: 'NO TRACKING NUMBER' }}</div>

    <div class="box">
        <div class="label">Deliver to</div>
        <div class="big">{{ $recipient['name'] }}</div>
        <div>{{ $recipient['phone'] }}</div>
        <div>{{ $recipient['address'] }}</div>
    </div>

    @if ($cod_amount > 0)
        <div class="cod">
            <div class="label">Cash on delivery</div>
            <div class="amount">{{ number_format($cod_amount, 2) }} BDT</div>
        </div>
    @endif

    <table class="meta">
        <tr><td class="k">Order</td><td>{{ $order_number }}</td></tr>
        <tr><td class="k">Package</td><td>{{ $package_number ?: '—' }}</td></tr>
        <tr><td class="k">Pieces</td><td>{{ $pieces }}</td></tr>
        <tr><td class="k">Weight</td><td>{{ $weight !== null ? number_format($weight, 2) . ' kg' : '—' }}</td></tr>
        @if (is_array($dimensions) && $dimensions !== [])
            <tr>
                <td class="k">Dimensions</td>
                <td>{{ collect($dimensions)->map(fn ($v, $k) => is_scalar($v) ? "{$k} {$v}" : null)->filter()->implode(' × ') }}</td>
            </tr>
        @endif
        <tr><td class="k">From</td><td>{{ $sender['shop_name'] }}</td></tr>
        <tr><td class="k">Pickup</td><td>{{ $sender['name'] ?: $sender['address'] }}</td></tr>
    </table>

    @if ($notes)
        <div class="box" style="margin-top:5pt;">
            <div class="label">Notes</div>
            <div>{{ $notes }}</div>
        </div>
    @endif

    <div class="foot">
        Shipment {{ $shipment->uuid }} · generated {{ $generated_at->format('d M Y H:i') }}
    </div>
</body>
</html>

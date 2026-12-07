<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Packing slip {{ $order_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #222; margin: 30px; }
        h1 { font-size: 17pt; margin: 0 0 3px; }
        .muted { color: #666; font-size: 8.5pt; }
        .row { display: table; width: 100%; margin-bottom: 14px; }
        .col { display: table-cell; vertical-align: top; width: 50%; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #ddd; padding: 7px 9px; }
        th { background: #f3f3f3; text-align: left; }
        .right { text-align: right; }
        .meta { font-size: 9pt; line-height: 1.5; }
        .sign { margin-top: 36px; font-size: 9pt; color: #444; }
        .sign td { border: none; padding: 0 12px 0 0; }
        .line { border-top: 1px solid #888; display: inline-block; width: 180px; }
    </style>
</head>
<body>
    <div class="row">
        <div class="col">
            <h1>Packing Slip</h1>
            <div class="muted">{{ $sender['shop_name'] }}</div>
            <div class="muted">{{ $sender['address'] }}</div>
            <div class="muted">{{ $sender['phone'] }}</div>
        </div>
        <div class="col right meta">
            <div><strong>Order</strong> {{ $order_number }}</div>
            <div><strong>Package</strong> {{ $package_number ?: '—' }} ({{ $package_index }} of {{ $package_total }})</div>
            <div><strong>Courier</strong> {{ $courier_name }}</div>
            <div><strong>Tracking</strong> {{ $tracking ?: '—' }}</div>
        </div>
    </div>

    <div class="row">
        <div class="col meta">
            <strong>Ship to</strong><br>
            {{ $recipient['name'] }}<br>
            {{ $recipient['phone'] }}<br>
            {{ $recipient['address'] }}
        </div>
        <div class="col meta right">
            <div><strong>Pieces</strong> {{ $pieces }}</div>
            <div><strong>Weight</strong> {{ $weight !== null ? number_format($weight, 2) . ' kg' : '—' }}</div>
            @if ($cod_amount > 0)
                <div><strong>Collect</strong> {{ number_format($cod_amount, 2) }} BDT</div>
            @endif
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width:70px;">Qty</th>
                <th style="width:130px;">SKU</th>
                <th>Item</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($items as $item)
                <tr>
                    <td>{{ $item['quantity'] }}</td>
                    <td>{{ $item['sku'] ?: '—' }}</td>
                    <td>
                        {{ $item['name'] }}
                        @if ($item['variant'])
                            <div class="muted">{{ $item['variant'] }}</div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="3" class="muted">No items recorded for this package.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if ($notes)
        <p class="muted" style="margin-top:14px;">Notes: {{ $notes }}</p>
    @endif

    <table class="sign">
        <tr>
            <td>Packed by <span class="line"></span></td>
            <td>Checked by <span class="line"></span></td>
            <td class="right muted">Generated {{ $generated_at->format('d M Y, H:i') }}</td>
        </tr>
    </table>
</body>
</html>

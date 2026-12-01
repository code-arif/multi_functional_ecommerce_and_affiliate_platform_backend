@extends('emails.layouts.master')

@section('title', $title)
@section('badge', match ($context) {
    'wishlist_outreach' => 'Wishlist Update',
    'abandoned_cart_recovery' => 'Cart Reminder',
    default => 'Customer Notice',
})

@section('content')
@php
    $currency = config('ecommerce.currency_symbol', '৳');
@endphp

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
    <tr>
        <td style="padding-bottom: 10px;">
            <p style="margin: 0; font-size: 13px; font-weight: 600; color: #64748b;">
                Hello {{ $customer->name ?? 'Valued Customer' }},
            </p>
        </td>
    </tr>

    <tr>
        <td style="padding-bottom: 12px;">
            <h1 style="margin: 0; font-size: 20px; font-weight: 700; color: #0f172a; line-height: 1.35;">
                {{ $title }}
            </h1>
        </td>
    </tr>

    <tr>
        <td style="padding-bottom: 24px;">
            <p style="margin: 0; font-size: 14px; line-height: 1.65; color: #334155;">
                {!! nl2br(e($messageBody)) !!}
            </p>
        </td>
    </tr>

    @if($product)
    <tr>
        <td style="padding-bottom: 24px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #e2e8f0; border-radius: 4px; overflow: hidden; background-color: #ffffff;">
                <tr style="background-color: #f1f5f9; border-bottom: 1px solid #e2e8f0;">
                    <td colspan="2" style="padding: 10px 16px; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #334155; letter-spacing: 0.5px;">
                        {{ $context === 'abandoned_cart_recovery' ? 'Item Waiting In Your Cart' : 'Wishlisted Product Highlight' }}
                    </td>
                </tr>
                <tr>
                    <td class="data-table-label" width="38%" style="padding: 10px 16px; font-size: 13px; font-weight: 600; color: #64748b; border-bottom: 1px solid #f1f5f9; background-color: #fafafa;">
                        Product
                    </td>
                    <td class="data-table-value" width="62%" style="padding: 10px 16px; font-size: 13px; font-weight: 700; color: #0f172a; border-bottom: 1px solid #f1f5f9;">
                        {{ $product->name }}
                    </td>
                </tr>
                <tr>
                    <td class="data-table-label" style="padding: 10px 16px; font-size: 13px; font-weight: 600; color: #64748b; border-bottom: 1px solid #f1f5f9; background-color: #fafafa;">
                        Current Price
                    </td>
                    <td class="data-table-value" style="padding: 10px 16px; font-size: 13px; font-weight: 700; color: #0f172a; border-bottom: 1px solid #f1f5f9;">
                        {{ $currency }}{{ number_format((float) $product->current_price, 2) }}
                    </td>
                </tr>
                <tr>
                    <td class="data-table-label" style="padding: 10px 16px; font-size: 13px; font-weight: 600; color: #64748b; background-color: #fafafa;">
                        Seller
                    </td>
                    <td class="data-table-value" style="padding: 10px 16px; font-size: 13px; color: #334155;">
                        {{ $product->vendor?->shop_name ?? config('ecommerce.store_name', 'Platform Store') }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    @if($actionUrl)
    <tr>
        <td style="padding-bottom: 8px;">
            <a href="{{ $actionUrl }}" target="_blank" style="display: inline-block; padding: 12px 24px; background-color: #0f172a; color: #ffffff; text-decoration: none; font-size: 13px; font-weight: 700; border-radius: 4px;">
                {{ $context === 'abandoned_cart_recovery' ? 'Complete Your Order' : 'View Product' }}
            </a>
        </td>
    </tr>
    @endif
</table>
@endsection

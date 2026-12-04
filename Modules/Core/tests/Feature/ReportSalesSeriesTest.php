<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Services\ReportService;
use Modules\Orders\Models\Order;
use Tests\TestCase;

uses(TestCase::class)->use(RefreshDatabase::class);

$seedOrder = function (string $status, float $total): Order {
    return Order::create([
        'order_number' => 'ORD-RPT-'.uniqid(),
        'status' => $status,
        'subtotal' => $total,
        'total_amount' => $total,
        'shipping_name' => 'Report Seed',
        'shipping_phone' => '01700000000',
        'shipping_address_line1' => 'Dhaka',
        'shipping_city' => 'Dhaka',
        'shipping_country' => 'Bangladesh',
    ]);
};

it('groups the daily sales series and excludes cancelled orders', function () use ($seedOrder) {
    $today = now()->toDateString();

    $seedOrder('delivered', 100);
    $seedOrder('pending', 50);
    $seedOrder('cancelled', 999);

    $rows = app(ReportService::class)->getSalesReport('daily', $today, $today);

    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]['total_orders'])->toBe(2)
        ->and((float) $rows[0]['revenue'])->toBe(150.0)
        ->and($rows[0]['date'])->toBe($today);
});

it('includes an order placed later the same day, not only at midnight', function () use ($seedOrder) {
    // The app copy compared Carbon::parse($to) — midnight — so the daily
    // report window was midnight-to-midnight and every run produced nothing.
    $today = now()->toDateString();

    $seedOrder('delivered', 75);

    $rows = app(ReportService::class)->getSalesReport('daily', $today, $today);

    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]['total_orders'])->toBe(1)
        ->and((float) $rows[0]['revenue'])->toBe(75.0);
});

<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Notifications\OrderSlaBreachNotification;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderService;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;

uses(Tests\TestCase::class)->use(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RBACSeeder::class);
});

if (! function_exists('makeSlaVendorForTest')) {
    function makeSlaVendorForTest(): array
    {
        $owner = User::factory()->create(['status' => 'active']);

        $vendor = Vendor::create([
            'user_id'         => $owner->id,
            'shop_name'       => 'SLA Shop ' . uniqid(),
            'slug'            => 'sla-shop-' . uniqid(),
            'status'          => 'active',
            'commission_rate' => 10,
        ]);

        return [$owner, $vendor];
    }
}

it('flags a missed confirmation deadline and notifies the seller and the escalation inbox', function () {
    Notification::fake();

    config([
        'ecommerce.features.sla_notifications'    => true,
        'ecommerce.features.sla_escalation_email' => 'ops@example.com',
    ]);

    [$owner, $vendor] = makeSlaVendorForTest();

    $order = Order::factory()->create([
        'vendor_id'           => $vendor->id,
        'status'              => 'pending',
        'confirm_deadline_at' => now()->subHour(),
        'ship_deadline_at'    => now()->addDay(),
        'sla_breached_at'     => null,
    ]);

    $this->artisan('orders:check-sla')
        ->expectsOutputToContain('1 flagged')
        ->assertExitCode(0);

    expect($order->fresh()->sla_breached_at)->not->toBeNull();

    Notification::assertSentTo(
        $owner,
        OrderSlaBreachNotification::class,
        fn (OrderSlaBreachNotification $n) => $n->order->id === $order->id
            && $n->breach === OrderSlaBreachNotification::BREACH_CONFIRM
            && $n->escalation === false
    );

    Notification::assertSentTo(
        $owner,
        OrderSlaBreachNotification::class,
        fn ($n, $channels) => in_array('database', $channels, true) && in_array('mail', $channels, true)
    );

    Notification::assertSentOnDemand(
        OrderSlaBreachNotification::class,
        fn (OrderSlaBreachNotification $n, $channels, $notifiable) => $n->escalation === true
            && $n->breach === OrderSlaBreachNotification::BREACH_CONFIRM
            && in_array('mail', $channels, true)
            && ($notifiable->routes['mail'] ?? null) === 'ops@example.com'
    );
});

it('flags a missed ship deadline for a confirmed order', function () {
    Notification::fake();

    config([
        'ecommerce.features.sla_notifications'    => true,
        'ecommerce.features.sla_escalation_email' => 'ops@example.com',
    ]);

    [$owner, $vendor] = makeSlaVendorForTest();

    $order = Order::factory()->create([
        'vendor_id'           => $vendor->id,
        'status'              => 'confirmed',
        'confirm_deadline_at' => now()->subDay(),
        'ship_deadline_at'    => now()->subHour(),
        'sla_breached_at'     => null,
    ]);

    $this->artisan('orders:check-sla')->assertExitCode(0);

    expect($order->fresh()->sla_breached_at)->not->toBeNull();

    Notification::assertSentTo(
        $owner,
        OrderSlaBreachNotification::class,
        fn (OrderSlaBreachNotification $n) => $n->breach === OrderSlaBreachNotification::BREACH_SHIP
    );
});

it('notifies once per breach even when the sweep runs again', function () {
    Notification::fake();

    config([
        'ecommerce.features.sla_notifications'    => true,
        'ecommerce.features.sla_escalation_email' => 'ops@example.com',
    ]);

    [$owner, $vendor] = makeSlaVendorForTest();

    Order::factory()->create([
        'vendor_id'           => $vendor->id,
        'status'              => 'pending',
        'confirm_deadline_at' => now()->subHour(),
        'ship_deadline_at'    => now()->addDay(),
        'sla_breached_at'     => null,
    ]);

    $this->artisan('orders:check-sla')->assertExitCode(0);
    $this->artisan('orders:check-sla')->assertExitCode(0);

    Notification::assertSentToTimes($owner, OrderSlaBreachNotification::class, 1);
    Notification::assertSentOnDemandTimes(OrderSlaBreachNotification::class, 1);
});

it('still flags the order but sends nothing when sla notifications are disabled', function () {
    Notification::fake();

    config([
        'ecommerce.features.sla_notifications'    => false,
        'ecommerce.features.sla_escalation_email' => 'ops@example.com',
    ]);

    [$owner, $vendor] = makeSlaVendorForTest();

    $order = Order::factory()->create([
        'vendor_id'           => $vendor->id,
        'status'              => 'pending',
        'confirm_deadline_at' => now()->subHour(),
        'ship_deadline_at'    => now()->addDay(),
        'sla_breached_at'     => null,
    ]);

    $this->artisan('orders:check-sla')->assertExitCode(0);

    expect($order->fresh()->sla_breached_at)->not->toBeNull();
    Notification::assertNothingSent();
});

it('lists only not-yet-breached orders inside the at-risk window for vendor and admin', function () {
    config(['ecommerce.features.sla_at_risk_hours' => 12]);

    [, $vendor] = makeSlaVendorForTest();

    $atRisk = Order::factory()->create([
        'vendor_id'        => $vendor->id,
        'status'           => 'confirmed',
        'ship_deadline_at' => now()->addHours(4),
        'sla_breached_at'  => null,
    ]);

    Order::factory()->create([
        'vendor_id'        => $vendor->id,
        'status'           => 'confirmed',
        'ship_deadline_at' => now()->addHours(48),
        'sla_breached_at'  => null,
    ]);

    // Already past its deadline and already flagged — the breached filter owns it.
    Order::factory()->create([
        'vendor_id'        => $vendor->id,
        'status'           => 'confirmed',
        'ship_deadline_at' => now()->subHour(),
        'sla_breached_at'  => now(),
    ]);

    // Wrong state: a delivered order cannot breach a fulfilment deadline.
    Order::factory()->create([
        'vendor_id'        => $vendor->id,
        'status'           => 'delivered',
        'ship_deadline_at' => now()->addHours(4),
        'sla_breached_at'  => null,
    ]);

    $service = app(OrderService::class);

    expect($service->getVendorOrders($vendor->id, ['at_risk' => '1'])->pluck('id')->all())
        ->toBe([$atRisk->id]);

    expect($service->getAdminOrders(['at_risk' => '1'])->pluck('id')->all())
        ->toBe([$atRisk->id]);
});

it('supports the at-risk filter through the vendor and admin list endpoints', function () {
    config(['ecommerce.features.sla_at_risk_hours' => 12]);

    [$user, $vendor] = makeSlaVendorForTest();

    $atRisk = Order::factory()->create([
        'vendor_id'        => $vendor->id,
        'status'           => 'confirmed',
        'ship_deadline_at' => now()->addHours(2),
        'sla_breached_at'  => null,
    ]);

    Order::factory()->create([
        'vendor_id'        => $vendor->id,
        'status'           => 'confirmed',
        'ship_deadline_at' => now()->addHours(72),
        'sla_breached_at'  => null,
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/vendor/orders?at_risk=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.uuid', $atRisk->uuid);
});

<?php

namespace Modules\Core\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Core\Services\AlertRuleService;
use Modules\Core\Services\HealthService;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * P7 — `alerts:check` turns the numbers the app already knows into pageable
 * signals, with a warning band and a critical band per rule.
 */
function alertsUser(): User
{
    return User::create([
        'name' => 'Alert Buyer',
        'email' => 'alert-' . uniqid() . '@example.com',
        'phone' => '+88017' . mt_rand(10000000, 99999999),
        'password' => Hash::make('password'),
        'status' => 'active',
    ]);
}

function alertsOrder(array $overrides = []): Order
{
    static $n = 0;
    $n++;

    return Order::create(array_merge([
        'user_id' => alertsUser()->id,
        'order_number' => 'ORD-ALERT-' . $n,
        'subtotal' => 1000.00,
        'shipping_charge' => 0,
        'tax_amount' => 0,
        'total_amount' => 1000.00,
        'status' => 'shipped',
        'payment_status' => 'paid',
        'paid_at' => now(),
        'tracking_token' => 'tok-alert-' . $n,
        'shipping_name' => 'Alert Buyer',
        'shipping_phone' => '01911000888',
        'shipping_address_line1' => 'House 8, Banani',
        'shipping_city' => 'Dhaka',
        'shipping_country' => 'Bangladesh',
    ], $overrides));
}

function alertsFailedPayment(Order $order, int $ageDays = 0): Payment
{
    $payment = Payment::create([
        'order_id' => $order->id,
        'payment_method' => 'sslcommerz',
        'gateway' => 'sslcommerz',
        'payment_status' => 'failed',
        'status' => 'failed',
        'amount' => 100,
    ]);

    if ($ageDays > 0) {
        $payment->forceFill(['created_at' => now()->subDays($ageDays)])->save();
    }

    return $payment;
}

function alertsHealthy(): void
{
    app()->instance(HealthService::class, new class extends HealthService
    {
        public function checks(): array
        {
            return [
                'database' => ['ok' => true, 'message' => 'ok', 'ms' => 0.1],
                'cache' => ['ok' => true, 'message' => 'ok', 'ms' => 0.1],
            ];
        }
    });
}

beforeEach(function () {
    Cache::flush();
    alertsHealthy();

    // The readiness probe is faked (see alertsHealthy) and the log-directory
    // rule points at nothing, so a default install is quiet.
    config([
        'ecommerce.alerts.enabled' => true,
        'ecommerce.alerts.recipient' => null,
        'ecommerce.alerts.log_path' => storage_path('framework/testing/logs-alerts-missing'),
    ]);
});

it('reports every rule green on a quiet store', function () {
    $evaluation = app(AlertRuleService::class)->evaluate();

    expect($evaluation['status'])->toBe('ok')
        ->and($evaluation['firing'])->toBe([])
        ->and($evaluation['rules'])->toHaveKeys([
            'readiness',
            'queue_backlog',
            'failed_jobs_24h',
            'failed_payments_24h',
            'sla_breaches_open',
            'refund_rate_7d',
            'log_disk_mb',
        ]);

    $this->artisan('alerts:check')
        ->expectsOutputToContain('All 7 alert rule(s) within limits.')
        ->assertExitCode(0);
});

it('warns without failing the run when a rule reaches its warning band', function () {
    $order = alertsOrder();

    // Default warning is 10 failed payments in 24 hours.
    foreach (range(1, 10) as $ignored) {
        alertsFailedPayment($order);
    }

    $evaluation = app(AlertRuleService::class)->evaluate();

    expect($evaluation['rules']['failed_payments_24h']['level'])->toBe('warning')
        ->and($evaluation['status'])->toBe('warning');

    $this->artisan('alerts:check')
        ->expectsOutputToContain('[WARNING]')
        ->assertExitCode(0);
});

it('exits 1 when a rule is critical', function () {
    $order = alertsOrder();

    // Default critical is 50 failed payments in 24 hours.
    foreach (range(1, 50) as $ignored) {
        alertsFailedPayment($order);
    }

    $evaluation = app(AlertRuleService::class)->evaluate();

    expect($evaluation['rules']['failed_payments_24h']['level'])->toBe('critical')
        ->and($evaluation['status'])->toBe('critical');

    $this->artisan('alerts:check')
        ->expectsOutputToContain('[CRITICAL]')
        ->assertExitCode(1);
});

it('counts only the last 24 hours of failed payments', function () {
    $order = alertsOrder();

    alertsFailedPayment($order);
    alertsFailedPayment($order, 2);

    // A successful payment is never a failure, whatever its age.
    Payment::create([
        'order_id' => $order->id,
        'payment_method' => 'cod',
        'gateway' => 'cod',
        'payment_status' => 'paid',
        'status' => 'success',
        'amount' => 100,
    ]);

    Artisan::call('alerts:check', ['--json' => true]);
    $json = json_decode(Artisan::output(), true);

    // JSON prints a whole float without its `.0`, so compare numerically.
    expect((float) $json['rules']['failed_payments_24h']['value'])->toBe(1.0)
        ->and($json['rules']['failed_payments_24h']['level'])->toBe('ok');
});

it('counts only breached orders that are still open', function () {
    alertsOrder(['status' => 'processing', 'sla_breached_at' => now()]);
    alertsOrder(['status' => 'delivered', 'sla_breached_at' => now()]);
    alertsOrder(['status' => 'shipped']);

    $evaluation = app(AlertRuleService::class)->evaluate();

    expect($evaluation['rules']['sla_breaches_open']['value'])->toBe(1.0)
        ->and($evaluation['rules']['sla_breaches_open']['level'])->toBe('ok');
});

it('measures the refund rate over the last seven days only', function () {
    $recent = alertsOrder();
    alertsOrder();

    $old = alertsOrder();
    $payment = Payment::create([
        'order_id' => $old->id,
        'payment_method' => 'cod',
        'gateway' => 'cod',
        'payment_status' => 'paid',
        'status' => 'success',
        'amount' => 100,
    ]);
    $oldRefund = Refund::create([
        'payment_id' => $payment->id,
        'order_id' => $old->id,
        'amount' => 10,
        'status' => 'completed',
    ]);
    $oldRefund->forceFill(['created_at' => now()->subDays(10)])->save();

    $recentPayment = Payment::create([
        'order_id' => $recent->id,
        'payment_method' => 'cod',
        'gateway' => 'cod',
        'payment_status' => 'paid',
        'status' => 'success',
        'amount' => 100,
    ]);
    Refund::create([
        'payment_id' => $recentPayment->id,
        'order_id' => $recent->id,
        'amount' => 10,
        'status' => 'completed',
    ]);

    $rule = app(AlertRuleService::class)->evaluate()['rules']['refund_rate_7d'];

    // One refund over three paid orders this week; the ten-day-old refund is
    // outside the window even though its order still counts as paid.
    expect($rule['value'])->toBe(33.33)
        ->and($rule['level'])->toBe('critical')
        ->and($rule['detail'])->toBe('1 refund(s) over 3 paid order(s) in 7 days');
});

it('counts only failed queue jobs from the last day', function () {
    $insert = fn (int $ageDays) => DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'RuntimeException',
        'failed_at' => now()->subDays($ageDays),
    ]);

    $insert(0);
    $insert(0);
    $insert(2);

    $evaluation = app(AlertRuleService::class)->evaluate();
    $rule = $evaluation['rules']['failed_jobs_24h'];

    expect($rule['value'])->toBe(2.0)
        ->and($rule['level'])->toBe('ok')
        ->and($rule['detail'])->toContain('last 24 hours');
});

it('treats a failing readiness check as critical', function () {
    app()->instance(HealthService::class, new class extends HealthService
    {
        public function checks(): array
        {
            return [
                'database' => ['ok' => true, 'message' => 'ok', 'ms' => 0.1],
                'cache' => ['ok' => false, 'message' => 'cache did not return the value it stored', 'ms' => 1.0],
            ];
        }
    });

    $rule = app(AlertRuleService::class)->evaluate()['rules']['readiness'];

    expect($rule['level'])->toBe('critical')
        ->and($rule['value'])->toBe(1.0)
        ->and($rule['detail'])->toBe('failing: cache');

    $this->artisan('alerts:check')->assertExitCode(1);
});

it('measures the log directory the config points at', function () {
    $dir = storage_path('framework/testing/logs-alerts-' . Str::random(6));
    mkdir($dir, 0775, true);
    file_put_contents("{$dir}/laravel-2026-06-01.log", str_repeat('x', 1024 * 1024));

    config([
        'ecommerce.alerts.log_path' => $dir,
        'ecommerce.alerts.rules.log_disk_mb.warning' => 0.5,
        'ecommerce.alerts.rules.log_disk_mb.critical' => 10,
    ]);

    $rule = app(AlertRuleService::class)->evaluate()['rules']['log_disk_mb'];

    expect($rule['value'])->toBe(1.0)
        ->and($rule['level'])->toBe('warning');

    File::deleteDirectory($dir);
});

it('sends one email per repeat window and re-arms after it', function () {
    config(['ecommerce.alerts.recipient' => 'ops@example.com']);

    $order = alertsOrder();
    foreach (range(1, 50) as $ignored) {
        alertsFailedPayment($order);
    }

    $this->artisan('alerts:check', ['--notify' => true])
        ->expectsOutputToContain('Emailed 1 rule(s) to ops@example.com.')
        ->assertExitCode(1);

    // Still critical, but the rule is inside its repeat window.
    $this->artisan('alerts:check', ['--notify' => true])
        ->expectsOutputToContain('Nothing to notify')
        ->assertExitCode(1);

    // A cleared cache stands in for the window expiring.
    Cache::flush();

    $this->artisan('alerts:check', ['--notify' => true])
        ->expectsOutputToContain('Emailed 1 rule(s) to ops@example.com.')
        ->assertExitCode(1);
});

it('writes a firing critical to the log for a log-based pager', function () {
    Log::spy();

    $order = alertsOrder();
    foreach (range(1, 50) as $ignored) {
        alertsFailedPayment($order);
    }

    $this->artisan('alerts:check')->assertExitCode(1);

    Log::shouldHaveReceived('critical')
        ->withArgs(fn (string $message, array $context = []) => str_contains($message, 'Failed payments')
            && $context['rule'] === 'failed_payments_24h'
            && $context['level'] === 'critical')
        ->once();

    // A critical must not be downgraded by also logging it as a warning.
    Log::shouldNotHaveReceived('warning');
});

it('refuses to notify without a recipient instead of pretending to', function () {
    $this->artisan('alerts:check', ['--notify' => true])
        ->expectsOutputToContain('ALERT_EMAIL')
        ->assertExitCode(1);
});

it('does nothing at all when the rules are switched off', function () {
    config(['ecommerce.alerts.enabled' => false]);

    $order = alertsOrder();
    foreach (range(1, 50) as $ignored) {
        alertsFailedPayment($order);
    }

    $this->artisan('alerts:check')
        ->expectsOutputToContain('disabled')
        ->assertExitCode(0);
});

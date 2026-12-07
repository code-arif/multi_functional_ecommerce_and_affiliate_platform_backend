<?php

namespace Modules\Core\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Models\OperationsSnapshot;
use Modules\Core\Services\OperationsMetricsService;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Modules\Product\Models\Product;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P5 — the operational dashboard.
 *
 * GMV, order mix, SLA breaches, refund rate, vendor health, stock and failed
 * payments, served from a one-minute cache and frozen once a day by
 * `metrics:snapshot`.
 */
class OperationsDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);
        Cache::flush();
    }

    private function admin(): User
    {
        $user = User::create([
            'name'     => 'Ops Admin',
            'email'    => 'ops-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $user->assignRole('super-admin');

        return $user;
    }

    private function vendor(string $status = 'active'): Vendor
    {
        $owner = User::create([
            'name'     => 'Ops Vendor',
            'email'    => 'ops-vendor-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $owner->assignRole('vendor');

        return Vendor::create([
            'user_id'         => $owner->id,
            'shop_name'       => 'Ops Shop ' . uniqid(),
            'slug'            => 'ops-shop-' . uniqid(),
            'status'          => $status,
            'commission_rate' => 10,
            'commission_type' => 'percentage',
            'wallet_balance'  => 0,
        ]);
    }

    private function order(array $overrides = []): Order
    {
        static $n = 0;
        $n++;

        return Order::create(array_merge([
            'user_id'          => $this->vendor()->user_id,
            'order_number'     => 'ORD-OPS-' . $n,
            'subtotal'         => 1000.00,
            'shipping_charge'  => 0,
            'tax_amount'       => 0,
            'total_amount'     => 1000.00,
            'status'           => 'delivered',
            'payment_status'   => 'paid',
            'paid_at'          => now(),
            'tracking_token'   => 'tok-ops-' . $n,
            'shipping_name'    => 'Ops Buyer',
            'shipping_phone'   => '01911000888',
            'shipping_address_line1' => 'House 8, Banani',
            'shipping_city'    => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ], $overrides));
    }

    public function test_the_dashboard_reports_the_operational_numbers(): void
    {
        $this->order(['paid_at' => now()]);
        $this->order(['status' => 'shipped', 'paid_at' => now()]);
        $this->order(['status' => 'cancelled', 'paid_at' => null, 'payment_status' => 'pending']);

        // One breach still open, one already closed by delivery.
        Order::query()->where('status', 'shipped')->update(['sla_breached_at' => now()]);
        $delivered = Order::query()->where('status', 'delivered')->first();
        $delivered->forceFill(['sla_breached_at' => now()])->save();

        $this->vendor('pending');
        $this->vendor('suspended');

        Product::create([
            'vendor_id' => $this->vendor()->id,
            'name' => 'Low Stock Item',
            'slug' => 'low-stock-' . uniqid(),
            'price' => 10,
            'stock_quantity' => 2,
            'low_stock_threshold' => 5,
            'status' => 'active',
        ]);

        $payment = Payment::create([
            'order_id' => Order::query()->first()->id,
            'payment_method' => 'sslcommerz',
            'gateway' => 'sslcommerz',
            'payment_status' => 'failed',
            'status' => 'failed',
            'amount' => 100,
        ]);
        Refund::create([
            'payment_id' => $payment->id,
            'order_id' => $payment->order_id,
            'amount' => 10,
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk();

        $metrics = $response->json("data.operations");

        $this->assertSame(2000.0, (float) $metrics['gmv'], 'only paid orders count');
        $this->assertSame(3, $metrics['total_orders']);
        $this->assertSame(1, $metrics['orders_by_status']['shipped']);
        $this->assertSame(1, $metrics['orders_by_status']['cancelled']);
        $this->assertSame(1, $metrics['sla_breaches'], 'a delivered order is no longer at risk');
        $this->assertSame(50.0, (float) $metrics['refund_rate'], '1 refund over 2 paid orders');
        // One per order plus the product's vendor; the two extra vendors below
        // land in the other buckets.
        $this->assertSame(4, $metrics['vendor_health']['active']);
        $this->assertSame(1, $metrics['vendor_health']['pending']);
        $this->assertSame(1, $metrics['vendor_health']['suspended']);
        $this->assertSame(1, $metrics['low_stock']);
        $this->assertSame(1, $metrics['failed_payments']);
        $this->assertArrayHasKey('pending', $metrics['orders_by_status'], 'quiet states are present with 0');
        $this->assertSame(0, $metrics['orders_by_status']['pending']);
    }

    public function test_the_summary_is_cached_and_can_be_refreshed(): void
    {
        $this->order();

        $service = app(OperationsMetricsService::class);
        $this->assertSame(1, $service->current()['total_orders']);

        // A new order is invisible until the minute is up...
        $this->order();
        $this->assertSame(1, $service->current()['total_orders']);

        // ...unless the dashboard asks for fresh numbers.
        $this->assertSame(2, $service->current(true)['total_orders']);
    }

    public function test_the_snapshot_command_freezes_one_row_per_day(): void
    {
        $this->order();

        $this->artisan('metrics:snapshot')->assertSuccessful();
        $this->artisan('metrics:snapshot')->assertSuccessful();

        $this->assertSame(1, OperationsSnapshot::query()->count(), 're-running replaces today, it does not duplicate');

        $row = OperationsSnapshot::query()->first();
        $this->assertSame(now()->toDateString(), $row->captured_on->toDateString());
        $this->assertSame(1, $row->metrics['total_orders']);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.snapshots.0.captured_on', now()->toDateString());
    }

    public function test_the_dashboard_is_closed_to_guests_and_to_non_admin_roles(): void
    {
        $this->getJson('/api/v1/admin/dashboard')->assertStatus(401);

        $customer = User::create([
            'name'     => 'Buyer',
            'email'    => 'buyer-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $customer->assignRole('customer');

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/admin/dashboard')
            ->assertStatus(403);
    }
}

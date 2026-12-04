<?php

namespace Modules\Vendor\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Product\Models\Product;
use Modules\Product\Models\VendorProductPrice;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * B10 — the vendor dashboard used to overstate revenue two ways:
 *
 *   1. `order_items` was joined on product_id only, so a vendor was credited with
 *      every other vendor's sales of the same catalogue product.
 *   2. `orders.status` sat inside the LEFT JOIN's ON clause, where it filtered
 *      nothing, so cancelled and unconfirmed lines counted too.
 *
 * Both are pinned below with a second vendor selling the same product.
 */
class VendorDashboardRevenueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
    }

    public function test_top_products_counts_only_the_vendors_own_lines_in_committed_orders(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Revenue Owner');
        $otherVendor = Vendor::factory()->create(['status' => 'active']);

        $product = Product::factory()->create(['status' => 'active']);
        $this->priceFor($vendor->id, $product->id);
        $this->priceFor($otherVendor->id, $product->id);

        // This vendor's committed lines: 2 x 100 + 1 x 100 = 300.
        $this->line($vendor->id, $product->id, 'delivered', 100.0, 2);
        $this->line($vendor->id, $product->id, 'processing', 100.0, 1);

        // This vendor's non-committed lines: must not count at all.
        $this->line($vendor->id, $product->id, 'pending', 100.0, 7);
        $this->line($vendor->id, $product->id, 'cancelled', 100.0, 5);

        // Another vendor's committed line for the same product: must not be credited here.
        $this->line($otherVendor->id, $product->id, 'delivered', 100.0, 3);

        $top = $this->actingAs($vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/dashboard')
            ->assertOk()
            ->json('data.top_products.0');

        $this->assertSame($product->id, $top['id']);
        $this->assertSame(300.0, (float) $top['revenue'], 'Only this vendor\'s committed lines count.');
        // COUNT(order_items.id) counts order LINES, not quantities — pre-existing semantics
        // kept as is (the two committed lines are qty 2 + qty 1 = 3 units).
        $this->assertSame(2, (int) $top['total_sold'], 'Line count follows the same scope as revenue.');

        // The three figures the old query produced, each for a different reason.
        $this->assertNotSame(1800.0, (float) $top['revenue'], 'All statuses, all vendors (the original defect).');
        $this->assertNotSame(600.0, (float) $top['revenue'], 'Status filter applied but attribution still unscoped.');
        $this->assertNotSame(1500.0, (float) $top['revenue'], 'Vendor scoped but every status counted.');
    }

    public function test_dashboard_revenue_uses_the_committed_status_rule(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Committed Revenue');

        // Committed: 100 + 50 + 25 + 10 + 5 + 7 = 197.
        $committed = [
            'confirmed'       => 100.0,
            'processing'      => 50.0,
            'ready_to_ship'   => 25.0,
            'shipped'         => 10.0,
            'out_for_delivery' => 5.0,
            'delivered'       => 7.0,
        ];

        // Not revenue: 700 + 500 + 300 + 200 + 100.
        $excluded = [
            'pending'         => 700.0,
            'cancelled'       => 500.0,
            'refunded'        => 300.0,
            'returned'        => 200.0,
            'failed_delivery' => 100.0,
        ];

        foreach ($committed + $excluded as $status => $amount) {
            Order::factory()->create([
                'vendor_id'    => $vendor->id,
                'status'       => $status,
                'subtotal'     => $amount,
                'total_amount' => $amount,
            ]);
        }

        $data = $this->actingAs($vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/dashboard')
            ->assertOk()
            ->json('data');

        $this->assertSame(197.0, (float) $data['stats']['total_revenue']);
        $this->assertSame(197.0, (float) $data['monthly_revenue_trend'][0]['revenue']);
        $this->assertSame(11, (int) $data['stats']['total_orders'], 'Order counts still include every status.');
    }

    /** @return array{0: User, 1: Vendor} */
    private function makeVendor(string $shopName): array
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole('vendor');

        $vendor = Vendor::factory()->create([
            'user_id'   => $user->id,
            'shop_name' => $shopName,
            'status'    => 'active',
        ]);

        return [$user, $vendor];
    }

    private function priceFor(int $vendorId, int $productId): void
    {
        VendorProductPrice::create([
            'vendor_id'      => $vendorId,
            'product_id'     => $productId,
            'price'          => 100.00,
            'stock_quantity' => 100,
            'is_active'      => true,
        ]);
    }

    private function line(int $vendorId, int $productId, string $status, float $unitPrice, int $quantity): OrderItem
    {
        $subtotal = round($unitPrice * $quantity, 2);

        $order = Order::factory()->create([
            'vendor_id'    => $vendorId,
            'status'       => $status,
            'subtotal'     => $subtotal,
            'total_amount' => $subtotal,
        ]);

        return OrderItem::factory()->create([
            'order_id'   => $order->id,
            'product_id' => $productId,
            'vendor_id'  => $vendorId,
            'unit_price' => $unitPrice,
            'quantity'   => $quantity,
            'subtotal'   => $subtotal,
        ]);
    }
}

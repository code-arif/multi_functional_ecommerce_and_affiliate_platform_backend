<?php

namespace Modules\Promotions\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Catalog\Models\Category;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\ReturnRequest;
use Modules\Orders\Services\OrderService;
use Modules\Orders\Services\ReturnService;
use Modules\Product\Models\Product;
use Modules\Promotions\Models\FlashSaleItem;
use Modules\Promotions\Models\FlashSaleReservation;
use Modules\Promotions\Models\Promotion;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P6 — a partial return gives back only the units it refunded.
 *
 * A refund or cancellation used to hand every unit of the order back to its
 * flash-sale pool, which let a one-line return re-list stock the customer kept.
 */
class FlashSalePartialReleaseTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private FlashSaleItem $pool;

    private User $customer;

    private User $inspector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $vendor = Vendor::factory()->create(['status' => 'active']);
        $category = Category::factory()->create();

        $this->product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'category_id' => $category->id,
            'status' => 'active',
            'price' => 100,
            'manage_stock' => true,
            'stock_quantity' => 100,
            'stock_status' => 'in_stock',
        ]);

        $sale = Promotion::create([
            'name' => 'Flash Weekend',
            'type' => 'flash_sale',
            'discount_type' => 'percentage',
            'discount_value' => 30,
            'applies_to' => 'all',
            'is_active' => true,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
        ]);

        $this->pool = FlashSaleItem::create([
            'promotion_id' => $sale->id,
            'product_id' => $this->product->id,
            'variant_id' => null,
            'sale_price' => 70,
            'stock_pool' => 5,
            'sold_count' => 0,
            'per_user_limit' => 10,
            'is_active' => true,
        ]);

        $this->customer = $this->user('Buyer', 'partial-buyer@example.com');
        $this->inspector = $this->user('Inspector', 'partial-inspector@example.com');
    }

    private function user(string $name, string $email): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'phone' => '+88019' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $user->assignRole('customer');

        return $user;
    }

    /**
     * Buy `$quantity` units of the flash product and return the delivered order.
     */
    private function deliveredOrder(int $quantity): Order
    {
        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity' => $quantity,
            ])
            ->assertCreated();

        $this->actingAs($this->customer, 'sanctum')->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'address_line' => '123 Test St',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cod',
        ])->assertCreated();

        $order = Order::firstOrFail();

        // A return is only possible once the parcel has arrived.
        $order->update(['status' => 'delivered', 'delivered_at' => now()]);

        return $order->fresh();
    }

    /**
     * Ask for `$quantity` units back and inspect them at the warehouse.
     */
    private function returnUnits(Order $order, int $quantity, string $qcOutcome = 'restockable'): ReturnRequest
    {
        $line = $order->items()->firstOrFail();

        $rma = app(ReturnService::class)->submitReturnRequest($order->fresh(), $this->customer, [
            'reason_code' => 'Damaged / Defective',
            'resolution_type' => 'refund',
            'items' => [[
                'order_item_uuid' => $line->uuid,
                'quantity' => $quantity,
                'condition_reported' => 'unopened',
            ]],
        ]);

        app(ReturnService::class)->vendorReview($rma->fresh(), ['action' => 'approve'], $this->inspector);

        $returnItem = $rma->fresh()->items()->firstOrFail();

        return app(ReturnService::class)->submitWarehouseQc($rma->fresh(), [
            'qc_result' => 'passed',
            'auto_refund' => true,
            'items' => [[
                'return_item_uuid' => $returnItem->uuid,
                'qc_outcome' => $qcOutcome,
                'restocked_quantity' => $qcOutcome === 'restockable' ? $quantity : 0,
            ]],
        ], $this->inspector);
    }

    public function test_checkout_links_the_claim_to_its_order_line(): void
    {
        $order = $this->deliveredOrder(3);

        $reservation = FlashSaleReservation::firstOrFail();

        $this->assertSame('consumed', $reservation->status);
        $this->assertSame($order->items()->firstOrFail()->id, (int) $reservation->order_item_id);
        $this->assertSame(0, (int) $reservation->released_quantity);
        $this->assertSame(3, $reservation->outstandingQuantity());
    }

    public function test_a_partial_return_gives_back_only_the_returned_quantity(): void
    {
        $order = $this->deliveredOrder(3);
        $this->assertSame(3, $this->pool->fresh()->sold_count);

        $rma = $this->returnUnits($order, 1);

        $this->assertSame('refunded', $rma->status);
        $this->assertSame(2, $this->pool->fresh()->sold_count, 'Only the refunded unit may go back on sale.');

        $reservation = FlashSaleReservation::firstOrFail();
        $this->assertSame(1, (int) $reservation->released_quantity);
        $this->assertSame(2, $reservation->outstandingQuantity());
        $this->assertSame('consumed', $reservation->status, 'The claim is not over while units are still kept.');
    }

    public function test_returning_the_rest_later_releases_the_claim_completely(): void
    {
        $order = $this->deliveredOrder(3);

        $this->returnUnits($order, 1);
        $this->assertSame(2, $this->pool->fresh()->sold_count);

        $this->returnUnits($order->fresh(), 2);

        $this->assertSame(0, $this->pool->fresh()->sold_count);

        $reservation = FlashSaleReservation::firstOrFail();
        $this->assertSame(3, (int) $reservation->released_quantity);
        $this->assertSame('released', $reservation->status);
    }

    public function test_a_full_refund_after_a_partial_return_does_not_double_release(): void
    {
        $order = $this->deliveredOrder(3);

        $this->returnUnits($order, 1);
        $this->assertSame(2, $this->pool->fresh()->sold_count);

        app(OrderService::class)->refundOrder($order->fresh(), 'Goodwill refund of the rest');

        $this->assertSame(0, $this->pool->fresh()->sold_count);
        $this->assertSame(3, (int) FlashSaleReservation::firstOrFail()->released_quantity);

        // Nothing left to give back, so a repeated release is a no-op.
        app(OrderService::class)->refundOrder(Order::firstOrFail(), 'Repeat call');
        $this->assertSame(0, $this->pool->fresh()->sold_count);
    }

    public function test_units_returned_damaged_are_refunded_but_not_relisted(): void
    {
        $order = $this->deliveredOrder(2);
        $this->assertSame(2, $this->pool->fresh()->sold_count);

        $rma = $this->returnUnits($order, 2, 'damaged');

        $this->assertSame('refunded', $rma->status);
        $this->assertSame(2, $this->pool->fresh()->sold_count, 'Damaged units cannot be sold again.');
        $this->assertSame('consumed', FlashSaleReservation::firstOrFail()->status);
        $this->assertSame(0, (int) FlashSaleReservation::firstOrFail()->released_quantity);
    }
}

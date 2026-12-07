<?php

namespace Modules\Reviews\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Models\Category;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Services\OrderService;
use Modules\Product\Models\Product;
use Modules\Reviews\Models\Review;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P4.1 — review integrity.
 *
 * A review must belong to a real delivered purchase, a customer must not be able to
 * review the same product twice for the same purchase, and a review may never be
 * pinned to somebody else's order.
 */
class ReviewIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $otherCustomer;
    private Product $product;
    private Product $otherProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->create(['status' => 'active']);
        $this->otherCustomer = User::factory()->create(['status' => 'active']);

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendor = Vendor::factory()->create([
            'user_id'   => $vendorUser->id,
            'shop_name' => 'Integrity Shop',
            'slug'      => 'integrity-shop',
            'status'    => 'active',
        ]);

        $category = Category::factory()->create([
            'name' => 'Integrity Cat',
            'slug' => 'integrity-cat',
        ]);

        $this->product = Product::factory()->create([
            'vendor_id'   => $vendor->id,
            'category_id' => $category->id,
            'name'        => 'Reviewed Product',
            'slug'        => 'reviewed-product',
            'price'       => 100.00,
            'status'      => 'active',
        ]);

        $this->otherProduct = Product::factory()->create([
            'vendor_id'   => $vendor->id,
            'category_id' => $category->id,
            'name'        => 'Other Product',
            'slug'        => 'other-product',
            'price'       => 50.00,
            'status'      => 'active',
        ]);
    }

    private function orderFor(User $user, string $status = 'delivered', ?Product $product = null): Order
    {
        $product = $product ?? $this->product;

        $order = Order::factory()->create([
            'user_id'    => $user->id,
            'vendor_id'  => null,
            'status'     => $status,
            'delivered_at' => $status === 'delivered' ? now() : null,
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $product->id,
            'product_name' => $product->name,
            'product_sku'  => $product->sku,
            'unit_price'   => 100.00,
            'quantity'     => 1,
            'subtotal'     => 100.00,
        ]);

        return $order;
    }

    private function postReview(array $payload)
    {
        return $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/reviews', $payload + [
                'rating' => 5,
                'body'   => 'A perfectly honest review body.',
            ]);
    }

    public function test_a_review_without_a_delivered_order_is_refused(): void
    {
        $this->assertTrue((bool) config('ecommerce.features.reviews_require_purchase'));

        $this->postReview(['product_uuid' => $this->product->uuid])
            ->assertStatus(422)
            ->assertJsonPath('errors.product_uuid.0', 'You can only review a product you have received.');

        $this->assertSame(0, Review::count());

        // A delivered order for a *different* product does not qualify either.
        $this->orderFor($this->customer, 'delivered', $this->otherProduct);

        $this->postReview(['product_uuid' => $this->product->uuid])
            ->assertStatus(422);
    }

    public function test_a_delivered_order_is_attached_automatically_and_marks_the_review_verified(): void
    {
        $order = $this->orderFor($this->customer);

        $this->postReview(['product_uuid' => $this->product->uuid])
            ->assertStatus(201)
            ->assertJsonPath('data.is_verified_purchase', true);

        $review = Review::firstOrFail();
        $this->assertSame($order->id, $review->order_id);
        $this->assertSame($order->id, $review->order_key);
    }

    public function test_a_review_cannot_be_pinned_to_another_customers_order(): void
    {
        $foreignOrder = $this->orderFor($this->otherCustomer);

        $this->postReview([
            'product_uuid' => $this->product->uuid,
            'order_uuid'   => $foreignOrder->uuid,
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.order_uuid.0', 'You can only review an order you placed.');

        $this->assertSame(0, Review::count());
    }

    public function test_an_order_that_does_not_contain_the_product_cannot_be_reviewed(): void
    {
        $order = $this->orderFor($this->customer, 'delivered', $this->otherProduct);

        $this->postReview([
            'product_uuid' => $this->product->uuid,
            'order_uuid'   => $order->uuid,
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.order_uuid.0', 'That order does not contain this product.');
    }

    public function test_an_undelivered_order_cannot_be_reviewed_even_when_verification_is_off(): void
    {
        config(['ecommerce.features.reviews_require_purchase' => false]);

        $order = $this->orderFor($this->customer, 'shipped');

        $this->postReview([
            'product_uuid' => $this->product->uuid,
            'order_uuid'   => $order->uuid,
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.order_uuid.0', 'You can review a product once its order has been delivered.');
    }

    public function test_one_review_per_purchase_is_enforced(): void
    {
        $order = $this->orderFor($this->customer);

        $this->postReview(['product_uuid' => $this->product->uuid])->assertStatus(201);

        $this->postReview(['product_uuid' => $this->product->uuid])
            ->assertStatus(422)
            ->assertJsonPath('errors.product_uuid.0', 'You have already reviewed this product for this order.');

        $this->assertSame(1, Review::count());

        // A second, separate purchase of the same product is allowed.
        $this->orderFor($this->customer);
        $this->postReview(['product_uuid' => $this->product->uuid])->assertStatus(201);
        $this->assertSame(2, Review::count());
    }

    public function test_order_less_reviews_are_also_limited_to_one_per_product(): void
    {
        config(['ecommerce.features.reviews_require_purchase' => false]);

        $this->postReview(['product_uuid' => $this->product->uuid])->assertStatus(201);

        $this->postReview(['product_uuid' => $this->product->uuid])
            ->assertStatus(422)
            ->assertJsonPath('errors.product_uuid.0', 'You have already reviewed this product for this order.');

        $this->assertSame(1, Review::count());
    }

    public function test_the_database_index_is_the_real_guard_against_order_less_duplicates(): void
    {
        Review::create([
            'user_id'    => $this->customer->id,
            'product_id' => $this->product->id,
            'rating'     => 4,
            'body'       => 'First.',
            'status'     => 'pending',
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        Review::create([
            'user_id'    => $this->customer->id,
            'product_id' => $this->product->id,
            'rating'     => 5,
            'body'       => 'Second.',
            'status'     => 'pending',
        ]);
    }

    public function test_a_soft_deleted_review_can_be_written_again(): void
    {
        $order = $this->orderFor($this->customer);

        $this->postReview(['product_uuid' => $this->product->uuid])->assertStatus(201);

        Review::firstOrFail()->delete();

        $this->postReview([
            'product_uuid' => $this->product->uuid,
            'rating'       => 2,
            'body'         => 'Changed my mind after a week.',
        ])->assertStatus(201);

        $review = Review::firstOrFail();
        $this->assertSame(2, $review->rating);
        $this->assertSame($order->id, $review->order_id);
        $this->assertSame(1, Review::withTrashed()->count(), 'the soft-deleted row is reused, not duplicated');
    }

    public function test_the_verified_badge_is_recomputed_when_the_order_is_delivered(): void
    {
        config(['ecommerce.features.reviews_require_purchase' => false]);

        $order = $this->orderFor($this->customer, 'shipped');

        // A review written before delivery (legacy/unverified path).
        $review = Review::create([
            'user_id'    => $this->customer->id,
            'product_id' => $this->product->id,
            'order_id'   => $order->id,
            'rating'     => 5,
            'body'       => 'Written while in transit.',
            'status'     => 'approved',
        ]);

        $this->assertFalse($review->fresh()->is_verified_purchase);

        app(OrderService::class)->updateStatus(
            $order->fresh(),
            'delivered',
            'Courier delivered the parcel.',
            null,
            'courier',
            false
        );

        $this->assertTrue($review->fresh()->is_verified_purchase);
        $this->assertSame(1, DB::table('reviews')->where('is_verified_purchase', true)->count());
    }
}

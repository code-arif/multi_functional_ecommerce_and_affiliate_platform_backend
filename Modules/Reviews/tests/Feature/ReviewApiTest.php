<?php

namespace Modules\Reviews\Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use Modules\Product\Models\Product;;
use Modules\Catalog\Models\Category;
use Modules\Vendor\Models\Vendor;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Reviews\Models\Review;
use Modules\Reviews\Models\ReviewHelpfulVote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\RBAC\Database\Seeders\RBACSeeder;

class ReviewApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private User $vendorUser;
    private Vendor $vendor;
    private Product $product;
    private Review $review;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $this->user = User::factory()->create([
            'name'   => 'Reviewer',
            'email'  => 'reviewer@example.com',
            'status' => 'active',
        ]);

        $this->vendorUser = User::factory()->create([
            'name'   => 'Vendor User',
            'email'  => 'vendor-reviews@example.com',
            'status' => 'active',
        ]);
        $this->vendorUser->assignRole('vendor');

        $this->vendor = Vendor::factory()->create([
            'user_id'   => $this->vendorUser->id,
            'shop_name' => 'Review Shop',
            'slug'      => 'review-shop',
            'status'    => 'active',
        ]);

        $category = Category::factory()->create([
            'name' => 'Review Cat',
            'slug' => 'review-cat',
        ]);

        $this->product = Product::factory()->create([
            'vendor_id'   => $this->vendor->id,
            'category_id' => $category->id,
            'name'        => 'Test Product',
            'slug'        => 'test-product',
            'price'       => 100.00,
            'status'      => 'active',
        ]);

        $this->review = Review::create([
            'user_id'    => $this->user->id,
            'product_id' => $this->product->id,
            'rating'     => 4,
            'title'      => 'Great product',
            'body'       => 'Really enjoyed this product.',
            'status'     => 'approved',
        ]);
    }

    /**
     * Each extra review of the same product needs its own purchase: the unique index
     * is (product, user, order).
     */
    private function orderFor(User $user): Order
    {
        return Order::factory()->create([
            'user_id'      => $user->id,
            'vendor_id'    => $this->vendor->id,
            'status'       => 'delivered',
            'delivered_at' => now(),
        ]);
    }

    public function test_public_can_view_product_reviews(): void
    {
        $response = $this->getJson("/api/v1/products/{$this->product->slug}/reviews");

        $response->assertOk()
            ->assertJsonStructure(['data', 'pagination']);
    }

    public function test_public_can_view_product_review_stats(): void
    {
        $response = $this->getJson("/api/v1/products/{$this->product->slug}/reviews/stats");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'average_rating', 'total_reviews', 'total_pending',
                    'total_rejected', 'verified_count', 'with_images_count', 'distribution',
                ],
            ]);
    }

    public function test_authenticated_user_can_create_review(): void
    {
        // Reviews now require a delivered purchase of the product.
        $order = Order::factory()->create([
            'user_id'      => $this->user->id,
            'vendor_id'    => $this->vendor->id,
            'status'       => 'delivered',
            'delivered_at' => now(),
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $this->product->id,
            'vendor_id'    => $this->vendor->id,
            'product_name' => $this->product->name,
            'product_sku'  => $this->product->sku,
            'unit_price'   => 100.00,
            'quantity'     => 1,
            'subtotal'     => 100.00,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/reviews', [
                'product_uuid' => $this->product->uuid,
                'order_uuid'   => $order->uuid,
                'rating'     => 5,
                'title'      => 'Amazing!',
                'body'       => 'This product is amazing!',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.rating', 5)
            ->assertJsonPath('data.is_verified_purchase', true);
    }

    public function test_user_can_view_their_own_reviews(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/reviews/mine');

        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_user_can_update_own_pending_review(): void
    {
        $pendingReview = Review::create([
            'user_id'    => $this->user->id,
            'product_id' => $this->product->id,
            'order_id'   => $this->orderFor($this->user)->id,
            'rating'     => 3,
            'body'       => 'Okay product.',
            'status'     => 'pending',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/reviews/{$pendingReview->uuid}", [
                'rating' => 4,
                'body'   => 'Updated: Better than I thought!',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.rating', 4);
    }

    public function test_user_cannot_update_approved_review(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/reviews/{$this->review->uuid}", [
                'rating' => 5,
            ]);

        $response->assertStatus(400);
    }

    public function test_user_cannot_update_others_review(): void
    {
        $otherUser = User::factory()->create(['email' => 'other@example.com', 'status' => 'active']);

        $pendingReview = Review::create([
            'user_id'    => $this->user->id,
            'product_id' => $this->product->id,
            'order_id'   => $this->orderFor($this->user)->id,
            'rating'     => 3,
            'body'       => 'Okay.',
            'status'     => 'pending',
        ]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->putJson("/api/v1/reviews/{$pendingReview->uuid}", [
                'body' => 'Hacked!',
            ]);

        $response->assertStatus(403);
    }

    public function test_user_can_delete_own_review(): void
    {
        $ownReview = Review::create([
            'user_id'    => $this->user->id,
            'product_id' => $this->product->id,
            'order_id'   => $this->orderFor($this->user)->id,
            'rating'     => 3,
            'body'       => 'Temporary review.',
            'status'     => 'pending',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/reviews/{$ownReview->uuid}");

        $response->assertOk();
        $this->assertSoftDeleted($ownReview);
    }

    public function test_user_can_mark_review_helpful(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/reviews/{$this->review->uuid}/helpful");

        $response->assertOk()
            ->assertJsonPath('data.action', 'voted')
            ->assertJsonPath('data.count', 1);
    }

    public function test_user_can_unmark_review_helpful(): void
    {
        // First mark as helpful
        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/reviews/{$this->review->uuid}/helpful");

        // Then unmark
        $response = $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/reviews/{$this->review->uuid}/helpful");

        $response->assertOk()
            ->assertJsonPath('data.action', 'unvoted')
            ->assertJsonPath('data.count', 0);
    }

    public function test_vendor_can_respond_to_review(): void
    {
        $response = $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/reviews/{$this->review->uuid}/respond", [
                'response' => 'Thank you for your feedback!',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.vendor_response', 'Thank you for your feedback!');
    }

    public function test_non_vendor_cannot_respond_to_review(): void
    {
        $regularUser = User::factory()->create(['email' => 'regular@example.com', 'status' => 'active']);

        $response = $this->actingAs($regularUser, 'sanctum')
            ->postJson("/api/v1/vendor/reviews/{$this->review->uuid}/respond", [
                'response' => 'Spam response.',
            ]);

        $response->assertStatus(403);
    }

    public function test_vendor_can_list_reviews_for_their_products(): void
    {
        $response = $this->actingAs($this->vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/reviews');

        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_review_stats_returns_correct_distribution(): void
    {
        // Add a few more reviews with different ratings
        Review::create([
            'user_id'    => $this->user->id,
            'product_id' => $this->product->id,
            'order_id'   => $this->orderFor($this->user)->id,
            'rating'     => 5,
            'body'       => 'Excellent!',
            'status'     => 'approved',
        ]);
        Review::create([
            'user_id'    => $this->user->id,
            'product_id' => $this->product->id,
            'order_id'   => $this->orderFor($this->user)->id,
            'rating'     => 3,
            'body'       => 'Average.',
            'status'     => 'approved',
        ]);

        // `total_reviews` is the denormalised column refreshed on approval, so mirror
        // what moderation does after inserting reviews directly.
        $this->product->recalculateRating();

        $response = $this->getJson("/api/v1/products/{$this->product->slug}/reviews/stats");

        $response->assertOk();
        $stats = $response->json('data');
        $this->assertEquals(3, $stats['total_reviews']);
        $this->assertEquals(1, $stats['distribution']['5']['count']);
        $this->assertEquals(1, $stats['distribution']['4']['count']);
        $this->assertEquals(1, $stats['distribution']['3']['count']);
    }

    public function test_unauthenticated_user_cannot_create_review(): void
    {
        $response = $this->postJson('/api/v1/reviews', [
            'product_uuid' => $this->product->uuid,
            'rating'     => 5,
            'body'       => 'Unauthenticated!',
        ]);

        $response->assertStatus(401);
    }
}

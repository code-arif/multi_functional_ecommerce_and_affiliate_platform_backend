<?php

namespace Modules\Cart\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Catalog\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\VendorProductPrice;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WishlistScaleAndVendorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    }

    public function test_wishlist_toggle_cache_invalidation_and_counts(): void
    {
        $customer = User::factory()->create(['status' => 'active']);
        $customer->assignRole('customer');

        $activeProduct = Product::factory()->create([
            'name'           => 'Flagship Headphones',
            'status'         => 'active',
            'price'          => 240.00,
            'stock_quantity' => 15,
            'stock_status'   => 'in_stock',
        ]);

        $draftProduct = Product::factory()->create([
            'name'   => 'Unreleased Draft Watch',
            'status' => 'draft',
        ]);

        // 1. Draft products cannot be added to wishlist
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $draftProduct->uuid])
            ->assertStatus(400);

        // 2. Toggle adds item, increments products.wishlist_count, and updates /wishlist/ids cache
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $activeProduct->uuid])
            ->assertOk()
            ->assertJsonPath('data.wishlisted', true)
            ->assertJsonPath('data.wishlist_count', 1);

        $this->assertEquals(1, $activeProduct->fresh()->wishlist_count);

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/wishlist/ids')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.uuids.0', $activeProduct->uuid);

        $this->assertTrue(Cache::has("wishlist_uuids_v1_user_{$customer->id}"));

        // 3. Soft-deleting an unrelated wishlisted product never breaks paginated listing
        $deletedProduct = Product::factory()->create(['status' => 'active']);
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $deletedProduct->uuid])
            ->assertOk();
        $deletedProduct->delete();

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/wishlist')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.uuid', $activeProduct->uuid);

        // 4. Toggle off decrements count and clears cached UUID
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $activeProduct->uuid])
            ->assertOk()
            ->assertJsonPath('data.wishlisted', false)
            ->assertJsonPath('data.wishlist_count', 0);

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/wishlist/ids')
            ->assertOk()
            ->assertJsonPath('data.count', 0);
    }

    public function test_wishlist_cap_and_move_to_cart_with_variant(): void
    {
        config(['ecommerce.wishlist.max_items' => 2]);

        $customer = User::factory()->create(['status' => 'active']);
        $customer->assignRole('customer');

        $p1 = Product::factory()->create(['type' => 'simple', 'status' => 'active', 'stock_quantity' => 10]);
        $p2 = Product::factory()->create(['type' => 'simple', 'status' => 'active', 'stock_quantity' => 10]);
        $p3 = Product::factory()->create(['type' => 'simple', 'status' => 'active', 'stock_quantity' => 10]);

        $this->actingAs($customer, 'sanctum')->postJson('/api/v1/wishlist', ['product_uuid' => $p1->uuid])->assertOk();
        $this->actingAs($customer, 'sanctum')->postJson('/api/v1/wishlist', ['product_uuid' => $p2->uuid])->assertOk();

        // Exceeding per-user cap returns 422
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $p3->uuid])
            ->assertStatus(422);

        // Clear all items resets wishlist & decrements counts
        $this->actingAs($customer, 'sanctum')
            ->deleteJson('/api/v1/wishlist')
            ->assertOk()
            ->assertJsonPath('data.cleared', 2);

        $this->assertEquals(0, $p1->fresh()->wishlist_count);
        $this->assertEquals(0, $p2->fresh()->wishlist_count);

        // Variable product move-to-cart removes (never re-adds) from wishlist
        $varProduct = Product::factory()->create(['type' => 'variable', 'status' => 'active']);
        $variant = ProductVariant::create([
            'product_id'     => $varProduct->id,
            'sku'            => 'VAR-BLUE-L',
            'name'           => 'Blue / Large',
            'attributes'     => ['Color' => 'Blue', 'Size' => 'Large'],
            'price'          => 150.00,
            'stock_quantity' => 8,
            'is_active'      => true,
        ]);
        $varProduct->syncVariantMetrics();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $varProduct->uuid])
            ->assertOk();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist/move-to-cart', [
                'product_uuid' => $varProduct->uuid,
                'variant_uuid' => $variant->uuid,
                'quantity'     => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.wishlisted', false);

        $this->assertEquals(0, $varProduct->fresh()->wishlist_count);

        // Calling moveToCart for a product NOT in wishlist does not add it back
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist/move-to-cart', [
                'product_uuid' => $p1->uuid,
                'quantity'     => 1,
            ])
            ->assertOk();

        $this->assertDatabaseMissing('wishlists', [
            'user_id'    => $customer->id,
            'product_id' => $p1->id,
        ]);
    }

    public function test_vendor_can_view_users_first_with_their_wishlisted_products(): void
    {
        $vendorUserA = User::factory()->create(['status' => 'active']);
        $vendorUserA->assignRole('vendor');
        $vendorA = Vendor::factory()->create([
            'user_id'   => $vendorUserA->id,
            'shop_name' => 'Seller Alpha',
            'slug'      => 'seller-alpha',
            'status'    => 'active',
        ]);

        $vendorUserB = User::factory()->create(['status' => 'active']);
        $vendorUserB->assignRole('vendor');
        $vendorB = Vendor::factory()->create([
            'user_id'   => $vendorUserB->id,
            'shop_name' => 'Seller Beta',
            'slug'      => 'seller-beta',
            'status'    => 'active',
        ]);

        $customer1 = User::factory()->create([
            'name'   => 'Rahim Shopper',
            'email'  => 'rahim@example.com',
            'phone'  => '01711111111',
            'status' => 'active',
        ]);
        $customer2 = User::factory()->create([
            'name'   => 'Karim Buyer',
            'email'  => 'karim@example.com',
            'phone'  => '01822222222',
            'status' => 'active',
        ]);
        $category = Category::factory()->create();

        $alphaProduct = Product::factory()->create([
            'vendor_id'           => $vendorA->id,
            'category_id'         => $category->id,
            'name'                => 'Alpha Studio Mic',
            'status'              => 'active',
            'stock_quantity'      => 3,
            'low_stock_threshold' => 5,
        ]);

        $platformLinked = Product::factory()->create([
            'vendor_id'      => null,
            'category_id'    => $category->id,
            'name'           => 'Platform Shared Stand',
            'status'         => 'active',
            'stock_quantity' => 20,
        ]);
        VendorProductPrice::create([
            'vendor_id'      => $vendorA->id,
            'product_id'     => $platformLinked->id,
            'price'          => 59.00,
            'stock_quantity' => 20,
            'is_active'      => true,
        ]);

        $betaProduct = Product::factory()->create([
            'vendor_id'   => $vendorB->id,
            'category_id' => $category->id,
            'name'        => 'Beta Secret Item',
            'status'      => 'active',
        ]);

        // customer1 wishlists 2 vendorA products + 1 vendorB product; customer2 wishlists 1 vendorA product
        $this->actingAs($customer1, 'sanctum')->postJson('/api/v1/wishlist', ['product_uuid' => $alphaProduct->uuid])->assertOk();
        $this->actingAs($customer1, 'sanctum')->postJson('/api/v1/wishlist', ['product_uuid' => $platformLinked->uuid])->assertOk();
        $this->actingAs($customer2, 'sanctum')->postJson('/api/v1/wishlist', ['product_uuid' => $alphaProduct->uuid])->assertOk();
        $this->actingAs($customer1, 'sanctum')->postJson('/api/v1/wishlist', ['product_uuid' => $betaProduct->uuid])->assertOk();

        // Non-vendor customer cannot access vendor wishlist endpoint
        $this->actingAs($customer1, 'sanctum')
            ->getJson('/api/v1/vendor/wishlist-products')
            ->assertStatus(403);

        // Vendor A sees customer-first rows sorted by most_wishlists: customer1 (2 items) then customer2 (1 item)
        $res = $this->actingAs($vendorUserA, 'sanctum')
            ->getJson('/api/v1/vendor/wishlist-products?sort=most_wishlists')
            ->assertOk()
            ->assertJsonPath('summary.unique_customers_count', 2)
            ->assertJsonPath('summary.total_wishlists', 3)
            ->assertJsonPath('summary.wishlisted_products_count', 2)
            ->assertJsonPath('summary.low_or_out_of_stock_count', 1)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.user.name', 'Rahim Shopper')
            ->assertJsonPath('data.0.user.email', 'rahim@example.com')
            ->assertJsonPath('data.0.user.phone', '01711111111')
            ->assertJsonPath('data.0.wishlisted_count', 2)
            ->assertJsonCount(2, 'data.0.products')
            ->assertJsonPath('data.1.user.name', 'Karim Buyer')
            ->assertJsonPath('data.1.wishlisted_count', 1);

        // Search by customer name filters cleanly
        $this->actingAs($vendorUserA, 'sanctum')
            ->getJson('/api/v1/vendor/wishlist-products?search=Karim')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.uuid', $customer2->uuid);

        // Vendor B's product must never appear inside Vendor A's products list
        $raw = json_encode($res->json());
        $this->assertStringNotContainsString('Beta Secret Item', $raw);
    }
}

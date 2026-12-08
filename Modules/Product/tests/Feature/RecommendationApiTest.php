<?php

namespace Modules\Product\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Models\Category;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductCooccurrence;
use Modules\Product\Services\RecommendationService;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P6 — recommendations: "also bought" from order co-occurrence, with a
 * category-based similar fallback, served publicly per product.
 */
class RecommendationApiTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;

    private Category $category;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendor = Vendor::factory()->create(['status' => 'active']);
        $this->category = Category::factory()->create();

        $this->product = $this->product('Camera', 'camera');
    }

    private function product(string $name, string $slug, array $overrides = []): Product
    {
        return Product::factory()->create(array_merge([
            'vendor_id' => $this->vendor->id,
            'category_id' => $this->category->id,
            'name' => $name,
            'slug' => $slug,
            'status' => 'active',
            'price' => 100,
            'stock_status' => 'in_stock',
        ], $overrides));
    }

    public function test_compute_builds_also_bought_pairs_from_order_history(): void
    {
        $lens = $this->product('Lens', 'lens');
        $tripod = $this->product('Tripod', 'tripod');

        $order = Order::factory()->create();

        foreach ([$this->product->id, $lens->id, $tripod->id] as $productId) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $productId,
                'product_name' => 'Item',
                'product_sku' => 'SKU-' . $productId,
                'unit_price' => 100,
                'quantity' => 1,
                'subtotal' => 100,
            ]);
        }

        $pairs = app(RecommendationService::class)->compute();

        // Three products in one order produce six directed pairs.
        $this->assertSame(6, $pairs);
        $this->assertDatabaseHas('product_cooccurrence', [
            'product_id' => $this->product->id,
            'related_product_id' => $lens->id,
            'score' => 1,
        ]);
    }

    public function test_recommendations_return_also_bought_then_similar_products(): void
    {
        $bought = $this->product('Lens', 'lens');
        $similar = $this->product('Camera Two', 'camera-two');

        ProductCooccurrence::create([
            'product_id' => $this->product->id,
            'related_product_id' => $bought->id,
            'score' => 12,
            'computed_at' => now(),
        ]);

        $this->getJson("/api/v1/products/{$this->product->slug}/recommendations")
            ->assertOk()
            ->assertJsonPath('data.also_bought.0.slug', 'lens')
            ->assertJsonFragment(['slug' => 'camera-two']);
    }

    public function test_the_product_itself_is_never_recommended(): void
    {
        $this->product('Lens', 'lens');

        $response = $this->getJson("/api/v1/products/{$this->product->slug}/recommendations")
            ->assertOk()
            ->json('data');

        $slugs = collect($response['also_bought'])->pluck('slug')
            ->merge(collect($response['similar'])->pluck('slug'));

        $this->assertFalse($slugs->contains($this->product->slug));
    }

    public function test_recommendations_for_an_unknown_product_are_404(): void
    {
        $this->getJson('/api/v1/products/does-not-exist/recommendations')->assertNotFound();
    }
}

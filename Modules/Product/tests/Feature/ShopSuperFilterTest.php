<?php

namespace Modules\Product\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Models\Brand;
use Modules\Catalog\Models\Category;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

class ShopSuperFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_shop_filters_and_cursor_infinite_pagination_with_super_filters(): void
    {
        $parentCategory = Category::factory()->create([
            'name'      => 'Electronics',
            'slug'      => 'electronics',
            'is_active' => true,
            'status'    => 'approved',
        ]);
        $childCategory = Category::factory()->create([
            'parent_id' => $parentCategory->id,
            'name'      => 'Audio',
            'slug'      => 'audio',
            'is_active' => true,
            'status'    => 'approved',
        ]);

        $brand = Brand::factory()->create([
            'name'      => 'SoundPro',
            'slug'      => 'soundpro',
            'is_active' => true,
            'status'    => 'approved',
        ]);

        $vendor = Vendor::factory()->create([
            'shop_name' => 'GadgetHub',
            'slug'      => 'gadgethub',
            'status'    => 'approved',
        ]);

        $matching1 = Product::factory()->create([
            'category_id'     => $childCategory->id,
            'brand_id'        => $brand->id,
            'vendor_id'       => $vendor->id,
            'name'            => 'Studio Wireless Headphones',
            'price'           => 250,
            'sale_price'      => 190,
            'effective_price' => 190,
            'stock_quantity'  => 10,
            'total_stock'     => 10,
            'average_rating'  => 4.8,
            'is_featured'     => true,
            'status'          => 'active',
        ]);

        $matching2 = Product::factory()->create([
            'category_id'     => $childCategory->id,
            'brand_id'        => $brand->id,
            'vendor_id'       => $vendor->id,
            'name'            => 'Studio Earbuds Lite',
            'price'           => 120,
            'sale_price'      => 95,
            'effective_price' => 95,
            'stock_quantity'  => 8,
            'total_stock'     => 8,
            'average_rating'  => 4.5,
            'is_featured'     => false,
            'status'          => 'active',
        ]);

        // Platform-owned non-matching product
        Product::factory()->create([
            'category_id'     => $parentCategory->id,
            'vendor_id'       => null,
            'name'            => 'Official Laptop Stand',
            'price'           => 60,
            'effective_price' => 60,
            'stock_quantity'  => 5,
            'total_stock'     => 5,
            'status'          => 'active',
        ]);

        // 1. Dynamic shop filters metadata endpoint
        $this->getJson('/api/v1/products/filters')
            ->assertOk()
            ->assertJsonPath('data.counts.total', 3)
            ->assertJsonPath('data.counts.on_sale', 2)
            ->assertJsonPath('data.brands.0.slug', 'soundpro')
            ->assertJsonPath('data.vendors.0.slug', 'gadgethub');

        // 2. Super-filtered + cursor pagination infinite load batch 1
        $firstBatch = $this->getJson('/api/v1/products?category=electronics&brand=soundpro&vendor=gadgethub&on_sale=1&in_stock=1&rating=4&pagination=cursor&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('pagination.has_more', true)
            ->assertJsonPath('pagination.total', 2);

        $cursor = $firstBatch->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor);

        // 3. Cursor infinite load batch 2
        $secondBatch = $this->getJson("/api/v1/products?category=electronics&brand=soundpro&vendor=gadgethub&on_sale=1&in_stock=1&rating=4&pagination=cursor&per_page=1&cursor={$cursor}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('pagination.has_more', false);

        $ids = [
            $firstBatch->json('data.0.id'),
            $secondBatch->json('data.0.id'),
        ];
        $this->assertContains($matching1->id, $ids);
        $this->assertContains($matching2->id, $ids);
    }
}

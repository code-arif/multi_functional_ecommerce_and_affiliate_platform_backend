<?php

namespace Modules\Product\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\Catalog\Database\Seeders\BrandSeeder;
use Modules\Catalog\Database\Seeders\CategorySeeder;
use Modules\Catalog\Models\Brand;
use Modules\Catalog\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductAttribute;
use Modules\Product\Models\ProductAttributeValue;
use Modules\Product\Models\ProductImage;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\VendorProductPrice;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Models\Vendor;

class ProductDatabaseSeeder extends Seeder
{
    /**
     * Seed 160 active products (mix of simple & variable, platform & vendor-owned)
     * across categories, brands, and 10 verified sellers.
     */
    public function run(): void
    {
        if (Category::count() === 0) {
            $this->call(CategorySeeder::class);
        }
        if (Brand::count() === 0) {
            $this->call(BrandSeeder::class);
        }
        if (Vendor::active()->count() < 10) {
            $this->call(VendorDatabaseSeeder::class);
        }

        $categories = Category::active()->where('status', 'approved')->get();
        $brands = Brand::active()->where('status', 'approved')->get();
        $vendors = Vendor::active()->with('user')->get();
        $adminId = User::whereHas('roles', fn($q) => $q->whereIn('name', ['super-admin', 'admin']))->value('id');

        if ($categories->isEmpty() || $brands->isEmpty() || $vendors->isEmpty()) {
            $this->command?->warn('ProductDatabaseSeeder: missing categories, brands, or vendors.');
            return;
        }

        $catalogTitles = [
            'Pro Max Wireless Headphones',
            '4K Aerial GPS Drone',
            'UltraSlim Business Laptop',
            'AMOLED Fitness Smartwatch',
            'Mechanical RGB Gaming Keyboard',
            'GaN 100W Fast USB-C Charger',
            'Mirrorless Cinema Camera',
            'Portable Bluetooth Speaker',
            'Curved 165Hz Gaming Monitor',
            'Smart Home Security Camera',
            'Espresso Barista Coffee Maker',
            'Air Fryer Convection Oven',
            'Running Performance Sneakers',
            'Cotton Oxford Tailored Shirt',
            'Active Noise Cancelling Earbuds',
            'Carbon Fiber Travel Tripod',
            'MagSafe 20000mAh Power Bank',
            'Ergonomic Vertical Wireless Mouse',
            'Vitamin C Brightening Serum',
            'Adjustable Dumbbell Weight Set',
        ];

        $adjectives = [
            'Apex', 'Nova', 'Hyper', 'Elite', 'Prime', 'Vortex', 'Aero', 'Pulse',
            'Fusion', 'Zenith', 'Titan', 'Chrono', 'Swift', 'Lumen', 'Quantum', 'Sonic',
        ];

        $totalProducts = 160;

        for ($i = 1; $i <= $totalProducts; $i++) {
            $category = $categories->get(($i - 1) % $categories->count());
            $brand = $brands->get(($i - 1) % $brands->count());
            $ownerVendor = $vendors->get(($i - 1) % $vendors->count());

            // Every 5th product is platform-owned (multi-vendor linkable); remaining 4/5 are vendor-owned
            $isPlatformProduct = $i % 5 === 0;
            $isVariable = $i % 4 === 0;

            $baseTitle = $catalogTitles[($i - 1) % count($catalogTitles)];
            $adj = $adjectives[($i - 1) % count($adjectives)];
            $name = "{$brand->name} {$adj} {$baseTitle} #{$i}";
            $slug = Str::slug("zenvex-{$brand->slug}-{$adj}-{$baseTitle}-{$i}");
            $sku = sprintf('ZVX-%04d-%s', $i, strtoupper(substr($brand->slug, 0, 3)));

            $price = round(fake()->randomFloat(2, 25, 1450), 2);
            $hasSale = fake()->boolean(45);
            $salePrice = $hasSale ? round($price * fake()->randomFloat(2, 0.72, 0.90), 2) : null;
            $stock = fake()->numberBetween(8, 120);

            $product = Product::updateOrCreate(
                ['sku' => $sku],
                [
                    'category_id'         => $category->id,
                    'brand_id'            => $brand->id,
                    'vendor_id'           => $isPlatformProduct ? null : $ownerVendor->id,
                    'created_by'          => $isPlatformProduct ? $adminId : $ownerVendor->user_id,
                    'updated_by'          => $isPlatformProduct ? $adminId : $ownerVendor->user_id,
                    'name'                => $name,
                    'slug'                => $slug,
                    'type'                => $isVariable ? 'variable' : 'simple',
                    'price'               => $price,
                    'sale_price'          => $salePrice,
                    'cost_price'          => round($price * 0.62, 2),
                    'stock_quantity'      => $stock,
                    'low_stock_threshold' => 5,
                    'manage_stock'        => true,
                    'stock_status'        => 'in_stock',
                    'short_description'   => fake()->sentence(14),
                    'description'         => '<p>' . fake()->paragraph(3) . '</p><ul><li>' . fake()->sentence(8) . '</li><li>' . fake()->sentence(8) . '</li><li>Official brand warranty included.</li></ul>',
                    'average_rating'      => round(fake()->randomFloat(2, 3.8, 5.0), 2),
                    'total_reviews'       => fake()->numberBetween(3, 180),
                    'total_sold'          => fake()->numberBetween(5, 650),
                    'weight'              => round(fake()->randomFloat(2, 0.25, 4.5), 2),
                    'weight_unit'         => 'kg',
                    'tags'                => [Str::slug($category->name), Str::slug($brand->name), $isVariable ? 'variable' : 'featured'],
                    'is_featured'         => $i <= 32 || fake()->boolean(20),
                    'is_new'              => $i > 120 || fake()->boolean(25),
                    'is_bestseller'       => $i % 6 === 0,
                    'meta_title'          => "{$name} | Z-SHOP",
                    'meta_description'    => fake()->sentence(15),
                    'meta_keywords'       => "{$brand->name}, {$category->name}, online shopping",
                    'status'              => 'active',
                    'published_at'        => now()->subDays($totalProducts - $i),
                ]
            );

            // Ensure gallery placeholder rows exist idempotently
            if ($product->images()->count() === 0) {
                ProductImage::create([
                    'product_id' => $product->id,
                    'image_path' => 'images/no_image.jpg',
                    'alt_text'   => $product->name,
                    'is_primary' => true,
                    'sort_order' => 0,
                ]);
            }

            // Build variations cleanly for variable products
            if ($isVariable && $product->variants()->count() === 0) {
                $colorAttr = ProductAttribute::create([
                    'product_id' => $product->id,
                    'name'       => 'Color',
                    'sort_order' => 0,
                ]);

                $editionAttr = ProductAttribute::create([
                    'product_id' => $product->id,
                    'name'       => 'Edition',
                    'sort_order' => 1,
                ]);

                $colors = ['Obsidian Black', 'Arctic Silver', 'Forest Green'];
                foreach ($colors as $cIdx => $colorName) {
                    ProductAttributeValue::create([
                        'product_attribute_id' => $colorAttr->id,
                        'value'                => $colorName,
                        'sort_order'           => $cIdx,
                    ]);
                }

                $editions = ['Standard', 'Pro'];
                foreach ($editions as $eIdx => $editionName) {
                    ProductAttributeValue::create([
                        'product_attribute_id' => $editionAttr->id,
                        'value'                => $editionName,
                        'sort_order'           => $eIdx,
                    ]);
                }

                $vIndex = 0;
                foreach ($colors as $colorName) {
                    foreach ($editions as $editionName) {
                        $variantPrice = round($price + ($editionName === 'Pro' ? 35 : 0), 2);
                        $variantSale = $salePrice ? round($variantPrice * 0.85, 2) : null;

                        ProductVariant::create([
                            'product_id'     => $product->id,
                            'sku'            => "{$sku}-V" . ($vIndex + 1),
                            'name'           => "{$colorName} / {$editionName}",
                            'attributes'     => ['Color' => $colorName, 'Edition' => $editionName],
                            'price'          => $variantPrice,
                            'sale_price'     => $variantSale,
                            'stock_quantity' => fake()->numberBetween(4, 30),
                            'is_active'      => true,
                            'sort_order'     => $vIndex++,
                        ]);
                    }
                }

                $product->syncVariantMetrics();
                $product->refresh();
            }

            // Create vendor pricing rows (owning vendor + extra sellers for shared platform products)
            $assignedVendors = $isPlatformProduct
                ? $vendors->random(min(2, $vendors->count()))
                : collect([$ownerVendor]);

            foreach ($assignedVendors as $vIdx => $seller) {
                $offerPrice = round(($product->price ?? $product->min_price ?? 50) + ($vIdx * 3), 2);
                $offerSale = $product->sale_price ? round($offerPrice * 0.88, 2) : null;

                VendorProductPrice::updateOrCreate(
                    [
                        'vendor_id'  => $seller->id,
                        'product_id' => $product->id,
                    ],
                    [
                        'price'               => $offerPrice,
                        'sale_price'          => $offerSale,
                        'stock_quantity'      => $product->total_stock ?? $stock,
                        'low_stock_threshold' => 5,
                        'manage_stock'        => true,
                        'is_active'           => true,
                    ]
                );
            }
        }

        $this->command?->info("ProductDatabaseSeeder: {$totalProducts} products seeded across {$vendors->count()} verified sellers.");
    }
}

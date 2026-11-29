<?php

namespace Modules\Product\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Product\Models\Product;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        $name = ucwords($this->faker->words(3, true));
        $price = $this->faker->randomFloat(2, 20, 1500);
        $hasSale = $this->faker->boolean(45);
        $salePrice = $hasSale ? round($price * $this->faker->randomFloat(2, 0.7, 0.92), 2) : null;
        $stock = $this->faker->numberBetween(5, 120);

        return [
            'category_id'         => null,
            'brand_id'            => null,
            'vendor_id'           => null,
            'name'                => $name,
            'slug'                => Str::slug($name) . '-' . strtolower(Str::random(5)),
            'sku'                 => 'SKU-' . strtoupper(Str::random(8)),
            'type'                => 'simple',
            'price'               => $price,
            'sale_price'          => $salePrice,
            'cost_price'          => round($price * 0.65, 2),
            'effective_price'     => $salePrice ?? $price,
            'min_price'           => $salePrice ?? $price,
            'max_price'           => $salePrice ?? $price,
            'stock_quantity'      => $stock,
            'total_stock'         => $stock,
            'low_stock_threshold' => 5,
            'manage_stock'        => true,
            'stock_status'        => 'in_stock',
            'short_description'   => $this->faker->sentence(12),
            'description'         => '<p>' . $this->faker->paragraph(3) . '</p><ul><li>' . $this->faker->sentence(6) . '</li><li>' . $this->faker->sentence(6) . '</li></ul>',
            'thumbnail'           => null,
            'has_video'           => false,
            'average_rating'      => $this->faker->randomFloat(2, 3.5, 5.0),
            'total_reviews'       => $this->faker->numberBetween(0, 120),
            'total_sold'          => $this->faker->numberBetween(0, 450),
            'weight'              => $this->faker->randomFloat(2, 0.2, 5.0),
            'weight_unit'         => 'kg',
            'tags'                => $this->faker->words(3),
            'is_featured'         => $this->faker->boolean(25),
            'is_new'              => $this->faker->boolean(30),
            'is_bestseller'       => $this->faker->boolean(20),
            'meta_title'          => $name,
            'meta_description'    => $this->faker->sentence(14),
            'meta_keywords'       => implode(', ', $this->faker->words(4)),
            'status'              => 'active',
            'published_at'        => now(),
        ];
    }
}

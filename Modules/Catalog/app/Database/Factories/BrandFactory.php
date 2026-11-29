<?php

namespace Modules\Catalog\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Catalog\Models\Brand;

/**
 * @extends Factory<Brand>
 */
class BrandFactory extends Factory
{
    protected $model = Brand::class;

    public function definition(): array
    {
        $name = ucwords($this->faker->unique()->company());

        return [
            'name'             => $name,
            'slug'             => Str::slug($name) . '-' . strtolower(Str::random(4)),
            'description'      => $this->faker->paragraph(2),
            'logo'             => null,
            'banner'           => null,
            'website'          => $this->faker->url(),
            'meta_title'       => "{$name} Official Store",
            'meta_description' => $this->faker->sentence(14),
            'sort_order'       => $this->faker->numberBetween(0, 50),
            'is_active'        => true,
            'is_featured'      => $this->faker->boolean(35),
            'status'           => 'approved',
        ];
    }
}

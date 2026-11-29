<?php

namespace Modules\Catalog\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Catalog\Models\Category;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    protected $model = Category::class;

    public function definition(): array
    {
        $name = ucwords($this->faker->unique()->words(2, true));

        return [
            'parent_id'        => null,
            'name'             => $name,
            'slug'             => Str::slug($name) . '-' . strtolower(Str::random(4)),
            'description'      => $this->faker->paragraph(2),
            'icon'             => $this->faker->randomElement(['laptop', 'smartphone', 'camera', 'headphones', 'watch', 'cpu']),
            'image'            => null,
            'banner'           => null,
            'meta_title'       => "{$name} — Shop Online",
            'meta_description' => $this->faker->sentence(14),
            'meta_keywords'    => implode(', ', $this->faker->words(4)),
            'sort_order'       => $this->faker->numberBetween(0, 50),
            'is_featured'      => $this->faker->boolean(30),
            'is_active'        => true,
            'status'           => 'approved',
            'commission_rate'  => $this->faker->randomFloat(2, 2, 12),
            'depth'            => 0,
        ];
    }
}

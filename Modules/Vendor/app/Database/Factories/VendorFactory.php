<?php

namespace Modules\Vendor\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Vendor\Models\Vendor;

/**
 * @extends Factory<Vendor>
 */
class VendorFactory extends Factory
{
    protected $model = Vendor::class;

    public function definition(): array
    {
        $shopName = $this->faker->unique()->company() . ' Store';

        return [
            'user_id'         => User::factory(),
            'shop_name'       => $shopName,
            'slug'            => Str::slug($shopName) . '-' . strtolower(Str::random(4)),
            'email'           => $this->faker->unique()->companyEmail(),
            'phone'           => '017' . $this->faker->numerify('########'),
            'description'     => $this->faker->paragraph(2),
            'logo'            => null,
            'banner'          => null,
            'status'          => 'active',
            'commission_rate' => $this->faker->randomFloat(2, 5, 15),
            'commission_type' => 'percentage',
            'wallet_balance'  => 0,
            'total_earned'    => 0,
            'total_withdrawn' => 0,
            'approved_at'     => now(),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn () => [
            'status'      => 'pending',
            'approved_at' => null,
        ]);
    }
}

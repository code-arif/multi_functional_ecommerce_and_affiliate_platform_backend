<?php

namespace Modules\Vendor\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Models\Category;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAddress;
use Modules\Vendor\Models\VendorProfile;
use Tests\TestCase;

class PublicVendorStorefrontTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_vendor_storefront_endpoint_returns_products_without_private_financial_fields(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $vendor = Vendor::factory()->create([
            'user_id'         => $user->id,
            'shop_name'       => 'TechGalaxy Direct',
            'slug'            => 'techgalaxy-direct',
            'status'          => 'active',
            'wallet_balance'  => 9500.50,
            'commission_rate' => 12.50,
            'approved_at'     => now(),
        ]);

        VendorProfile::create([
            'vendor_id'                    => $vendor->id,
            'business_registration_number' => 'SECRET-REG-999',
            'tax_id'                       => 'SECRET-TIN-999',
            'return_policy'                => '7-day easy replacement',
            'shipping_policy'              => 'Ships within 24 hours',
            'is_featured'                  => true,
        ]);

        VendorAddress::create([
            'vendor_id'      => $vendor->id,
            'label'          => 'Warehouse',
            'address_line_1' => 'Secret Street 42',
            'city'           => 'Dhaka',
            'country'        => 'Bangladesh',
            'is_default'     => true,
        ]);

        $category = Category::factory()->create(['name' => 'Audio', 'slug' => 'audio']);

        Product::factory()->create([
            'vendor_id'   => $vendor->id,
            'category_id' => $category->id,
            'name'        => 'Studio Wireless Headphones',
            'status'      => 'active',
            'price'       => 199.00,
        ]);

        Product::factory()->create([
            'vendor_id'   => $vendor->id,
            'category_id' => $category->id,
            'name'        => 'Hidden Draft Item',
            'status'      => 'draft',
            'price'       => 99.00,
        ]);

        $response = $this->getJson('/api/v1/vendors/techgalaxy-direct')
            ->assertOk()
            ->assertJsonPath('data.slug', 'techgalaxy-direct')
            ->assertJsonPath('data.shop_name', 'TechGalaxy Direct')
            ->assertJsonPath('data.is_verified', true)
            ->assertJsonPath('data.location', 'Dhaka, Bangladesh')
            ->assertJsonPath('data.products_count', 1)
            ->assertJsonCount(1, 'data.products.items')
            ->assertJsonPath('data.products.items.0.name', 'Studio Wireless Headphones');

        $payload = $response->json('data');
        $this->assertArrayNotHasKey('wallet_balance', $payload);
        $this->assertArrayNotHasKey('commission_rate', $payload);
        $this->assertArrayNotHasKey('user_id', $payload);
        $this->assertArrayNotHasKey('addresses', $payload);
        $this->assertArrayNotHasKey('tax_id', $payload);
    }

    public function test_pending_vendor_is_not_exposed_publicly(): void
    {
        Vendor::factory()->pending()->create([
            'shop_name' => 'Unapproved Shop',
            'slug'      => 'unapproved-shop',
        ]);

        $this->getJson('/api/v1/vendors/unapproved-shop')->assertStatus(404);
    }
}

<?php

namespace Modules\Promotions\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Catalog\Models\Category;
use Modules\Product\Models\Product;
use Modules\Promotions\Exceptions\FlashSaleException;
use Modules\Promotions\Models\FlashSaleItem;
use Modules\Promotions\Models\Promotion;
use Modules\Promotions\Services\FlashSaleService;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P6 — flash-sale stock pools: configuration, per-user limits, and the atomic
 * reservation that makes overselling impossible.
 */
class FlashSalePoolTest extends TestCase
{
    use RefreshDatabase;

    private Promotion $sale;

    private Product $product;

    private FlashSaleService $service;

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $vendor = Vendor::factory()->create(['status' => 'active']);
        $category = Category::factory()->create();

        $this->product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'category_id' => $category->id,
            'status' => 'active',
            'price' => 100,
            'stock_quantity' => 100,
            'stock_status' => 'in_stock',
        ]);

        $this->sale = Promotion::create([
            'name' => 'Flash Friday',
            'type' => 'flash_sale',
            'discount_type' => 'percentage',
            'discount_value' => 30,
            'applies_to' => 'all',
            'is_active' => true,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
        ]);

        $this->service = app(FlashSaleService::class);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin-flash@example.com',
            'phone' => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->admin->assignRole('super-admin');

        $this->customer = User::create([
            'name' => 'Buyer',
            'email' => 'buyer-flash@example.com',
            'phone' => '+88018' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->customer->assignRole('customer');
    }

    private function pool(int $stock = 5, int $perUser = 10): FlashSaleItem
    {
        return FlashSaleItem::create([
            'promotion_id' => $this->sale->id,
            'product_id' => $this->product->id,
            'variant_id' => null,
            'sale_price' => 70,
            'stock_pool' => $stock,
            'sold_count' => 0,
            'per_user_limit' => $perUser,
            'is_active' => true,
        ]);
    }

    public function test_a_pool_reports_its_remaining_stock(): void
    {
        $item = $this->pool(5);

        $this->assertSame(5, $item->remaining);
        $this->assertFalse($item->is_exhausted);
    }

    public function test_configure_creates_and_then_updates_the_same_pool(): void
    {
        $created = $this->service->configure($this->sale, [[
            'product_id' => $this->product->id,
            'variant_id' => null,
            'sale_price' => 70,
            'stock_pool' => 5,
            'per_user_limit' => 2,
        ]]);

        $this->assertCount(1, $created);
        $this->assertSame(5, $created->first()->stock_pool);

        $updated = $this->service->configure($this->sale, [[
            'product_id' => $this->product->id,
            'variant_id' => null,
            'sale_price' => 65,
            'stock_pool' => 9,
            'per_user_limit' => 3,
        ]]);

        $this->assertCount(1, $updated);
        $this->assertSame(9, $updated->first()->stock_pool);
        $this->assertSame(1, FlashSaleItem::count());
    }

    public function test_admin_can_configure_pools_through_the_api(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/promotions/{$this->sale->uuid}/flash-items", [
                'items' => [[
                    'product_id' => $this->product->id,
                    'sale_price' => 70,
                    'stock_pool' => 4,
                    'per_user_limit' => 2,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.remaining', 4);

        $this->assertSame(4, FlashSaleItem::first()->stock_pool);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/admin/promotions/{$this->sale->uuid}/flash-items")
            ->assertOk()
            ->assertJsonPath('data.0.stock_pool', 4);
    }

    public function test_configure_refuses_to_shrink_a_pool_below_what_has_already_sold(): void
    {
        $item = $this->pool(5);
        $this->service->reserve($item, 3, $this->customer->id);

        $this->expectException(\InvalidArgumentException::class);

        $this->service->configure($this->sale, [[
            'product_id' => $this->product->id,
            'stock_pool' => 2,
        ]]);
    }

    public function test_a_reservation_claims_units_and_cannot_exceed_the_pool(): void
    {
        $item = $this->pool(5);

        $this->service->reserve($item, 3, $this->customer->id);
        $this->assertSame(3, $item->fresh()->sold_count);
        $this->assertSame(2, $item->fresh()->remaining);

        try {
            $this->service->reserve($item->fresh(), 3, $this->customer->id);
            $this->fail('The pool should not hand out more units than it holds.');
        } catch (FlashSaleException $e) {
            $this->assertSame(FlashSaleException::POOL_EXHAUSTED, $e->errorCode());
        }

        // The failed attempt changed nothing.
        $this->assertSame(3, $item->fresh()->sold_count);
        $this->assertSame(1, $item->reservations()->count());
    }

    public function test_the_per_user_limit_is_enforced_across_reservations(): void
    {
        $item = $this->pool(10, perUser: 2);

        $this->service->reserve($item, 2, $this->customer->id);

        try {
            $this->service->reserve($item->fresh(), 1, $this->customer->id);
            $this->fail('The per-user limit should have been enforced.');
        } catch (FlashSaleException $e) {
            $this->assertSame(FlashSaleException::USER_LIMIT_REACHED, $e->errorCode());
        }

        $this->assertSame(2, $item->fresh()->sold_count);
        $this->assertSame(0, $this->service->availableFor($item->fresh(), $this->customer->id));
    }

    public function test_releasing_a_reservation_returns_its_units_to_the_pool(): void
    {
        $item = $this->pool(5);
        $reservation = $this->service->reserve($item, 2, $this->customer->id);

        $this->service->release($reservation);

        $this->assertSame(0, $item->fresh()->sold_count);
        $this->assertSame(5, $item->fresh()->remaining);
        $this->assertSame('released', $reservation->fresh()->status);
    }

    public function test_the_public_flash_sale_endpoint_lists_pools_with_remaining_stock(): void
    {
        $item = $this->pool(5);
        $this->service->reserve($item, 2, $this->customer->id);

        // A sale with no pools is not a flash sale the storefront can render.
        Promotion::create([
            'name' => 'Empty Sale',
            'type' => 'flash_sale',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'applies_to' => 'all',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/flash-sales')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Flash Friday')
            ->assertJsonPath('data.0.items.0.remaining', 3)
            ->assertJsonPath('data.0.items.0.sold_count', 2);
    }
}

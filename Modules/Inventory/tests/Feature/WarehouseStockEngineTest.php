<?php

namespace Modules\Inventory\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Cart\Models\Cart;
use Modules\Inventory\Models\InventoryLog;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Models\Order;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WarehouseStockEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $vendorUser;
    private Vendor $vendor;
    private User $customer;
    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $vendorRole = Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
        $this->vendorUser = User::factory()->create(['status' => 'active']);
        $this->vendorUser->assignRole($vendorRole);
        $this->vendor = Vendor::factory()->create([
            'user_id' => $this->vendorUser->id,
            'status'  => 'active',
        ]);

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['inventory.view', 'inventory.manage', 'orders.manage'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }
        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active']);

        $this->product = Product::create([
            'vendor_id'           => $this->vendor->id,
            'name'                => 'Multi-Warehouse Test SKU',
            'slug'                => 'multi-wh-sku',
            'sku'                 => 'MW-SKU-01',
            'type'                => 'simple',
            'price'               => 250.00,
            'stock_quantity'      => 20,
            'low_stock_threshold' => 3,
            'manage_stock'        => true,
            'stock_status'        => 'in_stock',
            'status'              => 'active',
        ]);
    }

    public function test_checkout_reserves_warehouse_stock_and_cancel_releases_with_inventory_log(): void
    {
        // Configure Dhaka Hub warehouse
        $dhakaWh = Warehouse::create([
            'vendor_id'  => $this->vendor->id,
            'name'       => 'Dhaka Fulfillment Center',
            'slug'       => 'dhk-fc-' . $this->vendor->id,
            'code'       => 'WH-DHK',
            'city'       => 'Dhaka',
            'priority'   => 1,
            'is_default' => true,
            'is_active'  => true,
        ]);

        // Put 20 units in Dhaka Warehouse
        $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson('/api/v1/vendor/inventory/adjust', [
                'warehouse_uuid' => $dhakaWh->uuid,
                'product_uuid'   => $this->product->uuid,
                'quantity'       => 0, // force validation vs nonzero -> use +5 adjust
            ])->assertStatus(422);

        // Seed 10 more units (+10 on top of initial 20 catalog seed = 30)
        $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson('/api/v1/vendor/inventory/adjust', [
                'warehouse_uuid' => $dhakaWh->uuid,
                'product_uuid'   => $this->product->uuid,
                'quantity'       => 10,
                'bin_location'   => 'B-02',
                'notes'          => 'Initial restock',
            ])->assertOk();

        $this->assertEquals(30, $this->product->fresh()->stock_quantity);

        $cart = Cart::create(['user_id' => $this->customer->id]);
        $cart->items()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 4,
            'unit_price'  => 250.00,
            'total_price' => 1000.00,
        ]);

        // Checkout reserves 4 units instead of permanent deduction yet
        $chk = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => [
                    'recipient_name' => 'Buyer',
                    'phone'          => '01700000000',
                    'address_line1'  => 'Dhanmondi 27',
                    'city'           => 'Dhaka',
                    'country'        => 'Bangladesh',
                ],
                'payment_method' => 'cod',
            ]);
        $chk->assertCreated();

        $order = Order::firstOrFail();
        $this->assertEquals($dhakaWh->id, $order->warehouse_id);
        $this->assertEquals('reserved', $order->stock_reservation_status);

        $whStock = WarehouseStock::where('warehouse_id', $dhakaWh->id)->where('product_id', $this->product->id)->firstOrFail();
        $this->assertEquals(30, $whStock->on_hand_quantity);
        $this->assertEquals(4, $whStock->reserved_quantity);
        $this->assertEquals(26, $this->product->fresh()->stock_quantity);

        $this->assertDatabaseHas('inventory_logs', [
            'warehouse_id' => $dhakaWh->id,
            'product_id'   => $this->product->id,
            'type'         => 'reserved',
            'reference_id' => $order->id,
        ]);

        // Cancelling order releases reserved stock back to 30
        $this->actingAs($this->vendorUser, 'sanctum')
            ->patchJson("/api/v1/vendor/orders/{$order->uuid}/status", [
                'status' => 'cancelled',
                'note'   => 'Buyer cancelled',
            ])->assertOk();

        $whStock->refresh();
        $this->assertEquals(30, $whStock->on_hand_quantity);
        $this->assertEquals(0, $whStock->reserved_quantity);
        $this->assertEquals(30, $this->product->fresh()->stock_quantity);
        $this->assertEquals('released', $order->fresh()->stock_reservation_status);

        $this->assertDatabaseHas('inventory_logs', [
            'warehouse_id' => $dhakaWh->id,
            'product_id'   => $this->product->id,
            'type'         => 'order_cancelled',
            'reference_id' => $order->id,
        ]);
    }

    public function test_vendor_warehouse_stock_transfer_and_commit_on_processing(): void
    {
        $wh1 = Warehouse::create([
            'vendor_id'  => $this->vendor->id,
            'name'       => 'Warehouse A',
            'slug'       => 'wh-a-' . $this->vendor->id,
            'code'       => 'WH-A',
            'city'       => 'Dhaka',
            'is_default' => true,
            'is_active'  => true,
        ]);
        $wh2 = Warehouse::create([
            'vendor_id' => $this->vendor->id,
            'name'      => 'Warehouse B',
            'slug'      => 'wh-b-' . $this->vendor->id,
            'code'      => 'WH-B',
            'city'      => 'Chattogram',
            'is_active' => true,
        ]);

        // Add +5 to WH-A -> total 25 on hand
        $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/warehouses/{$wh1->uuid}/stocks/adjust", [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 5,
            ])->assertOk();

        // Transfer 10 units from WH-A to WH-B
        $trRes = $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson('/api/v1/vendor/inventory/transfers', [
                'from_warehouse_uuid'  => $wh1->uuid,
                'to_warehouse_uuid'    => $wh2->uuid,
                'dispatch_immediately' => true,
                'items'                => [
                    ['product_uuid' => $this->product->uuid, 'quantity' => 10],
                ],
            ]);
        $trRes->assertCreated()->assertJsonPath('data.status', 'in_transit');

        $transferUuid = $trRes->json('data.uuid');
        // While in transit, WH-A has 15 and catalog sellable is 15
        $this->assertEquals(15, $this->product->fresh()->stock_quantity);

        // Receive transfer into WH-B
        $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/inventory/transfers/{$transferUuid}/receive")
            ->assertOk()
            ->assertJsonPath('data.status', 'received');

        $this->assertEquals(25, $this->product->fresh()->stock_quantity);
        $this->assertEquals(15, WarehouseStock::where('warehouse_id', $wh1->id)->value('on_hand_quantity'));
        $this->assertEquals(10, WarehouseStock::where('warehouse_id', $wh2->id)->value('on_hand_quantity'));

        // Checkout targeting Chattogram allocates WH-B
        $cart = Cart::create(['user_id' => $this->customer->id]);
        $cart->items()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 3,
            'unit_price'  => 250.00,
            'total_price' => 750.00,
        ]);

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => [
                    'recipient_name' => 'Ctg Buyer',
                    'phone'          => '01800000000',
                    'address_line1'  => 'GEC Circle',
                    'city'           => 'Chattogram',
                    'country'        => 'Bangladesh',
                ],
                'payment_method' => 'cod',
            ])->assertCreated();

        $order = Order::firstOrFail();
        $this->assertEquals($wh2->id, $order->warehouse_id);

        // Transition to processing commits the 3-unit reservation cleanly
        $this->actingAs($this->vendorUser, 'sanctum')
            ->patchJson("/api/v1/vendor/orders/{$order->uuid}/status", ['status' => 'processing'])
            ->assertOk();

        $wh2Stock = WarehouseStock::where('warehouse_id', $wh2->id)->firstOrFail();
        $this->assertEquals(7, $wh2Stock->on_hand_quantity);
        $this->assertEquals(0, $wh2Stock->reserved_quantity);
        $this->assertEquals('committed', $order->fresh()->stock_reservation_status);

        // Admin creates a platform hub
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/inventory/warehouses', [
                'name'             => 'National Hub 01',
                'fulfillment_type' => 'platform_hub',
                'city'             => 'Dhaka',
            ])->assertCreated();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/inventory/warehouse-stocks')
            ->assertOk();
    }
}

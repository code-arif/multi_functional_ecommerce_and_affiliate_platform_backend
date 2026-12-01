<?php

namespace Modules\Orders\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Models\OrderPackage;
use Modules\Orders\Services\OrderSlaService;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DarazOrderPipelineTest extends TestCase
{
    use RefreshDatabase;

    private User $vendorUser;
    private Vendor $vendor;
    private User $customer;
    private User $admin;
    private Warehouse $wh1;
    private Warehouse $wh2;
    private Product $productA;
    private Product $productB;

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
        foreach (['orders.view', 'orders.manage'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }
        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active']);

        $this->wh1 = Warehouse::create([
            'vendor_id'  => $this->vendor->id,
            'name'       => 'Dhaka WH',
            'slug'       => 'dhk-wh-' . $this->vendor->id,
            'code'       => 'WH-DHK',
            'is_default' => true,
            'is_active'  => true,
        ]);
        $this->wh2 = Warehouse::create([
            'vendor_id' => $this->vendor->id,
            'name'      => 'Sylhet WH',
            'slug'      => 'syl-wh-' . $this->vendor->id,
            'code'      => 'WH-SYL',
            'is_active' => true,
        ]);

        $this->productA = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'SKU Alpha',
            'slug'           => 'sku-alpha',
            'sku'            => 'ALPHA-1',
            'type'           => 'simple',
            'price'          => 100.00,
            'stock_quantity' => 10,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        $this->productB = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'SKU Beta',
            'slug'           => 'sku-beta',
            'sku'            => 'BETA-2',
            'type'           => 'simple',
            'price'          => 200.00,
            'stock_quantity' => 10,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);
    }

    public function test_vendor_can_pack_split_packages_mark_ready_to_ship_and_print_slip(): void
    {
        $order = Order::create([
            'user_id'                  => $this->customer->id,
            'vendor_id'                => $this->vendor->id,
            'warehouse_id'             => $this->wh1->id,
            'stock_reservation_status' => 'reserved',
            'order_number'             => Order::generateOrderNumber(),
            'group_id'                 => Order::generateGroupId(),
            'status'                   => 'confirmed',
            'subtotal'                 => 300.00,
            'total_amount'             => 300.00,
            'payment_method'           => 'cod',
            'payment_status'           => 'pending',
            'shipping_name'            => 'Customer One',
            'shipping_phone'           => '01700000001',
            'shipping_address_line1'   => 'Banani 11',
            'shipping_city'            => 'Dhaka',
            'shipping_country'         => 'Bangladesh',
        ]);

        $itemA = OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $this->productA->id,
            'vendor_id'    => $this->vendor->id,
            'warehouse_id' => $this->wh1->id,
            'product_name' => $this->productA->name,
            'product_sku'  => $this->productA->sku,
            'unit_price'   => 100.00,
            'quantity'     => 1,
            'subtotal'     => 100.00,
        ]);

        $itemB = OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $this->productB->id,
            'vendor_id'    => $this->vendor->id,
            'warehouse_id' => $this->wh2->id,
            'product_name' => $this->productB->name,
            'product_sku'  => $this->productB->sku,
            'unit_price'   => 200.00,
            'quantity'     => 1,
            'subtotal'     => 200.00,
        ]);

        $packRes = $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/orders/{$order->uuid}/pack", [
                'mark_ready_to_ship' => true,
                'shipping_carrier'   => 'Steadfast',
                'tracking_number'    => 'SF-999111',
            ]);

        $packRes->assertOk()
            ->assertJsonPath('data.status', 'ready_to_ship');

        $this->assertEquals(2, OrderPackage::where('order_id', $order->id)->count());
        $this->assertEquals('ready_to_ship', $itemA->fresh()->fulfillment_status);
        $this->assertEquals(1, $itemB->fresh()->packed_quantity);

        $slipRes = $this->actingAs($this->vendorUser, 'sanctum')
            ->getJson("/api/v1/vendor/orders/{$order->uuid}/packing-slip");

        $slipRes->assertOk()
            ->assertJsonPath('data.cod_collectible', 300)
            ->assertJsonPath('data.tracking_number', 'SF-999111');

        // Advance through out_for_delivery -> delivered
        $this->actingAs($this->vendorUser, 'sanctum')
            ->patchJson("/api/v1/vendor/orders/{$order->uuid}/status", ['status' => 'shipped'])
            ->assertOk();
        $this->actingAs($this->vendorUser, 'sanctum')
            ->patchJson("/api/v1/vendor/orders/{$order->uuid}/status", ['status' => 'out_for_delivery'])
            ->assertOk();
        $this->actingAs($this->vendorUser, 'sanctum')
            ->patchJson("/api/v1/vendor/orders/{$order->uuid}/status", ['status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid');
    }

    public function test_vendor_bulk_status_and_cancel_request_review_and_sla_auto_cancel(): void
    {
        WarehouseStock::create([
            'warehouse_id'      => $this->wh1->id,
            'vendor_id'         => $this->vendor->id,
            'product_id'        => $this->productA->id,
            'variant_key'       => 0,
            'on_hand_quantity'  => 10,
            'reserved_quantity' => 2,
        ]);

        $o1 = Order::factory()->create(['vendor_id' => $this->vendor->id, 'user_id' => $this->customer->id, 'status' => 'pending']);
        $o2 = Order::factory()->create([
            'vendor_id'                => $this->vendor->id,
            'user_id'                  => $this->customer->id,
            'warehouse_id'             => $this->wh1->id,
            'stock_reservation_status' => 'reserved',
            'status'                   => 'pending',
            'confirm_deadline_at'      => now()->subHours(72),
        ]);
        OrderItem::create([
            'order_id'     => $o2->id,
            'product_id'   => $this->productA->id,
            'vendor_id'    => $this->vendor->id,
            'warehouse_id' => $this->wh1->id,
            'product_name' => $this->productA->name,
            'unit_price'   => 100.00,
            'quantity'     => 2,
            'subtotal'     => 200.00,
        ]);

        // Bulk confirm o1
        $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson('/api/v1/vendor/orders/bulk-status', [
                'order_uuids' => [$o1->uuid],
                'status'      => 'confirmed',
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 1);

        // Customer requests cancel on o1, vendor sees & approves
        $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/v1/orders/{$o1->order_number}/cancel-request", [
                'reason' => 'Ordered duplicate',
            ])->assertCreated();

        $listCancel = $this->actingAs($this->vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/cancel-requests')
            ->assertOk();
        $cancelUuid = $listCancel->json('data.0.uuid');

        $this->actingAs($this->vendorUser, 'sanctum')
            ->patchJson("/api/v1/vendor/cancel-requests/{$cancelUuid}", [
                'status'   => 'approved',
                'response' => 'Approved before packing',
            ])->assertOk();

        $this->assertEquals('cancelled', $o1->fresh()->status);

        // SLA evaluation auto-cancels expired o2 and releases its 2 reserved units
        $slaResult = app(OrderSlaService::class)->evaluate(autoCancelExpiredPending: true, autoCancelGraceHours: 24);
        $this->assertGreaterThanOrEqual(1, $slaResult['auto_cancelled_count']);
        $this->assertEquals('cancelled', $o2->fresh()->status);
        $this->assertEquals('sla_auto', $o2->fresh()->cancellation_source);
        $this->assertEquals(0, WarehouseStock::where('warehouse_id', $this->wh1->id)->value('reserved_quantity'));
    }
}

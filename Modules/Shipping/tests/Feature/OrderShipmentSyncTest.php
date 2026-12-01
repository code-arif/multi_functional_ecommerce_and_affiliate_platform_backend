<?php

namespace Modules\Shipping\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Services\OrderService;
use Modules\Product\Models\Product;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\PickupRequest;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\ShippingService;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderShipmentSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $vendorUser;
    private Vendor $vendor;
    private User $admin;
    private User $customer;
    private Warehouse $warehouse;
    private Courier $courier;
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
        foreach (['orders.view', 'orders.manage', 'shipping.view', 'shipping.manage'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }
        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active']);

        $this->warehouse = Warehouse::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Dhaka Fulfillment Hub',
            'slug'           => 'dhk-hub-' . $this->vendor->id,
            'code'           => 'HUB-DHK-1',
            'address_line_1' => 'House 42, Road 7, Banani',
            'city'           => 'Dhaka',
            'country'        => 'Bangladesh',
            'contact_name'   => 'Rahim Dispatch',
            'contact_phone'  => '01711000001',
            'is_default'     => true,
            'is_active'      => true,
        ]);

        $this->courier = Courier::create([
            'name'                  => 'Pathao Courier',
            'slug'                  => 'pathao-courier-' . uniqid(),
            'display_name'          => 'Pathao Parcel',
            'tracking_url_template' => 'https://merchant.pathao.com/tracking?consignment_id={tracking_number}',
            'is_active'             => true,
        ]);

        $this->product = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Sync Test Item',
            'slug'           => 'sync-test-item-' . uniqid(),
            'sku'            => 'SYNC-001',
            'type'           => 'simple',
            'price'          => 500.00,
            'stock_quantity' => 20,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        WarehouseStock::create([
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->product->id,
            'quantity'     => 20,
            'reserved'     => 0,
        ]);
    }

    private function createOrder(string $status = 'confirmed'): Order
    {
        $order = Order::create([
            'user_id'              => $this->customer->id,
            'vendor_id'            => $this->vendor->id,
            'warehouse_id'         => $this->warehouse->id,
            'status'               => $status,
            'payment_method'       => 'cod',
            'payment_status'       => 'unpaid',
            'subtotal'             => 500.00,
            'shipping_charge'      => 60.00,
            'total_amount'         => 560.00,
            'shipping_name'        => 'Karim Customer',
            'shipping_phone'       => '01811000002',
            'shipping_address_line1' => '12 Dhanmondi',
            'shipping_city'        => 'Dhaka',
            'shipping_country'     => 'Bangladesh',
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku'  => $this->product->sku,
            'unit_price'   => 500.00,
            'quantity'     => 1,
            'subtotal'     => 500.00,
        ]);

        return $order;
    }

    public function test_vendor_dispatch_packs_creates_warehouse_shipment_and_optional_pickup(): void
    {
        $order = $this->createOrder('pending');

        $response = $this->actingAs($this->vendorUser)
            ->postJson("/api/v1/vendor/orders/{$order->uuid}/dispatch", [
                'courier_uuid'     => $this->courier->uuid,
                'warehouse_uuid'   => $this->warehouse->uuid,
                'weight'           => 1.25,
                'schedule_pickup'  => true,
                'pickup_date'      => now()->addDay()->toDateString(),
                'pickup_time_from' => '10:00',
                'pickup_time_to'   => '14:00',
            ]);

        $response->assertStatus(200);
        $this->assertEquals('ready_to_ship', $response->json('data.order.status'));

        $shipment = Shipment::where('order_id', $order->id)->first();
        $this->assertNotNull($shipment);
        $this->assertEquals($this->warehouse->id, $shipment->warehouse_id);
        $this->assertNotNull($shipment->order_package_id);
        $this->assertEquals('Rahim Dispatch', $shipment->sender_name);
        $this->assertEquals('01711000001', $shipment->sender_phone);
        $this->assertStringContainsString('House 42, Road 7, Banani', (string) $shipment->sender_address);
        $this->assertEquals(Shipment::STATUS_PROCESSING, $shipment->status);

        $pickup = PickupRequest::where('vendor_id', $this->vendor->id)->first();
        $this->assertNotNull($pickup);
        $this->assertEquals($this->warehouse->id, $pickup->warehouse_id);
        $this->assertTrue($pickup->orders()->where('orders.id', $order->id)->exists());
    }

    public function test_shipment_transitions_sync_order_package_and_cod_payment(): void
    {
        $order = $this->createOrder('confirmed');
        /** @var ShippingService $shippingService */
        $shippingService = app(ShippingService::class);

        $dispatch = $shippingService->dispatchOrder($order, [
            'courier_uuid'   => $this->courier->uuid,
            'warehouse_uuid' => $this->warehouse->uuid,
        ], $this->vendorUser, 'vendor');

        /** @var Shipment $shipment */
        $shipment = $dispatch['shipment'];

        $shippingService->updateStatus($shipment->id, Shipment::STATUS_PICKED_UP, 'Picked up by Pathao rider', 'Banani Hub');
        $order->refresh();
        $this->assertEquals('shipped', $order->status);
        $this->assertEquals('shipped', $order->packages()->first()->status);

        $shippingService->updateStatus($shipment->id, Shipment::STATUS_OUT_FOR_DELIVERY, 'With delivery rider', 'Dhanmondi');
        $this->assertEquals('out_for_delivery', $order->fresh()->status);

        $shippingService->updateStatus($shipment->id, Shipment::STATUS_DELIVERED, 'Delivered to customer', 'Dhanmondi');
        $freshOrder = $order->fresh();
        $this->assertEquals('delivered', $freshOrder->status);
        $this->assertEquals('paid', $freshOrder->payment_status);
        $this->assertEquals('delivered', $freshOrder->packages()->first()->status);
        $this->assertGreaterThanOrEqual(4, $freshOrder->statusHistories()->count());
    }

    public function test_failed_and_returned_shipment_transitions_sync_order_status(): void
    {
        $order = $this->createOrder('confirmed');
        /** @var ShippingService $shippingService */
        $shippingService = app(ShippingService::class);

        $dispatch = $shippingService->dispatchOrder($order, [
            'courier_uuid'   => $this->courier->uuid,
            'warehouse_uuid' => $this->warehouse->uuid,
        ], $this->vendorUser, 'vendor');

        $shipment = $dispatch['shipment'];

        $shippingService->updateStatus($shipment->id, Shipment::STATUS_PICKED_UP);
        $shippingService->updateStatus($shipment->id, Shipment::STATUS_FAILED, 'Customer unreachable');
        $this->assertEquals('failed_delivery', $order->fresh()->status);

        $shippingService->updateStatus($shipment->id, Shipment::STATUS_RETURNED, 'Returned to Dhaka hub');
        $this->assertEquals('returned', $order->fresh()->status);
    }

    public function test_direct_order_status_updates_propagate_to_linked_shipment_without_recursion(): void
    {
        $order = $this->createOrder('confirmed');
        /** @var ShippingService $shippingService */
        $shippingService = app(ShippingService::class);
        /** @var OrderService $orderService */
        $orderService = app(OrderService::class);

        $dispatch = $shippingService->dispatchOrder($order, [
            'courier_uuid'   => $this->courier->uuid,
            'warehouse_uuid' => $this->warehouse->uuid,
        ], $this->vendorUser, 'vendor');

        $shipment = $dispatch['shipment'];
        $order = $order->fresh();

        $orderService->updateStatus($order, 'shipped', 'Handed over at drop-off', $this->vendorUser, 'vendor');
        $this->assertEquals(Shipment::STATUS_IN_TRANSIT, $shipment->fresh()->status);

        $orderService->updateStatus($order->fresh(), 'delivered', 'Confirmed delivered', $this->admin, 'admin');
        $this->assertEquals(Shipment::STATUS_DELIVERED, $shipment->fresh()->status);
    }

    public function test_admin_mark_pickup_collected_advances_attached_shipments_and_orders(): void
    {
        $order = $this->createOrder('confirmed');
        /** @var ShippingService $shippingService */
        $shippingService = app(ShippingService::class);

        $dispatch = $shippingService->dispatchOrder($order, [
            'courier_uuid'     => $this->courier->uuid,
            'warehouse_uuid'   => $this->warehouse->uuid,
            'schedule_pickup'  => true,
            'pickup_date'      => now()->addDay()->toDateString(),
            'pickup_time_from' => '10:00',
            'pickup_time_to'   => '14:00',
        ], $this->vendorUser, 'vendor');

        $pickup = $dispatch['pickup'];
        $shipment = $dispatch['shipment'];

        $res = $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/shipping/pickups/{$pickup->uuid}/picked-up");

        $res->assertStatus(200);
        $this->assertEquals(PickupRequest::STATUS_PICKED_UP, $pickup->fresh()->status);
        $this->assertEquals(Shipment::STATUS_PICKED_UP, $shipment->fresh()->status);
        $this->assertEquals('shipped', $order->fresh()->status);
    }
}

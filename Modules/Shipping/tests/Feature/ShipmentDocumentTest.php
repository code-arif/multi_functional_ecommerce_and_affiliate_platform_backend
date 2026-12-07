<?php

namespace Modules\Shipping\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Models\OrderPackage;
use Modules\Product\Models\Product;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\ShipmentDocumentService;
use Modules\Shipping\Services\ShippingService;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * P4.5 — AWB and packing slip PDFs, generated from `order_packages`.
 *
 * A multi-box order must print one label and one packing slip per box, and the
 * download routes must be scoped exactly like the other shipment routes: a
 * vendor sees its own shipments, an admin needs `shipping.view`.
 */
class ShipmentDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $vendorUser;
    private Vendor $vendor;
    private User $customer;
    private Warehouse $warehouse;
    private Courier $courier;
    private Product $product;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $vendorRole = Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
        foreach (['shipping.view', 'shipping.manage'] as $perm) {
            $vendorRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $this->vendorUser = User::factory()->create(['status' => 'active']);
        $this->vendorUser->assignRole($vendorRole);

        $this->vendor = Vendor::factory()->create([
            'user_id'         => $this->vendorUser->id,
            'status'          => 'active',
            'commission_rate' => 10.00,
            'commission_type' => 'percentage',
        ]);

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => 'shipping.view', 'guard_name' => 'web']));

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active', 'email' => 'docs-buyer@example.com']);

        $this->warehouse = Warehouse::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Documents Hub',
            'slug'           => 'documents-hub-' . $this->vendor->id,
            'code'           => 'HUB-DOC-' . $this->vendor->id,
            'address_line_1' => 'House 11, Road 4, Uttara',
            'city'           => 'Dhaka',
            'country'        => 'Bangladesh',
            'contact_name'   => 'Packing Desk',
            'contact_phone'  => '01711000055',
            'is_default'     => true,
            'is_active'      => true,
        ]);

        $this->courier = Courier::create([
            'name'                  => 'Doc Test Courier',
            'slug'                  => 'doc-test-courier',
            'display_name'          => 'DocTest Express',
            'tracking_url_template' => 'https://courier.test/track/{tracking_number}',
            'is_active'             => true,
        ]);

        $this->product = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Document Test Item',
            'slug'           => 'document-test-item-' . uniqid(),
            'sku'            => 'DOC-ITEM',
            'type'           => 'simple',
            'price'          => 300.00,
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

    /** @return array{0: Order, 1: OrderItem, 2: OrderItem} */
    private function createOrderWithTwoItems(): array
    {
        $order = Order::create([
            'user_id'                => $this->customer->id,
            'vendor_id'              => $this->vendor->id,
            'warehouse_id'           => $this->warehouse->id,
            'status'                 => 'confirmed',
            'payment_method'         => 'cod',
            'payment_status'         => 'unpaid',
            'subtotal'               => 600.00,
            'shipping_charge'        => 60.00,
            'total_amount'           => 660.00,
            'shipping_name'          => 'Nusrat Buyer',
            'shipping_phone'         => '01811000066',
            'shipping_address_line1' => '5 Bashundhara',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        $first = OrderItem::create([
            'order_id'     => $order->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->product->id,
            'product_name' => 'Document Test Item A',
            'product_sku'  => 'DOC-A',
            'unit_price'   => 300.00,
            'quantity'     => 1,
            'subtotal'     => 300.00,
        ]);

        $second = OrderItem::create([
            'order_id'     => $order->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->product->id,
            'product_name' => 'Document Test Item B',
            'product_sku'  => 'DOC-B',
            'unit_price'   => 300.00,
            'quantity'     => 2,
            'subtotal'     => 600.00,
        ]);

        return [$order, $first, $second];
    }

    private function dispatchedShipment(): Shipment
    {
        [$order] = $this->createOrderWithTwoItems();

        $dispatch = app(ShippingService::class)->dispatchOrder($order, [
            'courier_uuid'   => $this->courier->uuid,
            'warehouse_uuid' => $this->warehouse->uuid,
        ], $this->vendorUser, 'vendor');

        return $dispatch['shipment']->fresh();
    }

    /** A two-box order, each box its own package, item and shipment. */
    private function twoBoxShipments(): array
    {
        [$order, $first, $second] = $this->createOrderWithTwoItems();

        $boxA = OrderPackage::create([
            'order_id'       => $order->id,
            'vendor_id'      => $this->vendor->id,
            'warehouse_id'   => $this->warehouse->id,
            'package_number' => 'PKG-DOC-A-' . $order->id,
            'status'         => 'ready_to_ship',
            'weight'         => 1.25,
        ]);

        $boxB = OrderPackage::create([
            'order_id'       => $order->id,
            'vendor_id'      => $this->vendor->id,
            'warehouse_id'   => $this->warehouse->id,
            'package_number' => 'PKG-DOC-B-' . $order->id,
            'status'         => 'ready_to_ship',
            'weight'         => 2.50,
        ]);

        $first->update(['package_id' => $boxA->id]);
        $second->update(['package_id' => $boxB->id]);

        $makeShipment = fn (OrderPackage $package, string $tracking) => Shipment::create([
            'order_id'              => $order->id,
            'order_package_id'      => $package->id,
            'vendor_id'             => $this->vendor->id,
            'warehouse_id'          => $this->warehouse->id,
            'courier_id'            => $this->courier->id,
            'tracking_number'       => $tracking,
            'carrier_tracking_code' => $tracking,
            'status'                => 'processing',
            'recipient_name'        => $order->shipping_name,
            'recipient_phone'       => $order->shipping_phone,
            'recipient_address'     => '5 Bashundhara, Dhaka',
        ]);

        return [$order, $boxA, $boxB, $makeShipment($boxA, 'TRK-DOC-A'), $makeShipment($boxB, 'TRK-DOC-B')];
    }

    public function test_vendor_downloads_a_pdf_awb_and_packing_slip_for_their_shipment(): void
    {
        $shipment = $this->dispatchedShipment();

        $awb = $this->actingAs($this->vendorUser)
            ->get("/api/v1/vendor/shipping/shipments/{$shipment->uuid}/awb");

        $awb->assertOk();
        $this->assertSame('application/pdf', $awb->headers->get('content-type'));
        $this->assertStringContainsString('AWB-', (string) $awb->headers->get('content-disposition'));
        $this->assertStringContainsString('PKG-', (string) $awb->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', (string) $awb->getContent());

        $slip = $this->actingAs($this->vendorUser)
            ->get("/api/v1/vendor/shipping/shipments/{$shipment->uuid}/packing-slip");

        $slip->assertOk();
        $this->assertSame('application/pdf', $slip->headers->get('content-type'));
        $this->assertStringContainsString('PACKING-SLIP-', (string) $slip->headers->get('content-disposition'));

        $package = $shipment->orderPackage;
        $this->assertNotNull($package);
        $this->assertNotNull($package->fresh()->label_printed_at, 'Printing the AWB records that its label was released.');
    }

    public function test_documents_are_scoped_to_the_shipments_own_package(): void
    {
        [$order, $boxA, $boxB, $shipmentA, $shipmentB] = $this->twoBoxShipments();

        $documents = app(ShipmentDocumentService::class);

        $dataB = $documents->documentData($shipmentB->fresh());

        $this->assertSame($boxB->package_number, $dataB['package_number']);
        $this->assertSame(2, $dataB['package_index'], 'The label must say 2 of 2.');
        $this->assertSame(2, $dataB['package_total']);
        $this->assertSame(2.5, $dataB['weight']);
        $this->assertCount(1, $dataB['items'], 'Only the items packed in this box belong on its slip.');
        $this->assertSame('DOC-B', $dataB['items'][0]['sku']);
        $this->assertSame(2, $dataB['items'][0]['quantity']);
        $this->assertSame(2, $dataB['pieces']);

        $documents->awb($shipmentB->fresh());

        $this->assertNull($boxA->fresh()->label_printed_at, 'Box A must not be marked printed by box B\'s label.');
        $this->assertNotNull($boxB->fresh()->label_printed_at);

        $this->assertSame('AWB-' . $boxB->package_number . '.pdf', $documents->awbFileName($shipmentB->fresh()));
        $this->assertSame(
            'PACKING-SLIP-' . $boxB->package_number . '.pdf',
            $documents->packingSlipFileName($shipmentB->fresh())
        );
        $this->assertSame('TRK-DOC-B', $documents->documentData($shipmentB->fresh())['tracking']);
    }

    public function test_awb_carries_the_cod_amount_and_the_recipient(): void
    {
        $shipment = $this->dispatchedShipment();

        $data = app(ShipmentDocumentService::class)->documentData($shipment);

        $this->assertSame(660.0, $data['cod_amount'], 'An unpaid COD order is collected on delivery.');
        $this->assertSame('Nusrat Buyer', $data['recipient']['name']);
        $this->assertStringContainsString('Bashundhara', $data['recipient']['address']);
        $this->assertSame('DocTest Express', $data['courier_name']);
    }

    public function test_the_label_including_its_barcode_fits_one_page(): void
    {
        $shipment = $this->dispatchedShipment();
        $shipment->update(['notes' => str_repeat('Fragile, this side up. ', 6)]);

        $pdf = app(ShipmentDocumentService::class)->awb($shipment->fresh());
        $pdf->output();

        $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count(), 'A 4×6 label must never spill onto a second page.');
    }

    public function test_another_vendor_cannot_download_the_documents(): void
    {
        [$order, $boxA, $boxB, $shipmentA, $shipmentB] = $this->twoBoxShipments();

        $otherUser = User::factory()->create(['status' => 'active']);
        $otherUser->assignRole(Role::where('name', 'vendor')->firstOrFail());
        Vendor::factory()->create(['user_id' => $otherUser->id, 'status' => 'active']);

        $this->actingAs($otherUser)
            ->get("/api/v1/vendor/shipping/shipments/{$shipmentA->uuid}/awb")
            ->assertForbidden();

        $this->actingAs($otherUser)
            ->get("/api/v1/vendor/shipping/shipments/{$shipmentB->uuid}/packing-slip")
            ->assertForbidden();
    }

    public function test_admin_downloads_the_documents_and_needs_shipping_view(): void
    {
        $shipment = $this->dispatchedShipment();

        $this->actingAs($this->admin, 'sanctum')
            ->get("/api/v1/admin/shipping/shipments/{$shipment->uuid}/awb")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($this->admin, 'sanctum')
            ->get("/api/v1/admin/shipping/shipments/{$shipment->uuid}/packing-slip")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // `support` is admitted by the admin gate but holds no permissions of its own.
        $permissionless = User::factory()->create(['status' => 'active']);
        $permissionless->assignRole(Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']));

        $this->actingAs($permissionless, 'sanctum')
            ->get("/api/v1/admin/shipping/shipments/{$shipment->uuid}/awb")
            ->assertForbidden();
    }
}

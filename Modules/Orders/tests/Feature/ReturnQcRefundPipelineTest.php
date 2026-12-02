<?php

namespace Modules\Orders\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Models\CodCollection;
use Modules\Finance\Models\Commission;
use Modules\Finance\Services\FinanceService;
use Modules\Inventory\Models\InventoryLog;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Models\ReturnRequest;
use Modules\Orders\Services\OrderService;
use Modules\Payments\Models\Refund;
use Modules\Product\Models\Product;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\Shipment;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorWalletTransaction;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReturnQcRefundPipelineTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $vendorUser;
    private Vendor $vendor;
    private User $admin;
    private Warehouse $warehouse;
    private Courier $courier;
    private Product $productA;
    private Product $productB;

    protected function setUp(): void
    {
        parent::setUp();

        $vendorRole = Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
        $this->vendorUser = User::factory()->create(['status' => 'active']);
        $this->vendorUser->assignRole($vendorRole);
        $this->vendor = Vendor::factory()->create([
            'user_id'         => $this->vendorUser->id,
            'status'          => 'active',
            'commission_rate' => 10.00,
            'commission_type' => 'percentage',
            'wallet_balance'  => 0,
            'total_earned'    => 0,
        ]);

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['orders.view', 'orders.manage', 'finance.view', 'finance.manage'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }
        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active']);

        $this->warehouse = Warehouse::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Dhaka Returns Hub',
            'slug'           => 'dhk-returns-' . $this->vendor->id,
            'code'           => 'WH-RMA-1',
            'address_line_1' => 'Plot 9, Tejgaon',
            'city'           => 'Dhaka',
            'country'        => 'Bangladesh',
            'contact_name'   => 'QC Manager',
            'contact_phone'  => '01722000001',
            'is_default'     => true,
            'is_active'      => true,
        ]);

        $this->courier = Courier::create([
            'name'         => 'Steadfast Express',
            'slug'         => 'steadfast-' . uniqid(),
            'display_name' => 'Steadfast Return',
            'is_active'    => true,
        ]);

        $this->productA = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Headphone Pro',
            'slug'           => 'headphone-pro-' . uniqid(),
            'sku'            => 'HP-100',
            'type'           => 'simple',
            'price'          => 1000.00,
            'stock_quantity' => 5,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        $this->productB = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Charging Dock',
            'slug'           => 'charging-dock-' . uniqid(),
            'sku'            => 'CD-200',
            'type'           => 'simple',
            'price'          => 500.00,
            'stock_quantity' => 5,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        WarehouseStock::create([
            'warehouse_id'     => $this->warehouse->id,
            'product_id'       => $this->productA->id,
            'on_hand_quantity' => 5,
            'reserved_quantity' => 0,
        ]);

        WarehouseStock::create([
            'warehouse_id'     => $this->warehouse->id,
            'product_id'       => $this->productB->id,
            'on_hand_quantity' => 5,
            'reserved_quantity' => 0,
        ]);
    }

    private function createDeliveredCodOrder(): array
    {
        $order = Order::create([
            'user_id'                => $this->customer->id,
            'vendor_id'              => $this->vendor->id,
            'warehouse_id'           => $this->warehouse->id,
            'status'                 => 'shipped',
            'payment_method'         => 'cod',
            'payment_status'         => 'unpaid',
            'subtotal'               => 1500.00,
            'shipping_charge'        => 0.00,
            'total_amount'           => 1500.00,
            'shipping_name'          => 'Tariq Buyer',
            'shipping_phone'         => '01911000003',
            'shipping_address_line1' => 'House 5, Gulshan',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        $itemA = OrderItem::create([
            'order_id'     => $order->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->productA->id,
            'product_name' => $this->productA->name,
            'product_sku'  => $this->productA->sku,
            'unit_price'   => 1000.00,
            'quantity'     => 1,
            'subtotal'     => 1000.00,
        ]);

        $itemB = OrderItem::create([
            'order_id'     => $order->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->productB->id,
            'product_name' => $this->productB->name,
            'product_sku'  => $this->productB->sku,
            'unit_price'   => 500.00,
            'quantity'     => 1,
            'subtotal'     => 500.00,
        ]);

        // Deliver COD order -> records CodCollection + calculates Commission
        app(OrderService::class)->updateStatus($order, 'delivered', 'Delivered COD parcel', $this->admin, 'admin');

        // CalculateCommissionOnDelivered already creates the pending commission, so only
        // fall back to calculating it when the listener did not run for this order.
        $commission = Commission::where('order_id', $order->id)->where('status', 'pending')->first()
            ?? app(FinanceService::class)->calculateCommission($order->fresh());

        if ($commission) {
            app(FinanceService::class)->approveCommission($commission);
        }

        return [$order->fresh(), $itemA, $itemB];
    }

    public function test_full_rma_qc_restock_damaged_writeoff_refund_and_commission_clawback(): void
    {
        [$order, $itemA, $itemB] = $this->createDeliveredCodOrder();

        // Delivered COD should have CodCollection + approved Commission + wallet_balance 1350 (1500 - 10% = 1350)
        $this->assertEquals(1, CodCollection::where('order_id', $order->id)->count());
        $this->assertEquals(1350.00, (float) $this->vendor->fresh()->wallet_balance);

        // 1. Customer submits return for BOTH items (Headphone Pro + Charging Dock)
        $createRes = $this->actingAs($this->customer)
            ->postJson("/api/v1/orders/{$order->order_number}/returns", [
                'reason_code'     => 'Damaged / Defective',
                'reason_details'  => 'Dock cracked, headphone box sealed',
                'resolution_type' => 'refund',
                'items'           => [
                    ['order_item_uuid' => $itemA->uuid, 'quantity' => 1, 'condition_reported' => 'unopened'],
                    ['order_item_uuid' => $itemB->uuid, 'quantity' => 1, 'condition_reported' => 'damaged'],
                ],
            ]);

        $createRes->assertStatus(201);
        $rmaUuid = $createRes->json('data.uuid');
        $this->assertEquals('requested', $createRes->json('data.status'));
        $this->assertEquals(1500.00, (float) $createRes->json('data.refund_amount'));

        // 2. Vendor approves & assigns reverse courier shipment back to warehouse
        $reviewRes = $this->actingAs($this->vendorUser)
            ->patchJson("/api/v1/vendor/returns/{$rmaUuid}/review", [
                'action'         => 'approve',
                'warehouse_uuid' => $this->warehouse->uuid,
                'courier_uuid'   => $this->courier->uuid,
                'note'           => 'Approved for reverse pickup to Dhaka Returns Hub',
            ]);

        $reviewRes->assertStatus(200);
        $this->assertEquals('pickup_scheduled', $reviewRes->json('data.status'));
        $rma = ReturnRequest::findByUuidOrFail($rmaUuid);
        $this->assertNotNull($rma->return_shipment_id);
        $this->assertTrue(Shipment::whereKey($rma->return_shipment_id)->exists());

        // Forward order tracking number was NOT overwritten by reverse shipment
        $this->assertNotEquals($rma->return_tracking_number, $order->fresh()->tracking_number);

        // 3. Warehouse QC inspects: itemA is RESTOCKABLE (+1), itemB is DAMAGED (writeoff, 0 restock)
        $rmaItemA = $rma->items()->where('order_item_id', $itemA->id)->first();
        $rmaItemB = $rma->items()->where('order_item_id', $itemB->id)->first();

        $qcRes = $this->actingAs($this->vendorUser)
            ->postJson("/api/v1/vendor/returns/{$rmaUuid}/qc", [
                'warehouse_uuid' => $this->warehouse->uuid,
                'qc_notes'       => 'Headphone sealed, Dock physically broken',
                'auto_refund'    => true,
                'items'          => [
                    ['return_item_uuid' => $rmaItemA->uuid, 'qc_outcome' => 'restockable', 'restocked_quantity' => 1],
                    ['return_item_uuid' => $rmaItemB->uuid, 'qc_outcome' => 'damaged', 'restocked_quantity' => 0],
                ],
            ]);

        $qcRes->assertStatus(200);
        $this->assertEquals('refunded', $qcRes->json('data.status'));

        // Restockable item incremented WarehouseStock (5 -> 6); damaged item stayed at 5!
        $stockA = WarehouseStock::where('warehouse_id', $this->warehouse->id)->where('product_id', $this->productA->id)->first();
        $stockB = WarehouseStock::where('warehouse_id', $this->warehouse->id)->where('product_id', $this->productB->id)->first();
        $this->assertEquals(6, (int) $stockA->on_hand_quantity);
        $this->assertEquals(5, (int) $stockB->on_hand_quantity);

        $this->assertTrue(InventoryLog::where('product_id', $this->productA->id)->where('type', 'return_restock')->exists());
        $this->assertTrue(InventoryLog::where('product_id', $this->productB->id)->where('type', 'return_damaged')->exists());

        // Refund record created & COD order payment_status updated to refunded
        $this->assertEquals('refunded', $order->fresh()->payment_status);
        $this->assertEquals('refunded', $order->fresh()->status);
        $this->assertTrue(Refund::where('order_id', $order->id)->where('status', 'completed')->exists());

        // Vendor wallet clawed back & Commission + COD ledger adjusted cleanly
        $this->assertEquals(0.00, (float) $this->vendor->fresh()->wallet_balance);
        $this->assertTrue(VendorWalletTransaction::where('vendor_id', $this->vendor->id)->where('type', 'refund')->exists());

        $commission = Commission::where('order_id', $order->id)->first();
        $this->assertEquals(150.00, (float) $commission->reversed_amount);

        $cod = CodCollection::where('order_id', $order->id)->first();
        $this->assertEquals(CodCollection::STATUS_REFUND_ADJUSTED, $cod->settlement_status);
        $this->assertEquals(0.00, (float) $cod->net_remittable_amount);
    }

    public function test_customer_dispute_and_admin_arbitration_plus_cod_remittance_flow(): void
    {
        [$order, $itemA] = $this->createDeliveredCodOrder();

        // Admin remits & settles COD first on separate path test
        $cod = CodCollection::where('order_id', $order->id)->first();
        $remitRes = $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/finance/cod-collections/{$cod->uuid}/remit", [
                'collected_amount' => 1500.00,
                'courier_fee'      => 60.00,
                'reference_code'   => 'SETTLE-2026-01',
            ]);
        $remitRes->assertStatus(200);
        $this->assertEquals(1440.00, (float) $cod->fresh()->net_remittable_amount);

        $settleRes = $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/finance/cod-collections/{$cod->uuid}/settle");
        $settleRes->assertStatus(200);
        $this->assertEquals(CodCollection::STATUS_SETTLED_TO_VENDOR, $cod->fresh()->settlement_status);

        // Customer submits return, vendor rejects, customer disputes, admin arbitrates force_refund
        $createRes = $this->actingAs($this->customer)
            ->postJson("/api/v1/orders/{$order->order_number}/returns", [
                'reason_code' => 'Defective item',
                'items'       => [['order_item_uuid' => $itemA->uuid, 'quantity' => 1]],
            ]);
        $rmaUuid = $createRes->json('data.uuid');

        $this->actingAs($this->vendorUser)
            ->patchJson("/api/v1/vendor/returns/{$rmaUuid}/review", ['action' => 'reject', 'note' => 'Customer misuse'])
            ->assertStatus(200);

        $this->actingAs($this->customer)
            ->postJson("/api/v1/returns/{$rmaUuid}/dispute", ['reason' => 'Arrived broken out of box'])
            ->assertStatus(200);
        $this->assertEquals('disputed', ReturnRequest::findByUuidOrFail($rmaUuid)->status);

        $arbRes = $this->actingAs($this->admin)
            ->patchJson("/api/v1/admin/returns/{$rmaUuid}/arbitrate", [
                'decision' => 'force_refund',
                'note'     => 'Photo proof accepted by arbitration desk',
            ]);

        $arbRes->assertStatus(200);
        $this->assertEquals('refunded', $arbRes->json('data.status'));
    }
}

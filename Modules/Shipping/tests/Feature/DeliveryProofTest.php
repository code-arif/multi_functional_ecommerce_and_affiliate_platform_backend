<?php

namespace Modules\Shipping\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\ActivityLog;
use Modules\Finance\Models\Commission;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Notifications\Notifications\DeliveryOtpNotification;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Product\Models\Product;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\ShippingService;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * P4.2 — proof of delivery.
 *
 * The gate protects the delivered → commission listener: a vendor can no longer
 * release commission by declaring a shipment delivered on its own word.
 */
class DeliveryProofTest extends TestCase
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
        foreach (['orders.view', 'orders.manage', 'shipping.view', 'shipping.manage'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active', 'email' => 'buyer@example.com']);

        $this->warehouse = Warehouse::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Demra Fulfillment Hub',
            'slug'           => 'demra-hub-' . $this->vendor->id,
            'code'           => 'HUB-DEM-' . $this->vendor->id,
            'address_line_1' => 'House 7, Road 2, Demra',
            'city'           => 'Dhaka',
            'country'        => 'Bangladesh',
            'contact_name'   => 'Nadia Dispatch',
            'contact_phone'  => '01711000011',
            'is_default'     => true,
            'is_active'      => true,
        ]);

        $this->courier = Courier::create([
            'name'                  => 'Steadfast Courier',
            'slug'                  => 'steadfast-' . uniqid(),
            'display_name'          => 'Steadfast',
            'tracking_url_template' => 'https://steadfast.com.bd/track/{tracking_number}',
            'is_active'             => true,
        ]);

        $this->product = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Proof Of Delivery Item',
            'slug'           => 'pod-item-' . uniqid(),
            'sku'            => 'POD-001',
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
            'user_id'                => $this->customer->id,
            'vendor_id'              => $this->vendor->id,
            'warehouse_id'           => $this->warehouse->id,
            'status'                 => $status,
            'payment_method'         => 'cod',
            'payment_status'         => 'unpaid',
            'subtotal'               => 500.00,
            'shipping_charge'        => 60.00,
            'total_amount'           => 560.00,
            'shipping_name'          => 'Karim Customer',
            'shipping_phone'         => '01811000022',
            'shipping_address_line1' => '12 Dhanmondi',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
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

    /**
     * Create the order + shipment and walk it to "out for delivery".
     */
    private function shipmentOutForDelivery(): array
    {
        $order = $this->createOrder();

        $dispatch = app(ShippingService::class)->dispatchOrder($order, [
            'courier_uuid'   => $this->courier->uuid,
            'warehouse_uuid' => $this->warehouse->uuid,
        ], $this->vendorUser, 'vendor');

        /** @var Shipment $shipment */
        $shipment = $dispatch['shipment'];

        app(ShippingService::class)->updateStatus($shipment->id, Shipment::STATUS_PICKED_UP, 'Picked up');
        app(ShippingService::class)->updateStatus($shipment->id, Shipment::STATUS_OUT_FOR_DELIVERY, 'With rider');

        return [$order->fresh(), $shipment->fresh()];
    }

    private function useKnownCode(Shipment $shipment, string $code = '123456'): void
    {
        $shipment->forceFill([
            'delivery_otp_hash'       => Hash::make($code),
            'delivery_otp_sent_at'    => now(),
            'delivery_otp_expires_at' => now()->addMinutes(30),
            'delivery_otp_attempts'   => 0,
        ])->save();
    }

    public function test_going_out_for_delivery_issues_a_customer_code_and_notifies_the_buyer(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);
        Notification::fake();

        [$order, $shipment] = $this->shipmentOutForDelivery();

        $this->assertNotEmpty($shipment->delivery_otp_hash);
        $this->assertEquals(0, $shipment->delivery_otp_attempts);
        $this->assertNotNull($shipment->delivery_otp_sent_at);
        $this->assertTrue($shipment->delivery_otp_expires_at->isFuture());
        $this->assertNotEquals('123456', $shipment->delivery_otp_hash, 'The code must be stored hashed.');

        Notification::assertSentTo($this->customer, DeliveryOtpNotification::class);
    }

    public function test_vendor_cannot_mark_delivered_without_proof_when_gate_is_enabled(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [$order, $shipment] = $this->shipmentOutForDelivery();

        $response = $this->actingAs($this->vendorUser)
            ->postJson("/api/v1/vendor/shipping/shipments/{$shipment->uuid}/status", [
                'status'      => 'delivered',
                'description' => 'Rider says it is delivered',
            ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Delivery must be confirmed by the customer delivery code or an authorised admin override.');

        $this->assertEquals('out_for_delivery', $shipment->fresh()->status);
        $this->assertEquals('out_for_delivery', $order->fresh()->status);
        $this->assertNull($order->fresh()->delivery_proof);
        $this->assertSame(0, Commission::where('order_id', $order->id)->count(), 'Blocked delivery must not release commission.');
    }

    public function test_vendor_can_still_mark_delivered_when_the_gate_is_disabled(): void
    {
        // config default: delivery_require_proof = false → existing behaviour preserved.
        [$order, $shipment] = $this->shipmentOutForDelivery();

        $response = $this->actingAs($this->vendorUser)
            ->postJson("/api/v1/vendor/shipping/shipments/{$shipment->uuid}/status", [
                'status'      => 'delivered',
                'description' => 'Delivered to customer',
            ]);

        $response->assertStatus(200);

        $fresh = $order->fresh();
        $this->assertEquals('delivered', $fresh->status);
        $this->assertNull($fresh->delivery_proof);
        $this->assertNull($shipment->fresh()->delivery_otp_hash, 'No code is issued while the gate is off.');
        $this->assertSame(1, Commission::where('order_id', $order->id)->count());
    }

    public function test_customer_code_confirms_delivery_and_releases_commission(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [$order, $shipment] = $this->shipmentOutForDelivery();
        $this->useKnownCode($shipment, '123456');

        $response = $this->actingAs($this->customer)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/confirm-delivery", [
                'otp' => '123456',
            ]);

        $response->assertStatus(200);

        $freshOrder = $order->fresh();
        $this->assertEquals('delivered', $shipment->fresh()->status);
        $this->assertEquals('delivered', $freshOrder->status);
        $this->assertEquals('customer_otp', $freshOrder->delivery_proof);
        $this->assertEquals($this->customer->id, (int) $freshOrder->delivery_proof_by);
        $this->assertEquals('paid', $freshOrder->payment_status, 'COD is settled on a confirmed delivery.');
        $this->assertNull($shipment->fresh()->delivery_otp_hash, 'A used code is consumed.');

        $commission = Commission::where('order_id', $order->id)->first();
        $this->assertNotNull($commission);
        $this->assertEquals(50.00, (float) $commission->commission_amount);
    }

    public function test_wrong_code_is_rejected_and_counted(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [$order, $shipment] = $this->shipmentOutForDelivery();
        $this->useKnownCode($shipment, '123456');

        $response = $this->actingAs($this->customer)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/confirm-delivery", [
                'otp' => '654321',
            ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'The delivery code is incorrect.');

        $this->assertEquals(1, $shipment->fresh()->delivery_otp_attempts);
        $this->assertEquals('out_for_delivery', $order->fresh()->status);
        $this->assertNull($order->fresh()->delivery_proof);
        $this->assertSame(0, Commission::where('order_id', $order->id)->count());
    }

    public function test_another_customer_cannot_confirm_the_delivery(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [, $shipment] = $this->shipmentOutForDelivery();
        $this->useKnownCode($shipment, '123456');

        $stranger = User::factory()->create(['status' => 'active']);

        $this->actingAs($stranger)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/confirm-delivery", ['otp' => '123456'])
            ->assertStatus(403);

        $this->assertEquals('out_for_delivery', $shipment->fresh()->status);
    }

    public function test_admin_override_confirms_delivery_is_audited_and_releases_commission(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [$order, $shipment] = $this->shipmentOutForDelivery();

        $reason = 'Customer phone unreachable, rider left the parcel with the building guard.';

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/shipping/shipments/{$shipment->uuid}/confirm-delivery", [
                'reason' => $reason,
            ]);

        $response->assertStatus(200);

        $freshOrder = $order->fresh();
        $this->assertEquals('delivered', $freshOrder->status);
        $this->assertEquals('admin_override', $freshOrder->delivery_proof);
        $this->assertEquals($this->admin->id, (int) $freshOrder->delivery_proof_by);
        $this->assertEquals($reason, $freshOrder->delivery_proof_note);

        $log = ActivityLog::where('module', 'shipping')
            ->where('action', 'delivery_override')
            ->where('subject_id', $shipment->id)
            ->first();

        $this->assertNotNull($log, 'The override must leave an audit trail.');
        $this->assertEquals($this->admin->id, (int) $log->user_id);
        $this->assertEquals($reason, $log->new_values['reason']);

        $this->assertSame(1, Commission::where('order_id', $order->id)->count());
    }

    public function test_admin_override_requires_a_reason(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [, $shipment] = $this->shipmentOutForDelivery();

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/shipping/shipments/{$shipment->uuid}/confirm-delivery", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_vendor_cannot_use_the_admin_override_endpoint(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [, $shipment] = $this->shipmentOutForDelivery();

        $this->actingAs($this->vendorUser)
            ->postJson("/api/v1/admin/shipping/shipments/{$shipment->uuid}/confirm-delivery", [
                'reason' => 'Trying to bypass the gate through the admin route.',
            ])
            ->assertStatus(403);

        $this->assertEquals('out_for_delivery', $shipment->fresh()->status);
    }

    public function test_expired_code_is_refused_then_reissued_and_confirms_delivery(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);
        Notification::fake();

        [$order, $shipment] = $this->shipmentOutForDelivery();

        $expiredHash = Hash::make('123456');
        $shipment->forceFill([
            'delivery_otp_hash'       => $expiredHash,
            'delivery_otp_sent_at'    => now()->subHours(2),
            'delivery_otp_expires_at' => now()->subMinutes(5),
            'delivery_otp_attempts'   => 4,
        ])->save();

        // The stale code is rejected, even though it is the right number.
        $this->actingAs($this->customer)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/confirm-delivery", ['otp' => '123456'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The delivery code has expired. Request a new code and try again.');

        $this->assertEquals('out_for_delivery', $shipment->fresh()->status);
        $this->assertNull($order->fresh()->delivery_proof);

        // The buyer can get a fresh code without an admin override.
        $this->actingAs($this->customer)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/resend-delivery-code")
            ->assertStatus(200);

        $fresh = $shipment->fresh();
        $this->assertNotSame($expiredHash, $fresh->delivery_otp_hash, 'Re-issuing must replace the stale hash.');
        $this->assertEquals(0, $fresh->delivery_otp_attempts, 'A re-issued code gets a fresh attempt budget.');
        $this->assertTrue($fresh->delivery_otp_expires_at->isFuture());
        $this->assertEquals('out_for_delivery', $fresh->status, 'Re-issuing must not change the shipment status.');

        $codes = [];
        Notification::assertSentTo($this->customer, DeliveryOtpNotification::class, function (DeliveryOtpNotification $notification) use (&$codes) {
            $codes[] = $notification->otp;
            return true;
        });

        $reissued = end($codes);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $reissued);

        $this->actingAs($this->customer)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/confirm-delivery", ['otp' => $reissued])
            ->assertStatus(200);

        $freshOrder = $order->fresh();
        $this->assertEquals('delivered', $freshOrder->status);
        $this->assertEquals('customer_otp', $freshOrder->delivery_proof);
        $this->assertEquals('delivered', $shipment->fresh()->status);
        $this->assertSame(1, Commission::where('order_id', $order->id)->count());
    }

    public function test_another_customer_cannot_request_a_new_delivery_code(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [, $shipment] = $this->shipmentOutForDelivery();
        $this->useKnownCode($shipment, '123456');
        $originalHash = $shipment->fresh()->delivery_otp_hash;

        $stranger = User::factory()->create(['status' => 'active']);

        $this->actingAs($stranger)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/resend-delivery-code")
            ->assertStatus(403);

        $this->assertSame($originalHash, $shipment->fresh()->delivery_otp_hash);
        $this->assertEquals('out_for_delivery', $shipment->fresh()->status);
    }

    public function test_a_delivered_shipment_cannot_be_reissued_a_code(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        [, $shipment] = $this->shipmentOutForDelivery();

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/shipping/shipments/{$shipment->uuid}/confirm-delivery", [
                'reason' => 'Customer unreachable, parcel handed to the building guard.',
            ])
            ->assertStatus(200);

        $this->actingAs($this->customer)
            ->postJson("/api/v1/shipping/shipments/{$shipment->uuid}/resend-delivery-code")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This shipment is already delivered.');
    }
}

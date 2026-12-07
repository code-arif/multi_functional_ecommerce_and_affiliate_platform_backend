<?php

namespace Modules\Shipping\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Product\Models\Product;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\CourierWebhookEvent;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\ShippingService;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P4.3 — courier callbacks.
 *
 * A courier's scan, not a vendor's word, drives shipment status. The endpoint
 * must refuse forged signatures, apply a real event once, and leave the
 * shipment untouched for anything out of order or blocked by P4.2.
 */
class CourierWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_courier';

    private User $vendorUser;
    private Vendor $vendor;
    private User $customer;
    private Warehouse $warehouse;
    private Courier $courier;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ecommerce.couriers.drivers.steadfast.webhook_secret' => self::SECRET,
            'ecommerce.features.delivery_require_proof'           => false,
        ]);

        $this->vendorUser = User::factory()->create(['status' => 'active']);
        $this->vendor = Vendor::factory()->create([
            'user_id' => $this->vendorUser->id,
            'status'  => 'active',
        ]);

        $this->customer = User::factory()->create(['status' => 'active', 'email' => 'courier-buyer@example.com']);

        $this->warehouse = Warehouse::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Courier Callback Hub',
            'slug'           => 'courier-callback-hub-' . $this->vendor->id,
            'code'           => 'HUB-CB-' . $this->vendor->id,
            'address_line_1' => 'House 3, Road 9, Tejgaon',
            'city'           => 'Dhaka',
            'country'        => 'Bangladesh',
            'contact_name'   => 'Dispatch Desk',
            'contact_phone'  => '01711000033',
            'is_default'     => true,
            'is_active'      => true,
        ]);

        // The slug must match the configured driver key for the secret to resolve.
        $this->courier = Courier::create([
            'name'                  => 'Steadfast Courier',
            'slug'                  => 'steadfast',
            'display_name'          => 'Steadfast',
            'tracking_url_template' => 'https://steadfast.com.bd/track/{tracking_number}',
            'is_active'             => true,
        ]);

        $this->product = Product::create([
            'vendor_id'      => $this->vendor->id,
            'name'           => 'Courier Callback Item',
            'slug'           => 'courier-callback-item-' . uniqid(),
            'sku'            => 'CB-001',
            'type'           => 'simple',
            'price'          => 400.00,
            'stock_quantity' => 10,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        WarehouseStock::create([
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->product->id,
            'quantity'     => 10,
            'reserved'     => 0,
        ]);
    }

    private function createOrder(): Order
    {
        $order = Order::create([
            'user_id'                => $this->customer->id,
            'vendor_id'              => $this->vendor->id,
            'warehouse_id'           => $this->warehouse->id,
            'status'                 => 'confirmed',
            'payment_method'         => 'cod',
            'payment_status'         => 'unpaid',
            'subtotal'               => 400.00,
            'shipping_charge'        => 60.00,
            'total_amount'           => 460.00,
            'shipping_name'          => 'Rakib Buyer',
            'shipping_phone'         => '01811000044',
            'shipping_address_line1' => '22 Mirpur',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id'   => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku'  => $this->product->sku,
            'unit_price'   => 400.00,
            'quantity'     => 1,
            'subtotal'     => 400.00,
        ]);

        return $order;
    }

    /** Dispatch the order so the shipment is `processing` and courier-assigned. */
    private function dispatchedShipment(): Shipment
    {
        $order = $this->createOrder();

        $dispatch = app(ShippingService::class)->dispatchOrder($order, [
            'courier_uuid'   => $this->courier->uuid,
            'warehouse_uuid' => $this->warehouse->uuid,
        ], $this->vendorUser, 'vendor');

        return $dispatch['shipment']->fresh();
    }

    /** @param array<string, mixed> $payload */
    private function postCallback(
        array $payload,
        ?string $secret = self::SECRET,
        string $courier = 'steadfast'
    ): TestResponse {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($secret !== null) {
            $server['HTTP_X_COURIER_SIGNATURE'] = 'sha256=' . hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', "/api/v1/shipping/webhook/{$courier}", [], [], [], $server, $body);
    }

    public function test_verified_event_advances_the_shipment_and_records_it(): void
    {
        $shipment = $this->dispatchedShipment();
        $this->assertSame('processing', $shipment->status);

        $response = $this->postCallback([
            'event_id'      => 'evt-1001',
            'tracking_code' => $shipment->tracking_number,
            'status'        => 'in_transit',
            'message'       => 'Departed Tejgaon sorting hub',
            'location'      => 'Dhaka',
        ]);

        $response->assertOk()->assertJsonPath('data.outcome', 'processed');

        $this->assertSame('in_transit', $shipment->fresh()->status);

        $event = CourierWebhookEvent::sole();
        $this->assertSame(CourierWebhookEvent::STATUS_PROCESSED, $event->status);
        $this->assertSame($shipment->id, $event->shipment_id);
        $this->assertNotNull($event->processed_at);

        $this->assertSame(
            1,
            $shipment->trackingHistories()->where('status', 'in_transit')->count(),
            'The scan must appear on the customer-visible timeline.'
        );
    }

    public function test_replayed_event_is_a_no_op(): void
    {
        $shipment = $this->dispatchedShipment();

        $payload = [
            'event_id'      => 'evt-1002',
            'tracking_code' => $shipment->tracking_number,
            'status'        => 'in_transit',
            'message'       => 'Departed hub',
        ];

        $this->postCallback($payload)->assertOk()->assertJsonPath('data.outcome', 'processed');

        $historyBefore = $shipment->trackingHistories()->count();

        $this->postCallback($payload)->assertOk()->assertJsonPath('data.outcome', 'duplicate');

        $this->assertSame($historyBefore, $shipment->trackingHistories()->count());
        $this->assertSame(1, CourierWebhookEvent::count(), 'A replay must not create a second event row.');
    }

    public function test_forged_signature_is_rejected_without_touching_the_shipment(): void
    {
        $shipment = $this->dispatchedShipment();

        $this->postCallback([
            'event_id'      => 'evt-1003',
            'tracking_code' => $shipment->tracking_number,
            'status'        => 'delivered',
        ], 'whsec_wrong')->assertStatus(400);

        $this->assertSame('processing', $shipment->fresh()->status);
        $this->assertSame(0, CourierWebhookEvent::count());
    }

    public function test_unconfigured_courier_accepts_no_callbacks(): void
    {
        $shipment = $this->dispatchedShipment();

        $this->courier->update(['slug' => 'pathao']);
        config(['ecommerce.couriers.drivers.pathao' => []]);

        $this->postCallback([
            'event_id'      => 'evt-1004',
            'tracking_code' => $shipment->tracking_number,
            'status'        => 'delivered',
        ], null, 'pathao')->assertStatus(400);

        $this->assertSame('processing', $shipment->fresh()->status);
    }

    public function test_out_of_order_event_after_delivery_is_recorded_and_ignored(): void
    {
        $shipment = $this->dispatchedShipment();

        $this->postCallback([
            'event_id'      => 'evt-1005',
            'tracking_code' => $shipment->tracking_number,
            'status'        => 'delivered',
        ])->assertOk()->assertJsonPath('data.outcome', 'processed');

        $this->assertSame('delivered', $shipment->fresh()->status);

        $late = $this->postCallback([
            'event_id'      => 'evt-1006',
            'tracking_code' => $shipment->tracking_number,
            'status'        => 'in_transit',
        ])->assertOk()->assertJsonPath('data.outcome', 'ignored');

        $this->assertStringContainsString('Out-of-order', (string) $late->json('data.reason'));
        $this->assertSame('delivered', $shipment->fresh()->status, 'A late scan must not reopen a delivered shipment.');
        $this->assertSame(CourierWebhookEvent::STATUS_IGNORED, CourierWebhookEvent::where('event_id', 'evt-1006')->sole()->status);
    }

    public function test_unknown_tracking_code_is_ignored(): void
    {
        $this->postCallback([
            'event_id'      => 'evt-1007',
            'tracking_code' => 'NO-SUCH-PARCEL',
            'status'        => 'in_transit',
        ])->assertOk()->assertJsonPath('data.outcome', 'ignored');

        $this->assertSame(CourierWebhookEvent::STATUS_IGNORED, CourierWebhookEvent::sole()->status);
    }

    public function test_delivery_is_blocked_while_proof_of_delivery_is_required(): void
    {
        config(['ecommerce.features.delivery_require_proof' => true]);

        $shipment = $this->dispatchedShipment();

        $response = $this->postCallback([
            'event_id'      => 'evt-1008',
            'tracking_code' => $shipment->tracking_number,
            'status'        => 'delivered',
        ]);

        $response->assertOk()->assertJsonPath('data.outcome', 'failed');

        $this->assertSame('processing', $shipment->fresh()->status);
        $this->assertSame(CourierWebhookEvent::STATUS_FAILED, CourierWebhookEvent::sole()->status);
        $this->assertNotEmpty(CourierWebhookEvent::sole()->error);
    }
}

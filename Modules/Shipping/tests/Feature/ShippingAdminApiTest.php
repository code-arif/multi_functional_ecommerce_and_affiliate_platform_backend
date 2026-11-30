<?php

namespace Modules\Shipping\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Orders\Models\Order;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\PickupRequest;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShippingRate;
use Modules\Shipping\Models\ShippingZone;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShippingAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $customer;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['shipping.view', 'shipping.manage', 'shipping.zones'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active']);
        $vendorUser = User::factory()->create(['status' => 'active']);
        $this->vendor = Vendor::factory()->create([
            'user_id'   => $vendorUser->id,
            'shop_name' => 'FastShip Electronics',
            'status'    => 'active',
        ]);
    }

    public function test_admin_can_manage_couriers_zones_rates_and_prevent_duplicate_rates(): void
    {
        $courierRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/couriers', [
                'name'                  => 'Pathao Courier',
                'display_name'          => 'Pathao Express BD',
                'tracking_url_template' => 'https://track.example.com/{tracking_number}',
                'is_active'             => true,
            ]);

        $courierRes->assertCreated();
        $courierUuid = $courierRes->json('data.uuid');

        $zoneRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/zones', [
                'name'      => 'Dhaka Metro',
                'countries' => ['BD'],
                'cities'    => ['Dhaka'],
                'is_active' => true,
            ]);

        $zoneRes->assertCreated();
        $zoneUuid = $zoneRes->json('data.uuid');

        $rateRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/rates', [
                'shipping_zone_uuid' => $zoneUuid,
                'courier_uuid'       => $courierUuid,
                'name'               => 'Dhaka Same-Day Standard',
                'method'             => 'standard',
                'base_rate'          => 60,
                'rate_per_kg'        => 15,
                'rate_per_item'      => 0,
                'free_shipping_min'  => 1500,
                'estimated_days_min' => 1,
                'estimated_days_max' => 2,
                'is_active'          => true,
            ]);

        $rateRes->assertCreated();
        $rateUuid = $rateRes->json('data.uuid');

        // Duplicate zone + courier + method returns 422 cleanly
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/rates', [
                'shipping_zone_uuid' => $zoneUuid,
                'courier_uuid'       => $courierUuid,
                'name'               => 'Duplicate Rate',
                'method'             => 'standard',
                'base_rate'          => 70,
            ])
            ->assertStatus(422);

        // Public rate lookup matches case-insensitively and returns uuid + free shipping flag
        $findRes = $this->getJson('/api/v1/shipping/rates/find?country=bd&city=dhaka&weight=2&subtotal=2000');
        $findRes->assertOk()
            ->assertJsonPath('data.0.uuid', $rateUuid)
            ->assertJsonPath('data.0.cost', 0)
            ->assertJsonPath('data.0.is_free_shipping', true);
    }

    public function test_admin_shipment_lifecycle_state_machine_bulk_update_and_summary(): void
    {
        $courier = Courier::create([
            'name'                  => 'Steadfast',
            'display_name'          => 'Steadfast BD',
            'tracking_url_template' => 'https://steadfast.example/{tracking_number}',
            'is_active'             => true,
        ]);

        $order = Order::create([
            'order_number'           => 'ORD-2026-88001',
            'user_id'                => $this->customer->id,
            'vendor_id'              => $this->vendor->id,
            'status'                 => 'confirmed',
            'subtotal'               => 1200,
            'shipping_charge'        => 80,
            'total_amount'           => 1280,
            'payment_method'         => 'cod',
            'payment_status'         => 'pending',
            'shipping_name'          => 'Karim Uddin',
            'shipping_phone'         => '01700000001',
            'shipping_address_line1' => 'House 10, Road 4, Dhanmondi',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'BD',
        ]);

        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/shipments', [
                'order_uuid' => $order->uuid,
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.vendor.shop_name', 'FastShip Electronics');

        $shipmentUuid = $createRes->json('data.uuid');

        $assignRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/shipping/shipments/{$shipmentUuid}/assign-courier", [
                'courier_uuid'    => $courier->uuid,
                'tracking_number' => 'STF-998877',
            ]);

        $assignRes->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.tracking_number', 'STF-998877')
            ->assertJsonPath('data.tracking_url', 'https://steadfast.example/STF-998877');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/shipping/shipments/{$shipmentUuid}/status", [
                'status'      => 'delivered',
                'location'    => 'Dhaka Hub',
                'description' => 'Handed over to recipient.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered');

        // Terminal transition guard: delivered cannot move back to pending
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/shipping/shipments/{$shipmentUuid}/status", [
                'status' => 'pending',
            ])
            ->assertStatus(422);

        $summaryRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/shipping/summary');

        $summaryRes->assertOk()
            ->assertJsonPath('data.total_shipments', 1)
            ->assertJsonPath('data.delivered_count', 1)
            ->assertJsonPath('data.delivery_success_pct', 100);
    }

    public function test_admin_can_filter_and_schedule_vendor_pickups(): void
    {
        $courier = Courier::create(['name' => 'RedX', 'is_active' => true]);

        $pickup = PickupRequest::create([
            'vendor_id'        => $this->vendor->id,
            'courier_id'       => $courier->id,
            'status'           => PickupRequest::STATUS_PENDING,
            'pickup_date'      => now()->addDay()->toDateString(),
            'pickup_time_from' => '10:00',
            'pickup_time_to'   => '13:00',
            'address'          => 'Banani, Dhaka',
            'contact_name'     => 'Store Manager',
            'contact_phone'    => '01811223344',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/admin/shipping/pickups?vendor_uuid={$this->vendor->uuid}")
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.vendor.shop_name', 'FastShip Electronics');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/shipping/pickups/{$pickup->uuid}/schedule")
            ->assertOk()
            ->assertJsonPath('data.status', 'scheduled');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/shipping/pickups/{$pickup->uuid}/picked-up")
            ->assertOk()
            ->assertJsonPath('data.status', 'picked_up');
    }

    public function test_vendor_can_manage_own_shipments_pickups_and_cannot_touch_other_vendors(): void
    {
        $vendorRole = Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);

        $vendorUser = $this->vendor->user;
        $vendorUser->assignRole($vendorRole);

        $otherVendorUser = User::factory()->create(['status' => 'active']);
        $otherVendorUser->assignRole($vendorRole);
        $otherVendor = Vendor::factory()->create([
            'user_id'   => $otherVendorUser->id,
            'shop_name' => 'Other Store',
            'status'    => 'active',
        ]);

        $courier = Courier::create(['name' => 'Steadfast Vendor', 'is_active' => true]);

        $order = Order::create([
            'order_number'           => 'ORD-2026-99001',
            'user_id'                => $this->customer->id,
            'vendor_id'              => $this->vendor->id,
            'status'                 => 'confirmed',
            'subtotal'               => 500,
            'shipping_charge'        => 60,
            'total_amount'           => 560,
            'payment_method'         => 'cod',
            'payment_status'         => 'pending',
            'shipping_name'          => 'Rahim Mia',
            'shipping_phone'         => '01722334455',
            'shipping_address_line1' => 'Mirpur 10, Dhaka',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'BD',
        ]);

        $this->actingAs($vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/shipping/couriers?active_only=1')
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $courier->uuid);

        $shipRes = $this->actingAs($vendorUser, 'sanctum')
            ->postJson('/api/v1/vendor/shipping/shipments', [
                'order_uuid'   => $order->uuid,
                'courier_uuid' => $courier->uuid,
            ]);

        $shipRes->assertCreated()
            ->assertJsonPath('data.status', 'processing');

        $shipmentUuid = $shipRes->json('data.uuid');

        // Cross-vendor isolation check
        $this->actingAs($otherVendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/shipping/shipments/{$shipmentUuid}/status", ['status' => 'in_transit'])
            ->assertStatus(403);

        $this->actingAs($vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/shipping/shipments/{$shipmentUuid}/status", ['status' => 'in_transit'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_transit');

        $pickupRes = $this->actingAs($vendorUser, 'sanctum')
            ->postJson('/api/v1/vendor/shipping/pickups', [
                'courier_uuid'     => $courier->uuid,
                'pickup_date'      => now()->addDay()->toDateString(),
                'pickup_time_from' => '10:00',
                'pickup_time_to'   => '14:00',
                'address'          => 'Banani Road 11, Dhaka',
                'contact_name'     => 'Store Lead',
                'contact_phone'    => '01711223344',
            ]);

        $pickupRes->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $pickupUuid = $pickupRes->json('data.uuid');

        $this->actingAs($vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/shipping/pickups/{$pickupUuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->actingAs($vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/shipping/summary')
            ->assertOk()
            ->assertJsonPath('data.total_shipments', 1)
            ->assertJsonPath('data.in_transit_count', 1)
            ->assertJsonPath('data.total_pickups', 1);
    }
}

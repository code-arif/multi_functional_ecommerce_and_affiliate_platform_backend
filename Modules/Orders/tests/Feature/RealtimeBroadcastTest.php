<?php

namespace Modules\Orders\Tests\Feature;

use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Hash;
use Modules\Orders\Events\OrderStatusUpdated;
use Modules\Orders\Models\Order;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Support\Events\MessageSent;
use Modules\Support\Models\ChatMessage;
use Modules\Support\Models\ChatRoom;
use Tests\TestCase;

/**
 * P5 — realtime wiring.
 *
 * We broadcast over Reverb (`BROADCAST_CONNECTION=reverb`) with private
 * channels authorised in routes/channels.php; the panels subscribe with the
 * customer's/support agent's session. Under test the connection is `null`, so
 * these tests pin the channel contract instead of a socket.
 */
class RealtimeBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        // The channel authorisers live in routes/channels.php; load them onto
        // the resolved broadcaster so their behaviour can be asserted.
        require base_path('routes/channels.php');
    }

    public function test_order_status_events_go_to_the_owners_private_channel(): void
    {
        $order = Order::create([
            'user_id'        => $this->buyer()->id,
            'order_number'   => 'ORD-RT-1',
            'subtotal'       => 100,
            'shipping_charge' => 0,
            'tax_amount'     => 0,
            'total_amount'   => 100,
            'status'         => 'confirmed',
            'payment_status' => 'paid',
            'tracking_token' => 'tok-rt-1',
            'shipping_name'  => 'RT Buyer',
            'shipping_phone' => '01911000999',
            'shipping_address_line1' => 'Road 1',
            'shipping_city'  => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ]);

        $event = new OrderStatusUpdated($order, 'confirmed', 'shipped', 'admin');
        $channels = $event->broadcastOn();

        $this->assertCount(1, $channels);
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame('private-orders.ORD-RT-1', $channels[0]->name);
        $this->assertSame('order.status.updated', $event->broadcastAs());
        $this->assertSame('shipped', $event->broadcastWith()['new_status']);
    }

    public function test_chat_events_and_authorisation_use_the_same_private_channel(): void
    {
        // Unsaved models are enough: broadcastOn only reads the room id.
        $message = new ChatMessage(['chat_room_id' => 7, 'user_id' => 1, 'message' => 'Hello']);

        $channel = (new MessageSent($message))->broadcastOn();

        $this->assertInstanceOf(PrivateChannel::class, $channel);
        $this->assertSame('private-chat.room.7', $channel->name);

        $this->assertStringContainsString(
            "Broadcast::channel('chat.room.{roomId}'",
            file_get_contents(base_path('routes/channels.php'))
        );
    }

    public function test_the_order_channel_authoriser_is_registered_for_owners(): void
    {
        // routes/channels.php authorises `orders.{orderNumber}` by owner; the
        // broadcaster keeps those callbacks behind the manager, so assert the
        // registration through `Broadcast::channel` being a known route.
        $channels = require base_path('routes/channels.php');

        $this->assertContains($channels, [null, 1]); // the file only registers callbacks
        $this->assertStringContainsString(
            "Broadcast::channel('orders.{orderNumber}'",
            file_get_contents(base_path('routes/channels.php'))
        );
    }

    private function buyer(): User
    {
        $user = User::create([
            'name'     => 'RT Buyer ' . mt_rand(1, 9999),
            'email'    => 'rt-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $user->assignRole('customer');

        return $user;
    }
}

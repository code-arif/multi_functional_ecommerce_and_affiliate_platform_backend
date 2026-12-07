<?php

namespace Modules\Notifications\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Modules\Notifications\Contracts\SmsSender;
use Modules\Notifications\Jobs\SendPushJob;
use Modules\Notifications\Jobs\SendSmsJob;
use Modules\Notifications\Models\NotificationFailure;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Orders\Jobs\SendShippingUpdateEmail;
use Modules\Orders\Models\Order;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use RuntimeException;
use Tests\TestCase;

/**
 * P5 — SMS/push channels: preferences, retries and the dead-letter queue.
 */
class NotificationChannelsTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $this->customer = User::create([
            'name'     => 'SMS Buyer',
            'email'    => 'sms-buyer@example.com',
            'phone'    => '+8801711112222',
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $this->customer->assignRole('customer');

        $vendorUser = User::create([
            'name'     => 'SMS Vendor',
            'email'    => 'sms-vendor@example.com',
            'phone'    => '+8801711113333',
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $vendorUser->assignRole('vendor');

        $vendor = Vendor::create([
            'user_id'         => $vendorUser->id,
            'shop_name'       => 'SMS Shop',
            'slug'            => 'sms-shop',
            'status'          => 'active',
            'commission_rate' => 10,
            'commission_type' => 'percentage',
            'wallet_balance'  => 0,
        ]);

        $this->order = Order::create([
            'user_id'        => $this->customer->id,
            'vendor_id'      => $vendor->id,
            'order_number'   => 'ORD-SMS-1',
            'subtotal'       => 500.00,
            'shipping_charge' => 0,
            'tax_amount'     => 0,
            'total_amount'   => 500.00,
            'status'         => 'shipped',
            'payment_status' => 'paid',
            'tracking_token' => 'tok-sms-1',
            'shipping_name'  => 'SMS Buyer',
            'shipping_phone' => '01911000999',
            'shipping_address_line1' => 'House 1, Dhanmondi',
            'shipping_city'  => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ]);
    }

    public function test_both_channels_are_on_until_the_customer_opts_out(): void
    {
        $this->assertTrue(NotificationPreference::allows($this->customer->id, 'orders', 'sms'));
        $this->assertTrue(NotificationPreference::allows($this->customer->id, 'orders', 'push'));

        NotificationPreference::create([
            'user_id'  => $this->customer->id,
            'category' => 'orders',
            'sms'      => false,
            'push'     => true,
        ]);

        $this->assertFalse(NotificationPreference::allows($this->customer->id, 'orders', 'sms'));
        $this->assertTrue(NotificationPreference::allows($this->customer->id, 'orders', 'push'));

        // Another category is unaffected.
        $this->assertTrue(NotificationPreference::allows($this->customer->id, 'offers', 'sms'));
    }

    public function test_preferences_are_readable_and_savable_through_the_api(): void
    {
        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/notifications/preferences')
            ->assertOk()
            ->assertJsonPath('data.0.category', 'orders')
            ->assertJsonPath('data.0.sms', true);

        $this->actingAs($this->customer, 'sanctum')
            ->putJson('/api/v1/notifications/preferences', [
                'preferences' => [['category' => 'orders', 'sms' => false, 'push' => true]],
            ])
            ->assertOk()
            ->assertJsonPath('data.0.sms', false);

        $this->assertDatabaseHas('notification_preferences', [
            'user_id'  => $this->customer->id,
            'category' => 'orders',
            'sms'      => false,
        ]);
    }

        public function test_a_shipped_order_sends_only_to_opted_in_channels(): void
    {
        $sms = new class implements SmsSender {
            public array $sent = [];

            public function send(string $to, string $message): void
            {
                $this->sent[] = [$to, $message];
            }
        };

        $push = new class implements \Modules\Notifications\Contracts\PushSender {
            public array $sent = [];

            public function send(string $userId, string $title, string $body, array $data = []): void
            {
                $this->sent[] = [$userId, $title];
            }
        };

        (new SendShippingUpdateEmail($this->order))->handle($sms, $push);

        $this->assertSame([[$this->customer->phone, "Order {$this->order->order_number} is on its way."]], $sms->sent);
        $this->assertSame([[(string) $this->customer->id, 'Order shipped']], $push->sent);

        NotificationPreference::create(['user_id' => $this->customer->id, 'category' => 'orders', 'sms' => false, 'push' => false]);

        $sms->sent = [];
        $push->sent = [];

        (new SendShippingUpdateEmail($this->order))->handle($sms, $push);

        $this->assertSame([], $sms->sent, 'an opted-out customer gets no SMS');
        $this->assertSame([], $push->sent, 'an opted-out customer gets no push');
    }

    public function test_an_exhausted_sms_lands_in_the_dead_letter_queue(): void
    {
        $this->app->instance(SmsSender::class, new class implements SmsSender {
            public function send(string $to, string $message): void
            {
                throw new RuntimeException('Gateway returned 503');
            }
        });

        $job = new SendSmsJob('+8801711112222', 'Order shipped', $this->customer->id);

        try {
            $job->handle(app(SmsSender::class));
            $this->fail('The failing gateway should throw.');
        } catch (RuntimeException $e) {
            $job->failed($e);
        }

        $failure = NotificationFailure::query()->firstOrFail();
        $this->assertSame('sms', $failure->channel);
        $this->assertSame('+8801711112222', $failure->recipient);
        $this->assertSame($this->customer->id, $failure->user_id);
        $this->assertStringContainsString('503', $failure->error);
    }

    public function test_a_successful_sms_is_not_dead_lettered(): void
    {
        $this->app->instance(SmsSender::class, new class implements SmsSender {
            public array $sent = [];

            public function send(string $to, string $message): void
            {
                $this->sent[] = [$to, $message];
            }
        });

        $job = new SendSmsJob('+8801711112222', 'Order shipped', $this->customer->id);
        $job->handle(app(SmsSender::class));

        $this->assertSame([['+8801711112222', 'Order shipped']], app(SmsSender::class)->sent);
        $this->assertSame(0, NotificationFailure::query()->count());
    }
}

<?php

namespace Modules\Orders\Jobs;

use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Notifications\Contracts\PushSender;
use Modules\Notifications\Contracts\SmsSender;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Notifications\Notifications\OrderShippedNotification;
use Modules\Orders\Models\Order;
use Throwable;

class SendShippingUpdateEmail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 120;

    public function __construct(public Order $order)
    {
    }

    public function handle(SmsSender $sms, PushSender $push): void
    {
        try {
            if ($this->order->user) {
                // P5: opt-in SMS/push go out first, so a mail failure cannot
                // swallow them; this job's retries cover the channel send.
                $user = $this->order->user;

                if ($user->phone && NotificationPreference::allows($user->id, 'orders', 'sms')) {
                    $sms->send($user->phone, "Order {$this->order->order_number} is on its way.");
                }

                if (NotificationPreference::allows($user->id, 'orders', 'push')) {
                    $push->send(
                        (string) $user->id,
                        'Order shipped',
                        "Order {$this->order->order_number} has shipped.",
                        ['order_uuid' => $this->order->uuid],
                    );
                }

                $user->notify(new OrderShippedNotification($this->order));
            }

            Log::channel('orders')->info('Shipping email sent', [
                'order_number' => $this->order->order_number,
            ]);
        } catch (Exception $e) {
            Log::channel('orders')->error('Shipping email failed', [
                'order_number' => $this->order->order_number,
                'error'        => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function queue(): string
    {
        return 'emails';
    }

    public function failed(Throwable $e): void
    {
        Log::channel('orders')->error('Shipping email job permanently failed', [
            'order_number' => $this->order->order_number,
            'error'        => $e->getMessage(),
        ]);
    }
}

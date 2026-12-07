<?php

namespace Modules\Notifications\Notifications;

use Modules\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * P4.2 — the delivery code the customer shares with the rider so the parcel can
 * be marked delivered (and commission released).
 */
class DeliveryOtpNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $otp,
        public Order $order,
        public int $ttlMinutes = 30,
    ) {
    }

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Delivery code for order #{$this->order->order_number}")
            ->line("Your order #{$this->order->order_number} is out for delivery.")
            ->line("Delivery code: {$this->otp}")
            ->line('Share this code with the rider only after you have received your parcel. It marks the order as delivered and releases the seller\'s payment.')
            ->line("The code expires in {$this->ttlMinutes} minutes.");
    }

    public function toArray($notifiable): array
    {
        return [
            'order_id'     => $this->order->id,
            'order_number' => $this->order->order_number,
            'delivery_otp' => $this->otp,
            'type'         => 'delivery_otp',
        ];
    }
}

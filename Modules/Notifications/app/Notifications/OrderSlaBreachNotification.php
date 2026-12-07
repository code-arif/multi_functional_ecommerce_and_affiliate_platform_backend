<?php

namespace Modules\Notifications\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Orders\Models\Order;

/**
 * P4.4 — an order missed its marketplace deadline.
 *
 * Sent to the shop owner so they can act before the customer complains, and to
 * the configured escalation address (an anonymous on-demand notifiable, so it
 * only gets the mail channel). `orders:check-sla` only flags an order once, so
 * this notification is sent once per breach.
 */
class OrderSlaBreachNotification extends Notification
{
    use Queueable;

    public const BREACH_CONFIRM = 'confirm';
    public const BREACH_SHIP = 'ship';

    public function __construct(
        public Order $order,
        public string $breach,
        public bool $escalation = false,
    ) {
    }

    public function via($notifiable): array
    {
        // An anonymous escalation target has no morph class, so it cannot store
        // an in-app notification — mail only.
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $order = $this->order;
        $deadlineColumn = $this->breach === self::BREACH_CONFIRM ? 'confirm_deadline_at' : 'ship_deadline_at';
        $deadline = $order->{$deadlineColumn};

        $subject = $this->breach === self::BREACH_CONFIRM
            ? "Order #{$order->order_number} is past its confirmation deadline"
            : "Order #{$order->order_number} is past its ship deadline";

        if ($this->escalation) {
            $subject = '[Escalation] ' . $subject;
        }

        $message = (new MailMessage)
            ->subject($subject)
            ->line($this->breach === self::BREACH_CONFIRM
                ? "Order #{$order->order_number} has not been confirmed by the seller within the marketplace deadline."
                : "Order #{$order->order_number} has not been shipped by the seller within the marketplace deadline.");

        if ($deadline) {
            $message->line('Deadline: ' . $deadline->toDayDateTimeString() . ' (' . $deadline->diffForHumans() . ').');
        }

        $shop = $order->vendor?->shop_name;
        if ($shop) {
            $message->line("Shop: {$shop}");
        }

        $message->line('Order total: ' . number_format((float) $order->total_amount, 2) . ' ' . config('ecommerce.currency', 'BDT'));

        return $message->action('Open order', url('/orders/' . $order->order_number));
    }

    public function toArray($notifiable): array
    {
        $deadlineColumn = $this->breach === self::BREACH_CONFIRM ? 'confirm_deadline_at' : 'ship_deadline_at';

        return [
            'order_id'     => $this->order->id,
            'order_number' => $this->order->order_number,
            'vendor_id'    => $this->order->vendor_id,
            'breach'       => $this->breach,
            'deadline_at'  => $this->order->{$deadlineColumn}?->toIso8601String(),
            'type'         => 'order_sla_breach',
        ];
    }
}

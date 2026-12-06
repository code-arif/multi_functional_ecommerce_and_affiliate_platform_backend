<?php

namespace Modules\Vendor\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Vendor\Models\VendorStaffInvitation;

class VendorStaffInvitationNotification extends Notification
{
    use Queueable;

    /**
     * The plaintext token is only ever held here: the database stores its hash.
     */
    public function __construct(
        public VendorStaffInvitation $invitation,
        public string $token,
    ) {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $shop = $this->invitation->vendor?->shop_name ?? 'a shop';
        $inviter = $this->invitation->inviter?->name ?? 'The shop owner';

        return (new MailMessage)
            ->subject("You have been invited to help run {$shop}")
            ->greeting('Staff invitation')
            ->line("{$inviter} invited you to join {$shop} on " . config('ecommerce.store_name') . '.')
            ->line('Your role: ' . $this->invitation->role)
            ->line('You will be able to: ' . implode(', ', $this->invitation->permissions ?? []))
            ->action('Accept the invitation', $this->acceptUrl())
            ->line('This invitation expires on ' . $this->invitation->expires_at->toDayDateTimeString() . '.')
            ->line('If you were not expecting this, you can ignore this email.');
    }

    public function acceptUrl(): string
    {
        return rtrim((string) config('ecommerce.vendor_url'), '/')
            . '/accept-invitation?token=' . urlencode($this->token);
    }
}

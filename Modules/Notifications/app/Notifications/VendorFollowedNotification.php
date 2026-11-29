<?php

namespace Modules\Notifications\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Modules\Vendor\Models\Vendor;

class VendorFollowedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Vendor $vendor,
        public User $customer
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type'            => 'vendor',
            'title'           => 'New Store Follower',
            'message'         => "{$this->customer->name} started following your store \"{$this->vendor->shop_name}\". Total followers: " . (int) $this->vendor->followers_count . '.',
            'action_url'      => '/followers',
            'vendor_id'       => $this->vendor->id,
            'vendor_uuid'     => $this->vendor->uuid,
            'vendor_name'     => $this->vendor->shop_name,
            'customer_uuid'   => $this->customer->uuid,
            'customer_name'   => $this->customer->name,
            'followers_count' => (int) $this->vendor->followers_count,
        ];
    }
}

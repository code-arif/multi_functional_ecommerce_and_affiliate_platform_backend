<?php

namespace Modules\Notifications\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Modules\Product\Models\Product;

class ProductWishlistedAdminNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Product $product,
        public User $customer
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $vendor = $this->product->vendor;
        $ownerLabel = $vendor?->shop_name
            ? "Vendor: {$vendor->shop_name}"
            : 'Platform Catalog';

        return [
            'type'          => 'wishlist',
            'title'         => 'New Customer Wishlist Activity',
            'message'       => "{$this->customer->name} wishlisted \"{$this->product->name}\" ({$ownerLabel}).",
            'action_url'    => '/wishlists?search=' . urlencode($this->product->name),
            'product_id'    => $this->product->id,
            'product_uuid'  => $this->product->uuid,
            'product_name'  => $this->product->name,
            'customer_uuid' => $this->customer->uuid,
            'customer_name' => $this->customer->name,
            'vendor_uuid'   => $vendor?->uuid,
            'vendor_name'   => $vendor?->shop_name,
            'owner_type'    => $this->product->isPlatformProduct() ? 'platform' : 'vendor',
        ];
    }
}

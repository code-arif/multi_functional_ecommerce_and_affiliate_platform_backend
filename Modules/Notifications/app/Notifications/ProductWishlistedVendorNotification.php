<?php

namespace Modules\Notifications\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Modules\Product\Models\Product;

class ProductWishlistedVendorNotification extends Notification implements ShouldQueue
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
        return [
            'type'          => 'wishlist',
            'title'         => 'Product Added to Wishlist',
            'message'       => "{$this->customer->name} added your product \"{$this->product->name}\" to their wishlist.",
            'action_url'    => "/products/{$this->product->uuid}",
            'product_id'    => $this->product->id,
            'product_uuid'  => $this->product->uuid,
            'product_name'  => $this->product->name,
            'customer_uuid' => $this->customer->uuid,
            'customer_name' => $this->customer->name,
            'owner_type'    => 'vendor',
        ];
    }
}

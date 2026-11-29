<?php

namespace Modules\Notifications\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Modules\Product\Models\Product;

class CustomerAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public string $title,
        public string $message,
        public ?string $actionUrl = null,
        public string $notificationType = 'promotion',
        public ?Product $product = null,
        public string $context = 'general'
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type'         => $this->notificationType,
            'title'        => $this->title,
            'message'      => $this->message,
            'action_url'   => $this->actionUrl ?: ($this->product ? "/products/{$this->product->slug}" : null),
            'context'      => $this->context,
            'product_id'   => $this->product?->id,
            'product_uuid' => $this->product?->uuid,
            'product_name' => $this->product?->name,
        ];
    }
}

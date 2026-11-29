<?php

namespace Modules\Notifications\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductQuestion;

class ProductQuestionAskedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public ProductQuestion $question,
        public Product $product,
        public string $askerName,
        public string $recipientType = 'vendor'
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $actionUrl = $this->recipientType === 'vendor'
            ? '/questions'
            : '/questions?status=pending';

        return [
            'type'          => 'question',
            'title'         => $this->recipientType === 'vendor'
                ? 'New Customer Question on Your Product'
                : 'New Product Question Submitted',
            'message'       => "{$this->askerName} asked on \"{$this->product->name}\": \"" . str($this->question->question)->limit(110) . '"',
            'action_url'    => $actionUrl,
            'question_uuid' => $this->question->uuid,
            'product_uuid'  => $this->product->uuid,
            'product_name'  => $this->product->name,
            'vendor_uuid'   => $this->product->vendor?->uuid,
            'vendor_name'   => $this->product->vendor?->shop_name,
        ];
    }
}

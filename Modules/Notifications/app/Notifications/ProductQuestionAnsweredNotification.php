<?php

namespace Modules\Notifications\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductQuestion;

class ProductQuestionAnsweredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public ProductQuestion $question,
        public Product $product,
        public string $responderLabel
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type'          => 'question',
            'title'         => 'Your Product Question Was Answered',
            'message'       => "{$this->responderLabel} answered your question about \"{$this->product->name}\".",
            'action_url'    => "/products/{$this->product->slug}#questions-answers",
            'question_uuid' => $this->question->uuid,
            'product_uuid'  => $this->product->uuid,
            'product_name'  => $this->product->name,
        ];
    }
}

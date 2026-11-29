<?php

namespace Modules\Notifications\Emails;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Product\Models\Product;

class CustomerAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 3;

    public function __construct(
        public User $customer,
        public string $title,
        public string $messageBody,
        public ?string $actionUrl = null,
        public ?Product $product = null,
        public string $context = 'general'
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->title,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.customer.alert',
            with: [
                'customer'    => $this->customer,
                'title'       => $this->title,
                'messageBody' => $this->messageBody,
                'actionUrl'   => $this->resolvedActionUrl(),
                'product'     => $this->product?->loadMissing(['vendor']),
                'context'     => $this->context,
            ]
        );
    }

    private function resolvedActionUrl(): ?string
    {
        $frontendUrl = rtrim((string) config('ecommerce.frontend_url', ''), '/');

        if ($this->actionUrl) {
            if (str_starts_with($this->actionUrl, 'http')) {
                return $this->actionUrl;
            }
            return $frontendUrl ? $frontendUrl . '/' . ltrim($this->actionUrl, '/') : $this->actionUrl;
        }

        if ($this->product && $frontendUrl) {
            return "{$frontendUrl}/products/{$this->product->slug}";
        }

        return null;
    }
}

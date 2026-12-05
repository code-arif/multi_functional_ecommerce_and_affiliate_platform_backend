<?php

namespace Modules\Payments\Services;

/**
 * Normalized result of verifying and parsing a provider callback.
 *
 * A driver turns its provider-specific payload into this shape so the
 * webhook controller and the payment state machine never depend on
 * provider field names.
 */
final class WebhookResult
{
    /**
     * @param  'paid'|'failed'|'cancelled'|'pending'|'ignored'  $outcome
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly bool $valid,
        public readonly string $eventId,
        public readonly ?string $eventType,
        public readonly string $outcome,
        public readonly ?string $transactionId = null,
        public readonly ?string $reference = null,
        public readonly ?float $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $message = null,
        public readonly array $raw = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'valid'          => $this->valid,
            'event_id'       => $this->eventId,
            'event_type'     => $this->eventType,
            'outcome'        => $this->outcome,
            'transaction_id' => $this->transactionId,
            'reference'      => $this->reference,
            'amount'         => $this->amount,
            'currency'       => $this->currency,
            'message'        => $this->message,
        ];
    }
}

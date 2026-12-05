<?php

namespace Modules\Payments\Services;

/**
 * Implemented by online gateways that can verify a provider callback.
 */
interface PaymentWebhookVerifier
{
    /**
     * Verify the provider callback and normalize it for the payment state machine.
     *
     * The raw body is passed separately because some providers sign the bytes,
     * not the parsed parameters.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $headers
     */
    public function verifyWebhook(array $payload, string $rawBody, array $headers = []): WebhookResult;
}

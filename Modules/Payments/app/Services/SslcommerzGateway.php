<?php

namespace Modules\Payments\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Payments\Models\PaymentGateway;

/**
 * SSLCommerz hosted checkout driver.
 *
 * Flow: `charge()` creates a provider session and returns the hosted page URL.
 * The customer pays on SSLCommerz, which calls our IPN webhook and then
 * redirects the browser back to our return routes. Both callbacks are
 * verified server-side (signature when present + validation API) before any
 * payment state changes.
 */
class SslcommerzGateway implements PaymentGatewayInterface, PaymentWebhookVerifier, ConfigurableGatewayInterface, HostedRedirectGateway
{
    private ?PaymentGateway $gateway = null;

    public function configure(PaymentGateway $gateway): void
    {
        $this->gateway = $gateway;
    }

    public function charge(array $data): array
    {
        $storeId = $this->credential('store_id');
        $storePassword = $this->credential('store_password');

        if (! $storeId || ! $storePassword) {
            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'SSLCommerz credentials are not configured.',
            ];
        }

        $reference = (string) ($data['payment_uuid'] ?? $data['tran_id'] ?? '');
        if ($reference === '') {
            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'A payment reference is required to start an SSLCommerz session.',
            ];
        }

        $payload = [
            'store_id'         => $storeId,
            'store_passwd'     => $storePassword,
            'total_amount'     => number_format((float) ($data['amount'] ?? 0), 2, '.', ''),
            'currency'         => strtoupper((string) ($data['currency'] ?? 'BDT')),
            'tran_id'          => $reference,
            'success_url'      => $this->returnUrl('success'),
            'fail_url'         => $this->returnUrl('fail'),
            'cancel_url'       => $this->returnUrl('cancel'),
            'ipn_url'          => url('/api/v1/payments/webhook/sslcommerz'),
            'cus_name'         => $this->limit((string) ($data['customer_name'] ?? 'Customer'), 50),
            'cus_email'        => $this->limit((string) ($data['customer_email'] ?? config('ecommerce.store_email', 'customer@example.com')), 50),
            'cus_add1'         => $this->limit((string) ($data['customer_address'] ?? 'N/A'), 50),
            'cus_city'         => $this->limit((string) ($data['customer_city'] ?? 'Dhaka'), 50),
            'cus_postcode'     => $this->limit((string) ($data['customer_postcode'] ?? '1000'), 10),
            'cus_country'      => $this->limit((string) ($data['customer_country'] ?? 'Bangladesh'), 50),
            'cus_phone'        => $this->limit((string) ($data['customer_phone'] ?? config('ecommerce.store_phone', '01700000000')), 20),
            'shipping_method'  => 'NO',
            'num_of_item'      => max(1, (int) ($data['item_count'] ?? 1)),
            'product_name'     => $this->limit((string) ($data['product_name'] ?? 'Order payment'), 100),
            'product_category' => 'Ecommerce',
            'product_profile'  => 'general',
            'value_a'          => $this->limit((string) ($data['order_uuid'] ?? ''), 100),
        ];

        try {
            $response = Http::asForm()
                ->timeout(20)
                ->post($this->baseUrl() . '/gwprocess/v4/api.php', $payload);
        } catch (\Throwable $e) {
            Log::channel('payments')->error('SSLCommerz session request failed', [
                'tran_id' => $reference,
                'error'   => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'Could not reach SSLCommerz. Please try again.',
            ];
        }

        $body = (array) ($response->json() ?? []);

        if (! $response->successful() || strtoupper((string) ($body['status'] ?? '')) !== 'SUCCESS' || empty($body['GatewayPageURL'])) {
            Log::channel('payments')->warning('SSLCommerz session rejected', [
                'tran_id' => $reference,
                'http'    => $response->status(),
                'reason'  => $body['failedreason'] ?? null,
            ]);

            return [
                'success' => false,
                'status'  => 'failed',
                'message' => (string) ($body['failedreason'] ?? 'SSLCommerz could not start this payment.'),
            ];
        }

        return [
            'success'        => true,
            'status'         => 'pending',
            'transaction_id' => null,
            'redirect_url'   => (string) $body['GatewayPageURL'],
            'session_key'    => $body['sessionkey'] ?? null,
            'message'        => 'Redirecting to SSLCommerz.',
        ];
    }

    public function refund(string $transactionId, float $amount): array
    {
        $storeId = $this->credential('store_id');
        $storePassword = $this->credential('store_password');

        if (! $storeId || ! $storePassword) {
            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'SSLCommerz credentials are not configured.',
            ];
        }

        try {
            $response = Http::timeout(20)->get($this->baseUrl() . '/validator/api/merchantTransIDvalidationAPI.php', [
                'bank_tran_id'  => $transactionId,
                'refund_amount' => number_format($amount, 2, '.', ''),
                'ref_orn'       => 'REFUND-' . strtoupper(substr(hash('sha256', $transactionId . $amount . microtime(true)), 0, 16)),
                'store_id'      => $storeId,
                'store_passwd'  => $storePassword,
                'format'        => 'json',
            ]);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'Could not reach SSLCommerz to refund: ' . $e->getMessage(),
            ];
        }

        $body = (array) ($response->json() ?? []);
        $status = strtolower((string) ($body['status'] ?? ''));

        if (! $response->successful() || ! in_array($status, ['success', 'successful', 'completed'], true)) {
            return [
                'success' => false,
                'status'  => 'failed',
                'message' => (string) ($body['errorReason'] ?? $body['APIConnect'] ?? 'SSLCommerz rejected the refund.'),
                'raw'     => $body,
            ];
        }

        return [
            'success'   => true,
            'status'    => 'succeeded',
            'refund_id' => $body['refund_ref_id'] ?? $body['refund_id'] ?? null,
            'raw'       => $body,
        ];
    }

    public function verify(string $transactionId): array
    {
        $data = $this->validateTransaction($transactionId);

        if ($data === null) {
            return [
                'success' => false,
                'status'  => 'unknown',
                'message' => 'SSLCommerz validation failed.',
            ];
        }

        $status = strtoupper((string) ($data['status'] ?? ''));

        return [
            'success'        => in_array($status, ['VALID', 'VALIDATED'], true),
            'status'         => strtolower($status ?: 'unknown'),
            'transaction_id' => $data['bank_tran_id'] ?? $transactionId,
            'raw'            => $data,
        ];
    }

    public function verifyWebhook(array $payload, string $rawBody, array $headers = []): WebhookResult
    {
        $tranId = isset($payload['tran_id']) ? (string) $payload['tran_id'] : null;
        $valId = isset($payload['val_id']) ? (string) $payload['val_id'] : null;
        $eventId = $valId
            ?: (isset($payload['bank_tran_id']) && $payload['bank_tran_id'] !== '' ? (string) $payload['bank_tran_id'] : null)
            ?: $tranId
            ?: hash('sha256', $rawBody);

        $payloadStatus = strtoupper((string) ($payload['status'] ?? ''));
        $eventType = 'payment.' . ($payloadStatus !== '' ? strtolower($payloadStatus) : 'callback');
        $amount = isset($payload['amount']) ? (float) $payload['amount'] : null;
        $currency = isset($payload['currency']) ? (string) $payload['currency'] : null;

        // When SSLCommerz includes its IPN signature, reject a bad one locally
        // before spending a validation API call.
        if (! empty($payload['verify_sign']) && ! $this->verifyIpnSignature($payload)) {
            return new WebhookResult(
                valid: false,
                eventId: $eventId,
                eventType: $eventType,
                outcome: 'ignored',
                reference: $tranId,
                amount: $amount,
                currency: $currency,
                message: 'Invalid SSLCommerz IPN signature.',
            );
        }

        if ($payloadStatus === 'FAILED' || $payloadStatus === 'CANCELLED') {
            if (empty($payload['verify_sign'])) {
                return new WebhookResult(
                    valid: false,
                    eventId: $eventId,
                    eventType: $eventType,
                    outcome: 'ignored',
                    reference: $tranId,
                    amount: $amount,
                    currency: $currency,
                    message: 'Unverified SSLCommerz failure callback.',
                );
            }

            return new WebhookResult(
                valid: true,
                eventId: $eventId,
                eventType: $eventType,
                outcome: $payloadStatus === 'CANCELLED' ? 'cancelled' : 'failed',
                transactionId: isset($payload['bank_tran_id']) ? (string) $payload['bank_tran_id'] : null,
                reference: $tranId,
                amount: $amount,
                currency: $currency,
                message: (string) ($payload['error'] ?? $payloadStatus),
                raw: $payload,
            );
        }

        if (! $valId) {
            return new WebhookResult(
                valid: false,
                eventId: $eventId,
                eventType: $eventType,
                outcome: 'ignored',
                reference: $tranId,
                amount: $amount,
                currency: $currency,
                message: 'SSLCommerz callback is missing val_id.',
            );
        }

        $data = $this->validateTransaction($valId);
        $validatedStatus = strtoupper((string) ($data['status'] ?? ''));

        if ($data === null || ! in_array($validatedStatus, ['VALID', 'VALIDATED'], true)) {
            return new WebhookResult(
                valid: false,
                eventId: $eventId,
                eventType: $eventType,
                outcome: 'ignored',
                reference: $tranId,
                amount: $amount,
                currency: $currency,
                message: 'SSLCommerz validation rejected this transaction.',
                raw: $data ?? [],
            );
        }

        return new WebhookResult(
            valid: true,
            eventId: $eventId,
            eventType: 'payment.succeeded',
            outcome: 'paid',
            transactionId: isset($data['bank_tran_id']) && $data['bank_tran_id'] !== ''
                ? (string) $data['bank_tran_id']
                : (string) ($data['val_id'] ?? $valId),
            reference: (string) ($tranId ?? $data['tran_id'] ?? ''),
            amount: isset($data['amount']) ? (float) $data['amount'] : $amount,
            currency: isset($data['currency']) ? (string) $data['currency'] : $currency,
            raw: $data,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validateTransaction(string $valId): ?array
    {
        $storeId = $this->credential('store_id');
        $storePassword = $this->credential('store_password');

        if (! $storeId || ! $storePassword) {
            return null;
        }

        try {
            $response = Http::timeout(20)->get($this->baseUrl() . '/validator/api/validationserverAPI.php', [
                'val_id'       => $valId,
                'store_id'     => $storeId,
                'store_passwd' => $storePassword,
                'format'       => 'json',
            ]);
        } catch (\Throwable $e) {
            Log::channel('payments')->error('SSLCommerz validation request failed', [
                'val_id' => $valId,
                'error'  => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        return is_array($data) ? $data : null;
    }

    /**
     * SSLCommerz IPN signature, as documented by the official SSLCommerz
     * libraries: take only the fields named in `verify_key`, add
     * `store_passwd` = md5(store password), sort by key, join as
     * `key=value&…` (no trailing ampersand), md5 the string and compare with
     * `verify_sign`. Payloads that also carry `verify_sign_sha2` are matched on
     * the SHA-256 form of the same string.
     *
     * Hashing the whole payload (rather than the `verify_key` subset) can never
     * match a real callback — that is what rejected live IPNs before.
     *
     * @param  array<string, mixed>  $payload
     */
    private function verifyIpnSignature(array $payload): bool
    {
        $provided = strtoupper((string) ($payload['verify_sign'] ?? ''));
        $providedSha2 = strtoupper((string) ($payload['verify_sign_sha2'] ?? ''));
        $storePassword = $this->credential('store_password');

        if (($provided === '' && $providedSha2 === '') || ! $storePassword) {
            return false;
        }

        $keys = array_filter(array_map('trim', explode(',', (string) ($payload['verify_key'] ?? ''))));

        if ($keys === []) {
            return false;
        }

        $data = [];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $payload) || is_array($payload[$key]) || is_object($payload[$key])) {
                continue;
            }
            $data[$key] = $payload[$key];
        }

        $data['store_passwd'] = md5($storePassword);
        ksort($data);

        $pairs = [];
        foreach ($data as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        $hashString = implode('&', $pairs);

        if ($provided !== '' && hash_equals(strtoupper(md5($hashString)), $provided)) {
            return true;
        }

        return $providedSha2 !== '' && hash_equals(strtoupper(hash('sha256', $hashString)), $providedSha2);
    }

    private function credential(string $key): ?string
    {
        $value = $this->gateway?->credentials[$key] ?? config("services.sslcommerz.{$key}");

        return $value !== null && $value !== '' ? (string) $value : null;
    }

    private function mode(): string
    {
        $mode = $this->gateway?->mode ?: config('services.sslcommerz.mode', 'sandbox');

        return strtolower((string) $mode) === 'live' ? 'live' : 'sandbox';
    }

    private function baseUrl(): string
    {
        $configured = config('services.sslcommerz.base_url');

        if (! empty($configured)) {
            return rtrim((string) $configured, '/');
        }

        return $this->mode() === 'live'
            ? 'https://securepay.sslcommerz.com'
            : 'https://sandbox.sslcommerz.com';
    }

    private function returnUrl(string $outcome): string
    {
        return url("/api/v1/payments/return/{$outcome}");
    }

    private function limit(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}

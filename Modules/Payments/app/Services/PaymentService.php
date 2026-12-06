<?php

namespace Modules\Payments\Services;

use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Models\Transaction;
use Modules\Payments\Models\Refund;
use Modules\Payments\Models\PaymentMethod;
use Modules\Orders\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentService
{
    protected array $gateways = [];

    public function __construct(private PaymentGatewayService $gatewayService)
    {
        foreach (self::driverClasses() as $name => $class) {
            $this->gateways[$name] = app($class);
        }
    }

    /**
     * Authoritative list of drivers that can actually move money.
     *
     * A payment gateway row whose `driver` is absent here (bKash and Nagad today)
     * has no implementation, so it must never be offered or accepted at checkout.
     *
     * @return array<string, class-string<PaymentGatewayInterface>>
     */
    public static function driverClasses(): array
    {
        return [
            'cod'        => CodGateway::class,
            'stripe'     => StripeGateway::class,
            'sslcommerz' => SslcommerzGateway::class,
        ];
    }

    /**
     * Create an initial pending Payment + Transaction ledger row during checkout
     * for offline / deferred methods such as COD or Direct Bank Transfer.
     */
    public function initiateCheckoutPayment(Order $order, PaymentGateway $gateway, float $gatewayFee = 0): Payment
    {
        $existing = Payment::where('order_id', $order->id)->first();
        if ($existing) {
            return $existing;
        }

        $transactionId = strtoupper($gateway->code) . '-' . strtoupper(Str::random(12));
        $currency = config('ecommerce.currency', 'BDT');
        $amount = (float) $order->total_amount;
        $net = max(0, round($amount - $gatewayFee, 2));

        $gatewayResponse = [
            'success'        => true,
            'status'         => 'pending',
            'driver'         => $gateway->driver,
            'transaction_id' => $transactionId,
            'message'        => $gateway->requires_online_action
                ? "Awaiting online payment confirmation via {$gateway->name}."
                : ($gateway->code === 'cod'
                    ? 'Cash on delivery order placed.'
                    : "Awaiting manual verification for {$gateway->name}."),
        ];

        $payment = Payment::create([
            'order_id'         => $order->id,
            'payment_method'   => $gateway->code,
            'payment_status'   => 'pending',
            'transaction_id'   => $transactionId,
            'gateway'          => $gateway->code,
            'status'           => 'pending',
            'amount'           => $amount,
            'fee'              => $gatewayFee,
            'net'              => $net,
            'currency'         => $currency,
            'gateway_response' => $gatewayResponse,
            'paid_at'          => null,
        ]);

        $payment->transactions()->create([
            'order_id'         => $order->id,
            'transaction_id'   => $transactionId,
            'type'             => 'payment',
            'amount'           => $amount,
            'fee'              => $gatewayFee,
            'net'              => $net,
            'currency'         => $currency,
            'status'           => 'pending',
            'gateway_response' => $gatewayResponse,
            'notes'            => "Initialized via checkout ({$gateway->name}).",
        ]);

        return $payment;
    }

    /**
     * Start a hosted online payment session for an order.
     *
     * The payment row is created before the provider call so a provider outage
     * still leaves an auditable pending attempt (and never a 500/rolled-back order).
     */
    public function initiateOnlinePayment(Order $order, PaymentGateway $gatewayConfig, float $gatewayFee = 0, array $customer = []): Payment
    {
        $amount = (float) ($order->total_amount ?? $order->total ?? 0);
        $currency = config('ecommerce.currency', 'BDT');

        $payment = Payment::where('order_id', $order->id)->latest('id')->first();

        // A completed payment is final; replaying initiation must not create another one.
        if ($payment && $payment->payment_status === 'paid') {
            return $payment;
        }

        // An expired attempt is dead: retire it for the audit trail and start a
        // fresh reservation instead of handing the customer the stale session.
        if ($payment && $this->reservationExpired($payment)) {
            $this->retireExpiredAttempt($payment);
            $payment = null;
        }

        // Reuse an existing live hosted session for this gateway (idempotent retry).
        if (
            $payment
            && $payment->gateway === $gatewayConfig->code
            && $payment->status === 'pending'
            && ! empty($payment->gateway_response['redirect_url'])
        ) {
            return $payment;
        }

        $expiresAt = now()->addMinutes(max(1, (int) config('ecommerce.payments.session_ttl_minutes', 30)));

        $fee = round($gatewayFee, 2);
        $net = max(0, round($amount - $fee, 2));

        $payment ??= new Payment(['order_id' => $order->id]);

        $payment->fill([
            'payment_method' => $gatewayConfig->code,
            'payment_status' => 'pending',
            'gateway'        => $gatewayConfig->code,
            'status'         => 'pending',
            'amount'         => $amount,
            'fee'            => $fee,
            'net'            => $net,
            'currency'       => $currency,
            'expires_at'     => $expiresAt,
        ])->save();

        $driver = $this->makeGateway($gatewayConfig);

        if (! $driver instanceof HostedRedirectGateway) {
            throw new \InvalidArgumentException("Gateway {$gatewayConfig->code} does not support hosted checkout.");
        }

        $customer = array_merge([
            'customer_name'     => $order->shipping_name ?: config('ecommerce.store_name', 'Customer'),
            'customer_email'    => $order->shipping_email ?: config('ecommerce.store_email'),
            'customer_phone'    => $order->shipping_phone ?: config('ecommerce.store_phone'),
            'customer_address'  => $order->shipping_address_line1 ?: 'N/A',
            'customer_city'     => $order->shipping_city ?: 'Dhaka',
            'customer_postcode' => $order->shipping_postal_code ?: '1000',
            'customer_country'  => $order->shipping_country ?: 'Bangladesh',
            'product_name'      => 'Order ' . $order->order_number,
            'item_count'        => (int) $order->items()->sum('quantity'),
            'order_uuid'        => $order->uuid,
        ], $customer);

        try {
            $result = $driver->charge(array_merge($customer, [
                'amount'        => $amount,
                'currency'      => $currency,
                'order_id'      => $order->id,
                'order_number'  => $order->order_number,
                'payment_uuid'  => $payment->uuid,
                'tran_id'       => $payment->uuid,
            ]));
        } catch (\Throwable $e) {
            Log::channel('payments')->error('Payment initiation failed', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'gateway' => $gatewayConfig->code,
                'error' => $e->getMessage(),
            ]);

            $result = [
                'success' => false,
                'status'  => 'failed',
                'message' => 'The payment gateway is temporarily unavailable. Please try again.',
            ];
        }

        $response = [
            'success'      => (bool) ($result['success'] ?? false),
            'status'       => (string) ($result['status'] ?? 'failed'),
            'driver'       => $gatewayConfig->driver,
            'redirect_url' => $result['redirect_url'] ?? null,
            'session_key'  => $result['session_key'] ?? null,
            'message'      => $result['message'] ?? null,
        ];

        $payment->update([
            'gateway_response' => array_merge($payment->gateway_response ?? [], $response),
        ]);

        $transactionData = [
            'order_id'         => $order->id,
            'transaction_id'   => $payment->transaction_id,
            'type'             => 'payment',
            'amount'           => $amount,
            'fee'              => $fee,
            'net'              => $net,
            'currency'         => $currency,
            'status'           => 'pending',
            'gateway_response' => $response,
            'notes'            => "Hosted session via {$gatewayConfig->name}.",
        ];

        $existingTransaction = $payment->transactions()->where('type', 'payment')->latest('id')->first();
        $existingTransaction
            ? $existingTransaction->update($transactionData)
            : $payment->transactions()->create($transactionData);

        if (! $response['success']) {
            Log::channel('payments')->warning('Payment initiation rejected', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'gateway' => $gatewayConfig->code,
                'message' => $response['message'],
            ]);
        }

        return $payment->fresh(['transactions']);
    }

    /**
     * Process a payment for an order.
     */
    public function processPayment(Order $order, string $method, array $data = []): Payment
    {
        $orderTotal = (float) ($order->total_amount ?? $order->total ?? 0);

        $gatewayConfig = $this->gatewayService->resolveActiveGatewayOrFail(
            $method,
            $orderTotal,
            config('ecommerce.currency', 'BDT')
        );

        if (! $gatewayConfig->requires_online_action && ! isset($this->gateways[$gatewayConfig->driver])) {
            return DB::transaction(fn () => $this->initiateCheckoutPayment(
                $order,
                $gatewayConfig,
                (float) ($order->payment_fee ?? 0)
            ));
        }

        $gateway = $this->makeGateway($gatewayConfig);

        // Hosted gateways (SSLCommerz) return a redirect instead of charging inline.
        if ($gateway instanceof HostedRedirectGateway) {
            return $this->initiateOnlinePayment(
                $order,
                $gatewayConfig,
                (float) ($order->payment_fee ?? 0),
                $data
            );
        }

        $result = $gateway->charge(array_merge($data, [
            'amount'   => $orderTotal,
            'currency' => config('ecommerce.currency', 'BDT'),
            'order_id' => $order->id,
        ]));

        return DB::transaction(function () use ($order, $method, $gatewayConfig, $result, $orderTotal) {
            $status = ($result['status'] ?? 'pending') === 'completed' ? 'completed' : 'pending';
            $fee = (float) ($result['fee'] ?? $order->payment_fee ?? 0);
            $amount = $orderTotal;
            $net = max(0, round($amount - $fee, 2));

            $payment = Payment::create([
                'order_id'         => $order->id,
                'payment_method'   => $gatewayConfig->code,
                'payment_status'   => $status === 'completed' ? 'paid' : 'pending',
                'transaction_id'   => $result['transaction_id'] ?? null,
                'gateway'          => $gatewayConfig->code,
                'status'           => $status,
                'amount'           => $amount,
                'fee'              => $fee,
                'net'              => $net,
                'currency'         => config('ecommerce.currency', 'BDT'),
                'gateway_response' => $result,
                'paid_at'          => $status === 'completed' ? now() : null,
            ]);

            // Log transaction
            $payment->transactions()->create([
                'order_id'         => $order->id,
                'transaction_id'   => $result['transaction_id'] ?? null,
                'type'             => 'payment',
                'amount'           => $amount,
                'fee'              => $fee,
                'net'              => $net,
                'currency'         => config('ecommerce.currency', 'BDT'),
                'status'           => $status,
                'gateway_response' => $result,
            ]);

            if ($status === 'completed') {
                $order->update([
                    'payment_status' => 'paid',
                    'paid_at'        => now(),
                ]);
            }

            Log::info('Payment processed', [
                'order_id'       => $order->id,
                'method'         => $method,
                'transaction_id' => $result['transaction_id'] ?? null,
                'status'         => $status,
            ]);

            return $payment;
        });
    }

    /**
     * Process a full or partial refund.
     */
    public function processRefund(Payment $payment, float $amount, string $reason = '', ?User $processedBy = null): Refund
    {
        $gateway = $this->gatewayFor((string) ($payment->gateway ?: $payment->payment_method));
        $result = $gateway->refund($payment->transaction_id, $amount);

        return DB::transaction(function () use ($payment, $amount, $reason, $processedBy, $result) {
            $refund = Refund::create([
                'payment_id'           => $payment->id,
                'order_id'             => $payment->order_id,
                'refund_transaction_id' => $result['refund_id'] ?? $result['transaction_id'] ?? null,
                'amount'               => $amount,
                'currency'             => $payment->currency,
                'reason'               => $reason,
                'status'               => $result['status'] === 'succeeded' ? 'completed' : ($result['success'] ? 'pending' : 'failed'),
                'processed_by'         => $processedBy?->id,
                'processed_at'         => $result['status'] === 'succeeded' ? now() : null,
                'gateway_response'     => $result,
            ]);

            // Log refund transaction
            $payment->transactions()->create([
                'order_id'       => $payment->order_id,
                'transaction_id' => $refund->refund_transaction_id,
                'type'           => $refund->amount >= $payment->amount ? 'refund' : 'partial_refund',
                'amount'         => -$amount,
                'fee'            => $result['fee'] ?? 0,
                'net'            => -($amount + ($result['fee'] ?? 0)),
                'currency'       => $payment->currency,
                'status'         => $refund->status === 'completed' ? 'completed' : 'pending',
                'gateway_response' => $result,
                'notes'          => $reason,
            ]);

            // Update payment status
            $totalRefunded = $payment->refunds()->completed()->sum('amount');
            if ($totalRefunded >= $payment->amount) {
                $payment->update(['payment_status' => 'refunded']);
                $payment->order->update(['payment_status' => 'refunded']);
            } else {
                $payment->update(['payment_status' => 'partially_refunded']);
            }

            Log::info('Refund processed', [
                'payment_id' => $payment->id,
                'order_id'   => $payment->order_id,
                'amount'     => $amount,
                'status'     => $refund->status,
            ]);

            return $refund;
        });
    }

    /**
     * Unified order refund supporting online gateways AND COD / manual / store-credit settlement refunds.
     */
    /**
     * @param  array{method?: string|null, reference?: string|null}|null  $disbursement
     *         How the money left for a manual refund (cash, bank, bKash…). A
     *         completed manual refund without it cannot be tied to a payout.
     */
    public function refundForOrder(
        Order $order,
        float $amount,
        string $reason = '',
        ?User $processedBy = null,
        string $resolutionType = 'refund',
        ?array $disbursement = null
    ): Refund {
        return DB::transaction(function () use ($order, $amount, $reason, $processedBy, $resolutionType, $disbursement) {
            $payment = Payment::where('order_id', $order->id)->latest('id')->lockForUpdate()->first();

            if (! $payment) {
                $payment = Payment::create([
                    'order_id'       => $order->id,
                    'payment_method' => $order->payment_method ?: 'cod',
                    'payment_status' => $order->payment_status ?: 'paid',
                    'gateway'        => $order->payment_method ?: 'cod',
                    'status'         => 'completed',
                    'transaction_id' => 'ORD-' . strtoupper(Str::random(12)),
                    'amount'         => (float) $order->total_amount,
                    'fee'            => 0,
                    'net'            => (float) $order->total_amount,
                    'currency'       => config('payments.currency', 'BDT'),
                    'paid_at'        => $order->paid_at ?? now(),
                ]);
            }

            $method = strtolower((string) ($payment->gateway ?: $payment->payment_method ?: $order->payment_method));
            if ($method !== 'cod' && $resolutionType === 'refund' && ! empty($payment->transaction_id)) {
                try {
                    return $this->processRefund($payment, $amount, $reason, $processedBy);
                } catch (\Throwable) {
                    // Fallback below for offline/manual settlement refund record
                }
            }

            $refundTxId = 'RFD-' . strtoupper(Str::random(12));
            $refund = Refund::create([
                'payment_id'            => $payment->id,
                'order_id'              => $order->id,
                'refund_transaction_id' => $refundTxId,
                'amount'                => $amount,
                'currency'              => $payment->currency ?: 'BDT',
                'reason'                => $reason,
                'status'                => 'completed',
                'disbursement_method'   => $disbursement['method'] ?? null,
                'disbursement_reference'=> $disbursement['reference'] ?? null,
                'processed_by'          => $processedBy?->id,
                'processed_at'          => now(),
                'gateway_response'      => [
                    'channel'         => $resolutionType === 'store_credit' ? 'store_credit' : ($method === 'cod' ? 'cod_manual_refund' : 'manual_refund'),
                    'original_method' => $method,
                    'disbursement'    => $disbursement,
                ],
            ]);

            $payment->transactions()->create([
                'order_id'         => $order->id,
                'transaction_id'   => $refundTxId,
                'type'             => $amount >= (float) $payment->amount ? 'refund' : 'partial_refund',
                'amount'           => -$amount,
                'fee'              => 0,
                'net'              => -$amount,
                'currency'         => $payment->currency ?: 'BDT',
                'status'           => 'completed',
                'gateway_response' => $refund->gateway_response,
                'notes'            => $reason,
            ]);

            $totalRefunded = (float) $payment->refunds()->completed()->sum('amount');
            if ($totalRefunded >= (float) $payment->amount) {
                $payment->update(['payment_status' => 'refunded', 'status' => 'refunded']);
                $order->update(['payment_status' => 'refunded']);
            } else {
                $payment->update(['payment_status' => 'partially_refunded', 'status' => 'partially_refunded']);
            }

            return $refund->fresh();
        }, 3);
    }

    /**
     * Verify a payment with the gateway.
     */
    public function verifyPayment(string $transactionId, string $method): array
    {
        $gateway = $this->gatewayFor($method);
        return $gateway->verify($transactionId);
    }

    /**
     * Apply a verified provider callback to the payment/order state machine.
     *
     * Everything runs under a transaction with a row lock, so a duplicate or
     * concurrent webhook cannot book the same payment twice.
     *
     * @return array{status: string, payment: Payment|null, order: Order|null, error?: string}
     */
    public function handleGatewayCallback(WebhookResult $result): array
    {
        return DB::transaction(function () use ($result) {
            $payment = null;
            $reference = trim((string) ($result->reference ?? ''));

            if ($reference !== '') {
                $payment = Payment::where('uuid', $reference)->lockForUpdate()->first();
            }

            if (! $payment && ! empty($result->transactionId)) {
                $payment = Payment::where('transaction_id', $result->transactionId)->lockForUpdate()->first();
            }

            if (! $payment) {
                Log::channel('payments')->error('Webhook references an unknown payment', [
                    'provider' => $result->eventType,
                    'event_id' => $result->eventId,
                    'reference' => $reference,
                ]);

                return [
                    'status'  => 'failed',
                    'payment' => null,
                    'order'   => null,
                    'error'   => 'Unknown payment reference.',
                ];
            }

            $order = $payment->order()->lockForUpdate()->first();

            if ($payment->payment_status === 'paid') {
                return [
                    'status'  => 'ignored',
                    'payment' => $payment,
                    'order'   => $order,
                    'error'   => 'Payment is already paid.',
                ];
            }

            if ($this->reservationExpired($payment)) {
                Log::channel('payments')->warning('Expired payment attempt ignored', [
                    'payment_id' => $payment->id,
                    'order_id'   => $payment->order_id,
                    'status'     => $payment->payment_status,
                    'expires_at' => $payment->expires_at?->toIso8601String(),
                    'event_id'   => $result->eventId,
                ]);

                return [
                    'status'  => 'ignored',
                    'payment' => $payment,
                    'order'   => $order,
                    'error'   => 'Payment attempt has expired.',
                ];
            }

            if ($order && in_array($order->status, ['cancelled', 'refunded'], true)) {
                return [
                    'status'  => 'ignored',
                    'payment' => $payment,
                    'order'   => $order,
                    'error'   => 'Order is no longer payable.',
                ];
            }

            if ($this->callbackAmountMismatches($payment, $result)) {
                Log::channel('payments')->error('Payment amount mismatch', [
                    'payment_id'       => $payment->id,
                    'order_id'         => $payment->order_id,
                    'expected_amount'  => (float) $payment->amount,
                    'provider_amount'  => $result->amount,
                    'expected_currency'=> $payment->currency,
                    'provider_currency'=> $result->currency,
                    'event_id'         => $result->eventId,
                ]);

                return [
                    'status'  => 'disputed',
                    'payment' => $payment,
                    'order'   => $order,
                    'error'   => 'Provider amount or currency does not match the payment.',
                ];
            }

            return match ($result->outcome) {
                'paid'               => $this->applyPaidCallback($payment, $order, $result),
                'failed', 'cancelled'=> $this->applyFailedCallback($payment, $order, $result),
                default              => [
                    'status'  => 'ignored',
                    'payment' => $payment,
                    'order'   => $order,
                    'error'   => 'No payment state change for this callback.',
                ],
            };
        }, 3);
    }

    /**
     * @return array{status: string, payment: Payment, order: Order|null}
     */
    private function applyPaidCallback(Payment $payment, ?Order $order, WebhookResult $result): array
    {
        $providerTransactionId = $result->transactionId ?: $payment->transaction_id;
        $gatewayResponse = array_merge($payment->gateway_response ?? [], [
            'provider_status'    => 'paid',
            'provider_reference' => $providerTransactionId,
            'confirmed_by'       => 'webhook',
            // SSLCommerz needs val_id to refund or re-validate a transaction, so
            // keep it on the payment instead of only in the raw callback row.
            'val_id'             => $result->raw['val_id'] ?? ($payment->gateway_response['val_id'] ?? null),
            'bank_tran_id'       => $result->raw['bank_tran_id'] ?? $providerTransactionId,
        ]);

        $payment->update([
            'payment_status'   => 'paid',
            'status'           => 'completed',
            'transaction_id'   => $providerTransactionId,
            'gateway_response' => $gatewayResponse,
            'paid_at'          => now(),
        ]);

        $transaction = $payment->transactions()->where('type', 'payment')->latest('id')->first();
        $transactionData = [
            'transaction_id'   => $providerTransactionId,
            'status'           => 'completed',
            'gateway_response' => $gatewayResponse,
            'notes'            => 'Confirmed by verified provider webhook.',
        ];

        $transaction
            ? $transaction->update($transactionData)
            : $payment->transactions()->create(array_merge($transactionData, [
                'order_id' => $payment->order_id,
                'type'     => 'payment',
                'amount'   => $payment->amount,
                'fee'      => $payment->fee,
                'net'      => $payment->net,
                'currency' => $payment->currency,
            ]));

        if ($order && $order->payment_status !== 'paid') {
            // Reuse the order service so paid_at, invoice status and the activity
            // log stay consistent with an admin marking the order paid.
            app(\Modules\Orders\Services\OrderService::class)->markPaid($order);
        }

        Log::channel('payments')->info('Payment confirmed by webhook', [
            'payment_id' => $payment->id,
            'order_id'   => $payment->order_id,
            'event_id'   => $result->eventId,
        ]);

        return ['status' => 'processed', 'payment' => $payment->fresh(), 'order' => $order?->fresh()];
    }

    /**
     * @return array{status: string, payment: Payment, order: Order|null}
     */
    private function applyFailedCallback(Payment $payment, ?Order $order, WebhookResult $result): array
    {
        $gatewayResponse = array_merge($payment->gateway_response ?? [], [
            'provider_status' => $result->outcome,
            'provider_reference' => $result->transactionId,
            'message'         => $result->message,
            'confirmed_by'    => 'webhook',
        ]);

        $payment->update([
            'payment_status'   => 'failed',
            'status'           => 'failed',
            'gateway_response' => $gatewayResponse,
        ]);

        $payment->transactions()
            ->where('type', 'payment')
            ->latest('id')
            ->first()
            ?->update([
                'status'           => 'failed',
                'gateway_response' => $gatewayResponse,
                'notes'            => 'Provider reported a failed/cancelled payment.',
            ]);

        if ($order && $order->payment_status === 'pending') {
            $order->update(['payment_status' => 'failed']);
        }

        Log::channel('payments')->warning('Payment failed at provider', [
            'payment_id' => $payment->id,
            'order_id'   => $payment->order_id,
            'event_id'   => $result->eventId,
            'message'    => $result->message,
        ]);

        return ['status' => 'processed', 'payment' => $payment->fresh(), 'order' => $order?->fresh()];
    }

    /**
     * A reservation is expired once its `expires_at` has passed and the attempt
     * never settled. Settled money (`paid`, refunded) is never discarded, and an
     * attempt without `expires_at` (COD, manual, legacy rows) never expires.
     */
    private function reservationExpired(Payment $payment): bool
    {
        if (! $payment->expires_at instanceof \DateTimeInterface) {
            return false;
        }

        if (! $payment->expires_at->isPast()) {
            return false;
        }

        return ! in_array($payment->payment_status, ['paid', 'refunded', 'partially_refunded'], true);
    }

    /**
     * Retire an expired attempt without deleting it, so the abandoned session and
     * its ledger row stay auditable.
     */
    private function retireExpiredAttempt(Payment $payment): void
    {
        $payment->update([
            'payment_status'   => 'expired',
            'status'           => 'expired',
            'gateway_response' => array_merge($payment->gateway_response ?? [], [
                'provider_status' => 'expired',
                'expired_at'      => now()->toIso8601String(),
            ]),
        ]);

        $payment->transactions()
            ->where('type', 'payment')
            ->latest('id')
            ->first()
            ?->update([
                'status' => 'failed',
                'notes'  => 'Reservation expired before the provider confirmed the payment.',
            ]);

        Log::channel('payments')->info('Expired payment attempt retired', [
            'payment_id' => $payment->id,
            'order_id'   => $payment->order_id,
            'expires_at' => $payment->expires_at?->toIso8601String(),
        ]);
    }

    private function callbackAmountMismatches(Payment $payment, WebhookResult $result): bool
    {
        if ($result->amount !== null && abs(round($result->amount, 2) - round((float) $payment->amount, 2)) >= 0.01) {
            return true;
        }

        if (
            $result->currency !== null
            && $result->currency !== ''
            && strcasecmp($result->currency, (string) $payment->currency) !== 0
        ) {
            return true;
        }

        return false;
    }

    /**
     * Get payment history for an order.
     */
    public function getOrderPayments(Order $order)
    {
        return $order->payment()->with('transactions', 'refunds')->first();
    }

    // ─── Payment Method Management ────────────────────────────────

    public function getUserPaymentMethods(User $user)
    {
        return PaymentMethod::where('user_id', $user->id)->get();
    }

    public function storePaymentMethod(User $user, array $data): PaymentMethod
    {
        if (!empty($data['is_default'])) {
            PaymentMethod::where('user_id', $user->id)->update(['is_default' => false]);
        }

        $method = PaymentMethod::create(array_merge($data, ['user_id' => $user->id]));

        // If this is the first method, make it default
        if (PaymentMethod::where('user_id', $user->id)->count() === 1) {
            $method->update(['is_default' => true]);
        }

        return $method;
    }

    public function deletePaymentMethod(PaymentMethod $method, User $user): void
    {
        if ($method->user_id !== $user->id) {
            abort(403);
        }
        $method->delete();
    }

    // ─── Gateway Registration ─────────────────────────────────────

    public function registerGateway(string $name, PaymentGatewayInterface $gateway): void
    {
        $this->gateways[$name] = $gateway;
    }

    public function getAvailableGateways(): array
    {
        return array_keys($this->gateways);
    }

    // ─── Helpers ──────────────────────────────────────────────────

    /**
     * Resolve a driver for a gateway code (e.g. `sslcommerz`) using its
     * admin-configured row so credentials and mode are available.
     */
    public function gatewayFor(string $code): PaymentGatewayInterface
    {
        $config = PaymentGateway::withTrashed()
            ->where('code', strtolower(trim($code)))
            ->first();

        if ($config) {
            return $this->makeGateway($config);
        }

        return $this->resolveGateway($code);
    }

    private function makeGateway(PaymentGateway $config): PaymentGatewayInterface
    {
        $class = self::driverClasses()[$config->driver] ?? null;

        if (! $class) {
            throw new \InvalidArgumentException("Unsupported payment method: {$config->code}");
        }

        $gateway = app($class);

        if ($gateway instanceof ConfigurableGatewayInterface) {
            $gateway->configure($config);
        }

        return $gateway;
    }

    private function resolveGateway(string $method): PaymentGatewayInterface
    {
        return $this->gateways[$method] ?? throw new \InvalidArgumentException("Unsupported payment method: {$method}");
    }
}

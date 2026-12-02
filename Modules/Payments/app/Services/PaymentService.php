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
     * A payment gateway row whose `driver` is absent here (bKash, Nagad, SSLCommerz today)
     * has no implementation, so it must never be offered or accepted at checkout.
     *
     * @return array<string, class-string<PaymentGatewayInterface>>
     */
    public static function driverClasses(): array
    {
        return [
            'cod'    => CodGateway::class,
            'stripe' => StripeGateway::class,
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

        $gateway = $this->resolveGateway($gatewayConfig->driver);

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
        $gateway = $this->resolveGateway($payment->payment_method ?? $payment->gateway);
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
    public function refundForOrder(
        Order $order,
        float $amount,
        string $reason = '',
        ?User $processedBy = null,
        string $resolutionType = 'refund'
    ): Refund {
        return DB::transaction(function () use ($order, $amount, $reason, $processedBy, $resolutionType) {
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
                'processed_by'          => $processedBy?->id,
                'processed_at'          => now(),
                'gateway_response'      => [
                    'channel'         => $resolutionType === 'store_credit' ? 'store_credit' : ($method === 'cod' ? 'cod_manual_refund' : 'manual_refund'),
                    'original_method' => $method,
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
        $gateway = $this->resolveGateway($method);
        return $gateway->verify($transactionId);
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

    private function resolveGateway(string $method): PaymentGatewayInterface
    {
        return $this->gateways[$method] ?? throw new \InvalidArgumentException("Unsupported payment method: {$method}");
    }
}

<?php

namespace Modules\Payments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Models\Order;
use Modules\Payments\Http\Resources\RefundResource;
use Modules\Payments\Models\Payment;
use Modules\Payments\Services\PaymentService;

class AdminRefundController
{
    use ApiResponse;

    public function __construct(private PaymentService $paymentService) {}

    /**
     * POST /api/v1/admin/payments/{payment}/refund
     * Process a refund for a payment.
     */
    public function refund(Payment $payment, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:'.$payment->amount,
            'reason' => 'nullable|string|max:500',
            'disbursement_method' => 'nullable|string|max:30',
            'disbursement_reference' => 'nullable|string|max:120',
        ]);

        $method = strtolower((string) ($payment->gateway ?: $payment->payment_method));
        $disbursement = [
            'method' => $validated['disbursement_method'] ?? null,
            'reference' => $validated['disbursement_reference'] ?? null,
        ];

        // COD and manual payments have no provider to refund through: the money
        // leaves as cash or a transfer, so the refund is recorded with the payout
        // reference instead of being pushed at a gateway that will refuse it.
        $refund = in_array($method, ['cod', 'manual', 'bank_transfer'], true)
            ? $this->paymentService->refundForOrder(
                $payment->order,
                (float) $validated['amount'],
                $validated['reason'] ?? '',
                $request->user(),
                'refund',
                $disbursement
            )
            : $this->paymentService->processRefund(
                $payment,
                $validated['amount'],
                $validated['reason'] ?? '',
                $request->user()
            );

        return $this->successResponse(new RefundResource($refund), 'Refund processed.');
    }

    /**
     * GET /api/v1/admin/orders/{order}/payments
     * View payment details for an order.
     */
    public function orderPayment(string $orderNumber): JsonResponse
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();
        $payment = $this->paymentService->getOrderPayments($order);

        if (! $payment) {
            return $this->successResponse(null, 'No payment found.');
        }

        $payment->load('transactions', 'refunds');

        return $this->successResponse($payment);
    }
}

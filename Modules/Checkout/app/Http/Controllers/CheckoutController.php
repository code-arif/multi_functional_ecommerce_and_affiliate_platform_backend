<?php

namespace Modules\Checkout\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Cart\Services\CartService;
use Modules\Checkout\Http\Requests\CheckoutRequest;
use Modules\Checkout\Services\CheckoutService;
use Modules\Core\Traits\ApiResponse;

class CheckoutController
{
    use ApiResponse;

    public function __construct(
        private CheckoutService $checkoutService,
        private CartService $cartService
    ) {}

    /**
     * POST /api/v1/checkout/preview
     * Get authoritative order preview/summary before placing order.
     */
    public function preview(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart($request->user(), null);

        if ($cart->isEmpty) {
            return $this->errorResponse('Your cart is empty.', null, 400);
        }

        $preview = $this->checkoutService->preview(
            $cart,
            $request->user(),
            $request->only(['address_uuid', 'shipping_address', 'shipping_method', 'shipping_rate_uuid', 'payment_method'])
        );

        return $this->successResponse($preview, 'Order preview generated.');
    }

    /**
     * POST /api/v1/checkout
     * Place an order (process checkout with idempotency support).
     */
    public function process(CheckoutRequest $request): JsonResponse
    {
        $cart = $this->cartService->getCart($request->user(), null);

        $idempotencyKey = $request->header('Idempotency-Key')
            ?? $request->header('X-Idempotency-Key')
            ?? $request->validated('idempotency_key');

        if ($cart->isEmpty && ! $idempotencyKey) {
            return $this->errorResponse('Your cart is empty.', null, 400);
        }

        try {
            $result = $this->checkoutService->processCheckoutWithIdempotency(
                $cart,
                $request->user(),
                $request->validated(),
                $idempotencyKey
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        if (! empty($result['replayed'])) {
            return $this->successResponse(
                $result['payload'],
                $result['payload']['message'] ?? 'Order already processed.'
            );
        }

        return $this->createdResponse($result['payload']);
    }

    /**
     * GET /api/v1/checkout/shipping-options
     * Get available shipping methods per vendor group.
     */
    public function shippingOptions(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart($request->user(), null);

        if ($cart->isEmpty) {
            return $this->errorResponse('Your cart is empty.', null, 400);
        }

        $address = $request->only(['country', 'state', 'city', 'postal_code']);
        $options = $this->checkoutService->getShippingOptions($cart, $address);

        return $this->successResponse($options);
    }

    /**
     * GET /api/v1/checkout/shipping-cost
     * Calculate shipping cost for the authenticated user's cart.
     */
    public function shippingCost(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart($request->user(), null);
        $options = $this->checkoutService->getShippingOptions($cart);
        $method = $request->input('method', 'standard');

        $cost = collect($options)->sum(function ($group) use ($method) {
            $matched = collect($group['methods'])->firstWhere('id', $method) ?? $group['methods'][0] ?? null;

            return $matched['cost'] ?? 0;
        });

        return $this->successResponse([
            'shipping_cost' => round((float) $cost, 2),
            'free_over'     => config('ecommerce.shipping.free_over', 1000),
        ]);
    }

    /**
     * POST /api/v1/checkout/calculate-tax
     * The tax the checkout would charge for this cart: authoritative prices, the coupon
     * applied, and the post-discount base. It runs the same quote as `POST /checkout`,
     * so a second arithmetic path cannot drift from the charge.
     */
    public function calculateTax(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart($request->user(), null);

        $validated = $request->validate([
            'country' => 'nullable|string|max:100',
            'state'   => 'nullable|string|max:100',
        ]);

        $quote = $this->checkoutService->preview($cart, $request->user(), [
            'shipping_address' => array_filter([
                'country' => $validated['country'] ?? null,
                'state'   => $validated['state'] ?? null,
            ], fn ($value) => $value !== null && $value !== ''),
        ]);

        return $this->successResponse([
            'subtotal'       => $quote['subtotal'],
            'taxable_amount' => round($quote['subtotal'] - $quote['discount_total'], 2),
            'tax_rate'       => $quote['tax_rate'],
            'tax_amount'     => $quote['tax_total'],
        ]);
    }
}

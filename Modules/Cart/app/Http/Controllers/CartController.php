<?php

namespace Modules\Cart\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cart\Http\Resources\CartResource;
use Modules\Cart\Services\CartService;
use Modules\Core\Traits\ApiResponse;

class CartController
{
    use ApiResponse;

    public function __construct(private CartService $cartService) {}

    public function index(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        return $this->successResponse(new CartResource($cart));
    }

    public function addItem(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_uuid' => 'required|exists:products,uuid',
            'variant_uuid' => 'nullable|exists:product_variants,uuid',
            'quantity'     => 'integer|min:1|max:' . config('ecommerce.cart.max_quantity', 100),
        ]);

        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        $this->cartService->addItem($cart, $validated);

        return $this->createdResponse(
            new CartResource($this->cartService->loadCartRelations($cart->fresh())),
            'Item added to cart.'
        );
    }

    public function updateItem(string $item, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => 'required|integer|min:0|max:' . config('ecommerce.cart.max_quantity', 100),
        ]);

        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        $cartItem = $cart->items()->where('uuid', $item)->firstOrFail();
        $this->cartService->updateItem($cartItem, $validated);

        return $this->successResponse(
            new CartResource($this->cartService->loadCartRelations($cart->fresh())),
            'Cart updated.'
        );
    }

    public function removeItem(string $item, Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        $cartItem = $cart->items()->where('uuid', $item)->firstOrFail();
        $updatedCart = $this->cartService->removeItem($cartItem);

        return $this->successResponse(
            new CartResource($updatedCart),
            'Item removed from cart.'
        );
    }

    public function clear(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        $clearedCart = $this->cartService->clearCart($cart);

        return $this->successResponse(
            new CartResource($clearedCart),
            'Cart cleared.'
        );
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => 'required|string|max:50']);

        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        $cart = $this->cartService->applyCoupon($cart, $validated['code']);

        return $this->successResponse(new CartResource($cart), 'Coupon applied.');
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        $cart = $this->cartService->removeCoupon($cart);

        return $this->successResponse(new CartResource($cart), 'Coupon removed.');
    }

    /**
     * POST /api/v1/cart/merge
     * Merge anonymous guest cart (X-Session-ID or session_id) into authenticated user's cart on sign-in.
     */
    public function merge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'nullable|string|max:100',
        ]);

        $user = $this->resolveActor($request);
        if (!$user) {
            return $this->errorResponse('Unauthenticated.', null, 401);
        }

        $sessionId = $validated['session_id'] ?? $this->resolveSessionId($request);
        if (empty($sessionId)) {
            $cart = $this->cartService->getCart($user, null);
            return $this->successResponse([
                'cart'         => new CartResource($cart),
                'merged_count' => 0,
                'warnings'     => [],
            ], 'Cart retrieved.');
        }

        $result = $this->cartService->mergeGuestCartWithReport($sessionId, $user);

        return $this->successResponse([
            'cart'         => new CartResource($result['cart']),
            'merged_count' => $result['merged_count'],
            'warnings'     => $result['warnings'],
        ], 'Guest cart merged successfully.');
    }

    /**
     * POST /api/v1/cart/validate
     * Re-validate item availability, live prices, and stock caps prior to checkout.
     */
    public function validateCart(Request $request): JsonResponse
    {
        $cart = $this->cartService->getCart(
            $this->resolveActor($request),
            $this->resolveSessionId($request)
        );

        $report = $this->cartService->validateCartForCheckout($cart);

        return $this->successResponse([
            'valid'    => $report['valid'],
            'warnings' => $report['warnings'],
            'cart'     => new CartResource($report['cart']),
        ], $report['valid'] ? 'Cart is ready for checkout.' : 'Some cart items require attention.');
    }

    private function resolveActor(Request $request): ?User
    {
        $user = $request->user('sanctum') ?? $request->user();
        return $user instanceof User ? $user : null;
    }

    private function resolveSessionId(Request $request): ?string
    {
        $header = $request->header('X-Session-ID');
        return is_string($header) && trim($header) !== '' ? trim($header) : null;
    }
}

<?php

namespace Modules\Cart\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Cart\Http\Resources\WishlistResource;
use Modules\Cart\Services\CartService;
use Modules\Cart\Services\WishlistService;
use Modules\Core\Traits\ApiResponse;

class WishlistController
{
    use ApiResponse;

    public function __construct(
        private WishlistService $wishlistService,
        private CartService $cartService
    ) {}

    /**
     * GET /api/v1/wishlist
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search'     => 'nullable|string|max:120',
            'in_stock'   => 'nullable|boolean',
            'sort'       => 'nullable|in:newest,price_asc,price_desc',
            'per_page'   => 'nullable|integer|min:1|max:48',
            'page'       => 'nullable|integer|min:1',
            'cursor'     => 'nullable|string',
            'pagination' => 'nullable|in:cursor,page',
        ]);

        $wishlist = $this->wishlistService->getUserWishlist($request->user(), $validated);

        return $this->paginatedResponse(WishlistResource::collection($wishlist));
    }

    /**
     * GET /api/v1/wishlist/ids
     * Ultra-lightweight cached list of wishlisted product UUIDs.
     */
    public function ids(Request $request): JsonResponse
    {
        $uuids = $this->wishlistService->getUserWishlistUuids($request->user());

        return $this->successResponse([
            'uuids' => $uuids,
            'count' => count($uuids),
        ]);
    }

    /**
     * POST /api/v1/wishlist
     */
    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_uuid' => 'required|uuid|exists:products,uuid',
        ]);

        $result = $this->wishlistService->toggle($request->user(), $validated['product_uuid']);

        return $this->successResponse(
            [
                'wishlisted'     => $result['wishlisted'],
                'wishlist_count' => $result['wishlist_count'],
            ],
            $result['message']
        );
    }

    /**
     * DELETE /api/v1/wishlist/{productUuid}
     */
    public function destroy(Request $request, string $productUuid): JsonResponse
    {
        Validator::make(['product_uuid' => $productUuid], [
            'product_uuid' => 'required|uuid',
        ])->validate();

        $removed = $this->wishlistService->remove($request->user(), $productUuid);

        return $this->successResponse(
            ['wishlisted' => false, 'removed' => $removed],
            $removed ? 'Removed from wishlist.' : 'Item not in wishlist.'
        );
    }

    /**
     * DELETE /api/v1/wishlist
     */
    public function clear(Request $request): JsonResponse
    {
        $cleared = $this->wishlistService->clear($request->user());

        return $this->successResponse(
            ['cleared' => $cleared],
            'Wishlist cleared.'
        );
    }

    /**
     * POST /api/v1/wishlist/move-to-cart
     */
    public function moveToCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_uuid' => 'required|uuid|exists:products,uuid',
            'variant_uuid' => 'nullable|uuid|exists:product_variants,uuid',
            'quantity'     => 'nullable|integer|min:1|max:100',
        ]);

        $user = $request->user();

        DB::transaction(function () use ($user, $validated) {
            $cart = $this->cartService->getCart($user, null);
            $this->cartService->addItem($cart, $validated);
            $this->wishlistService->remove($user, $validated['product_uuid']);
        });

        return $this->successResponse(['wishlisted' => false], 'Item moved to cart.');
    }
}

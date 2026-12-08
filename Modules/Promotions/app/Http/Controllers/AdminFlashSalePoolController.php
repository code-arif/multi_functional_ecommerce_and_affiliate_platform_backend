<?php

namespace Modules\Promotions\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Promotions\Exceptions\FlashSaleException;
use Modules\Promotions\Http\Resources\FlashSaleItemResource;
use Modules\Promotions\Models\Promotion;
use Modules\Promotions\Services\FlashSaleService;

class AdminFlashSalePoolController
{
    use ApiResponse;

    public function __construct(private FlashSaleService $flashSales)
    {
    }

    /**
     * GET /api/v1/admin/promotions/{promotion}/flash-items
     */
    public function index(Promotion $promotion): JsonResponse
    {
        return $this->successResponse(
            FlashSaleItemResource::collection($this->flashSales->itemsFor($promotion)),
            'Flash-sale pools',
        );
    }

    /**
     * POST /api/v1/admin/promotions/{promotion}/flash-items
     * Configure pools (create or update, keyed on product + variant).
     */
    public function store(Request $request, Promotion $promotion): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.sale_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.stock_pool' => ['required', 'integer', 'min:0'],
            'items.*.per_user_limit' => ['nullable', 'integer', 'min:1'],
            'items.*.is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $items = $this->flashSales->configure($promotion, $data['items']);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse(
            FlashSaleItemResource::collection($items),
            'Flash-sale pools saved.',
        );
    }
}

<?php

namespace Modules\Promotions\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Traits\ApiResponse;
use Modules\Promotions\Http\Resources\FlashSaleItemResource;
use Modules\Promotions\Services\FlashSaleService;

class FlashSaleController
{
    use ApiResponse;

    public function __construct(private FlashSaleService $flashSales)
    {
    }

    /**
     * GET /api/v1/flash-sales
     * Public — active flash sales with their pools and remaining stock.
     */
    public function index(): JsonResponse
    {
        $sales = $this->flashSales->activeSales()->map(fn ($promotion) => [
            'uuid' => $promotion->uuid,
            'name' => $promotion->name,
            'description' => $promotion->description,
            'discount_label' => $promotion->discount_label,
            'badge_text' => $promotion->badge_text,
            'badge_color' => $promotion->badge_color,
            'starts_at' => $promotion->starts_at,
            'ends_at' => $promotion->ends_at,
            'items' => FlashSaleItemResource::collection($promotion->flashItems)->resolve(),
        ])->values();

        return $this->successResponse($sales);
    }
}

<?php

namespace Modules\Product\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Product\Services\ProductService;
use Modules\Product\Services\RecommendationService;
use Modules\Product\Transformers\ProductListResource;
use Modules\Product\Transformers\ProductResource;

class NewProductController
{
    use ApiResponse;

    public function __construct(private ProductService $productService) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only([
            'category', 'sub', 'brand', 'vendor', 'owner_type',
            'min_price', 'max_price', 'rating', 'search', 'tag',
            'sort', 'per_page', 'featured', 'new', 'bestseller',
            'in_stock', 'on_sale', 'has_video', 'type',
            'cursor', 'pagination',
        ]);

        $products = $this->productService->getProducts($filters);
        $response = $this->paginatedResponse(ProductListResource::collection($products));

        // On initial infinite-scroll load (no cursor yet), include total match count once without running COUNT(*) on scroll pages
        if ($request->input('pagination') === 'cursor' && ! $request->filled('cursor')) {
            $payload = $response->getData(true);
            $payload['pagination']['total'] = $this->productService->getProductsTotal($filters);
            $response->setData($payload);
        }

        return $response;
    }

    public function filters(): JsonResponse
    {
        return $this->successResponse($this->productService->getShopFilters());
    }

    public function show(string $slug): JsonResponse
    {
        $product = $this->productService->getBySlug($slug);

        return $this->successResponse(new ProductResource($product));
    }

    public function featured(Request $request): JsonResponse
    {
        $products = $this->productService->getFeatured(min((int) ($request->limit ?? 10), 50));

        return $this->successResponse(ProductListResource::collection($products));
    }

    public function newArrivals(Request $request): JsonResponse
    {
        $products = $this->productService->getNew(min((int) ($request->limit ?? 10), 50));

        return $this->successResponse(ProductListResource::collection($products));
    }

    public function bestsellers(Request $request): JsonResponse
    {
        $products = $this->productService->getBestsellers(min((int) ($request->limit ?? 10), 50));

        return $this->successResponse(ProductListResource::collection($products));
    }

    /**
     * GET /api/v1/products/{slug}/recommendations
     * Public — also-bought (order co-occurrence) plus similar products.
     */
    public function recommendations(string $slug, Request $request, RecommendationService $recommendations): JsonResponse
    {
        $product = $this->productService->getBySlug($slug);
        $limit = min((int) ($request->limit ?? 8), 24);
        $result = $recommendations->forProduct($product, $limit);

        return $this->successResponse([
            'also_bought' => ProductListResource::collection($result['also_bought'])->resolve(),
            'similar' => ProductListResource::collection($result['similar'])->resolve(),
        ]);
    }

    public function related(string $slug, Request $request): JsonResponse
    {
        $product = $this->productService->getBySlug($slug);
        $related = $this->productService->getRelated($product, min((int) ($request->limit ?? 8), 24));

        return $this->successResponse(ProductListResource::collection($related));
    }
}

<?php

namespace Modules\Product\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductQuestion;
use Modules\Product\Services\ProductQuestionService;
use Modules\Product\Transformers\ProductQuestionResource;

class ProductQuestionController
{
    use ApiResponse;

    public function __construct(
        private readonly ProductQuestionService $questionService
    ) {}

    /**
     * GET /api/v1/products/{slug}/questions
     * Public paginated Q&A list + counts for a product detail page.
     */
    public function index(Request $request, string $slug): JsonResponse
    {
        $product = Product::active()->where('slug', $slug)->firstOrFail();

        $validated = $request->validate([
            'search'   => 'nullable|string|max:120',
            'status'   => 'nullable|in:all,answered,pending',
            'per_page' => 'nullable|integer|min:1|max:50',
            'page'     => 'nullable|integer|min:1',
        ]);

        $res = $this->questionService->getPublicQuestions($product, $validated);
        $paginator = $res['paginator'];

        return response()->json([
            'success' => true,
            'message' => 'Product questions retrieved successfully.',
            'data'    => ProductQuestionResource::collection($paginator->items()),
            'summary' => $res['summary'],
            'pagination' => [
                'total'        => $paginator->total(),
                'per_page'     => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'from'         => $paginator->firstItem(),
                'to'           => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * POST /api/v1/products/{slug}/questions
     * Authenticated customer asks a question on an active product.
     */
    public function store(Request $request, string $slug): JsonResponse
    {
        $product = Product::active()->where('slug', $slug)->firstOrFail();

        $validated = $request->validate([
            'question'   => 'required|string|min:5|max:1000',
            'asker_name' => 'nullable|string|max:120',
        ]);

        $question = $this->questionService->askQuestion($product, $request->user(), $validated);

        return $this->createdResponse(
            new ProductQuestionResource($question),
            'Your question has been submitted! The seller has been notified.'
        );
    }

    /**
     * POST /api/v1/product-questions/{uuid}/helpful
     * Unique upvote on a helpful Q&A entry.
     */
    public function helpful(Request $request, string $uuid): JsonResponse
    {
        $question = ProductQuestion::where('uuid', $uuid)
            ->where('is_public', true)
            ->where('status', '!=', 'hidden')
            ->firstOrFail();

        $result = $this->questionService->voteHelpful(
            $question,
            auth('sanctum')->user(),
            (string) $request->ip()
        );

        return $this->successResponse(
            $result,
            $result['voted'] ? 'Marked as helpful.' : 'You have already marked this question helpful.'
        );
    }
}

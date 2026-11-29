<?php

namespace Modules\Vendor\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Product\Models\ProductQuestion;
use Modules\Product\Services\ProductQuestionService;
use Modules\Product\Transformers\ProductQuestionResource;

class VendorQuestionController
{
    use ApiResponse;

    public function __construct(
        private readonly ProductQuestionService $questionService
    ) {}

    /**
     * GET /api/v1/vendor/questions
     * List all customer questions for this vendor's products + SLA stats.
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->errorResponse('Vendor profile not found.', null, 404);
        }

        $validated = $request->validate([
            'search'   => 'nullable|string|max:120',
            'status'   => 'nullable|in:all,pending,answered,overdue_24h',
            'sort'     => 'nullable|in:pending_first,latest,oldest,popular',
            'per_page' => 'nullable|integer|min:1|max:50',
            'page'     => 'nullable|integer|min:1',
        ]);

        $perPage = (int) ($validated['per_page'] ?? 15);
        $search = trim((string) ($validated['search'] ?? ''));
        $status = $validated['status'] ?? 'all';
        $sort = $validated['sort'] ?? 'pending_first';

        $query = ProductQuestion::query()
            ->where('vendor_id', $vendor->id)
            ->where('status', '!=', 'hidden')
            ->with([
                'product:id,uuid,vendor_id,name,slug,sku,thumbnail',
                'user:id,uuid,name,email,phone,avatar',
                'vendor:id,uuid,shop_name,slug',
                'answeredBy:id,uuid,name',
            ]);

        if ($status === 'pending') {
            $query->where('status', 'pending');
        } elseif ($status === 'answered') {
            $query->where('status', 'answered');
        } elseif ($status === 'overdue_24h') {
            $query->where('status', 'pending')
                ->where('created_at', '<', now()->subHours(24));
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('question', 'like', "%{$search}%")
                    ->orWhere('answer', 'like', "%{$search}%")
                    ->orWhere('asker_name', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"))
                    ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%"));
            });
        }

        match ($sort) {
            'latest'  => $query->orderByDesc('created_at'),
            'oldest'  => $query->orderBy('created_at'),
            'popular' => $query->orderByDesc('helpful_count')->orderByDesc('created_at'),
            default   => $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
                ->orderByDesc('created_at'),
        };

        $paginator = $query->paginate($perPage);
        $summary = $this->questionService->getSlaSummary($vendor->id);

        return response()->json([
            'success' => true,
            'message' => 'Vendor product questions retrieved successfully.',
            'data'    => ProductQuestionResource::collection($paginator->items()),
            'summary' => $summary,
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
     * POST /api/v1/vendor/questions/{uuid}/answer
     * Vendor answers (or edits their answer on) a customer question on their product.
     */
    public function answer(Request $request, string $uuid): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->errorResponse('Vendor profile not found.', null, 404);
        }

        $question = ProductQuestion::with('product')->where('uuid', $uuid)->first();
        if (!$question) {
            return $this->errorResponse('Question not found.', null, 404);
        }

        $belongsToVendor = (int) ($question->vendor_id ?? $question->product?->vendor_id) === (int) $vendor->id;
        if (!$belongsToVendor) {
            return $this->errorResponse('You do not own this product question.', null, 403);
        }

        $validated = $request->validate([
            'answer' => 'required|string|min:2|max:2000',
        ]);

        $updated = $this->questionService->answerQuestion(
            $question,
            $request->user(),
            $validated['answer'],
            'vendor'
        );

        return $this->successResponse(
            new ProductQuestionResource($updated),
            'Answer published successfully.'
        );
    }
}

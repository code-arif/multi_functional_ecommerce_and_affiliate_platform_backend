<?php

namespace Modules\Product\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Product\Models\ProductQuestion;
use Modules\Product\Services\ProductQuestionService;
use Modules\Product\Transformers\ProductQuestionResource;
use Modules\Vendor\Models\Vendor;

class AdminQuestionController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ProductQuestionService $questionService
    ) {}

    /**
     * GET /api/v1/admin/questions
     * Global Admin Q&A Monitor with SLA timing ratios, vendor escalation leaderboard, and fallback answering.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status', 'all');
        $answeredByRole = $request->input('answered_by_role');
        $vendorUuid = $request->input('vendor_uuid');
        $ownerType = $request->input('owner_type', 'all');
        $sort = $request->input('sort', 'pending_first');

        $query = ProductQuestion::query()
            ->with([
                'product:id,uuid,vendor_id,name,slug,sku,thumbnail',
                'vendor:id,uuid,shop_name,slug',
                'user:id,uuid,name,email,phone,avatar',
                'answeredBy:id,uuid,name',
            ]);

        if ($status === 'pending') {
            $query->where('status', 'pending');
        } elseif ($status === 'answered') {
            $query->where('status', 'answered');
        } elseif ($status === 'hidden') {
            $query->where('status', 'hidden');
        } elseif ($status === 'overdue_24h') {
            $query->where('status', 'pending')
                ->where('created_at', '<', now()->subHours(24));
        }

        if (in_array($answeredByRole, ['vendor', 'admin'], true)) {
            $query->where('answered_by_role', $answeredByRole);
        }

        if ($ownerType === 'vendor') {
            $query->whereNotNull('vendor_id');
        } elseif ($ownerType === 'platform') {
            $query->whereNull('vendor_id');
        }

        $selectedVendorId = null;
        if (!empty($vendorUuid)) {
            $selectedVendorId = Vendor::where('uuid', $vendorUuid)->value('id');
            $selectedVendorId
                ? $query->where('vendor_id', $selectedVendorId)
                : $query->whereRaw('1 = 0');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('question', 'like', "%{$search}%")
                    ->orWhere('answer', 'like', "%{$search}%")
                    ->orWhere('asker_name', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"))
                    ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%"))
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('shop_name', 'like', "%{$search}%"));
            });
        }

        match ($sort) {
            'latest'        => $query->orderByDesc('created_at'),
            'oldest'        => $query->orderBy('created_at'),
            'slowest_sla'   => $query->orderByDesc('response_seconds')->orderByDesc('created_at'),
            'fastest_sla'   => $query->orderByRaw('CASE WHEN response_seconds IS NULL THEN 1 ELSE 0 END')
                ->orderBy('response_seconds')
                ->orderByDesc('created_at'),
            default         => $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
                ->orderBy('created_at'),
        };

        $paginator = $query->paginate($perPage);
        $summary = $this->questionService->getSlaSummary($selectedVendorId);
        $vendorSla = $this->questionService->getVendorSlaBreakdown(10);
        $vendors = Vendor::query()->select(['uuid', 'shop_name'])->orderBy('shop_name')->get();

        return response()->json([
            'success'    => true,
            'message'    => 'Admin Q&A monitor retrieved successfully.',
            'data'       => ProductQuestionResource::collection($paginator->items()),
            'summary'    => $summary,
            'vendor_sla' => $vendorSla,
            'vendors'    => $vendors,
            'meta'       => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/questions/{uuid}/answer
     * Admin answers a question directly (Platform product or Vendor fallback when vendor didn't respond).
     */
    public function answer(Request $request, string $uuid): JsonResponse
    {
        $question = ProductQuestion::where('uuid', $uuid)->first();
        if (!$question) {
            return $this->errorResponse('Question not found.', null, 404);
        }

        $validated = $request->validate([
            'answer' => 'required|string|min:2|max:2000',
        ]);

        $updated = $this->questionService->answerQuestion(
            $question,
            $request->user(),
            $validated['answer'],
            'admin'
        );

        return $this->successResponse(
            new ProductQuestionResource($updated),
            'Admin answer published successfully.'
        );
    }

    /**
     * PATCH /api/v1/admin/questions/{uuid}/visibility
     * Toggle public visibility / hide spam or off-topic questions.
     */
    public function toggleVisibility(Request $request, string $uuid): JsonResponse
    {
        $question = ProductQuestion::where('uuid', $uuid)->first();
        if (!$question) {
            return $this->errorResponse('Question not found.', null, 404);
        }

        $validated = $request->validate([
            'is_public' => 'required|boolean',
        ]);

        $isPublic = (bool) $validated['is_public'];
        $status = $isPublic
            ? ($question->answer ? 'answered' : 'pending')
            : 'hidden';

        $question->update([
            'is_public' => $isPublic,
            'status'    => $status,
        ]);

        $this->questionService->invalidateProductQaCache($question->product_id);

        return $this->successResponse(
            new ProductQuestionResource($question->fresh(['product', 'vendor', 'user', 'answeredBy'])),
            $isPublic ? 'Question restored to public storefront.' : 'Question hidden from public storefront.'
        );
    }

    /**
     * DELETE /api/v1/admin/questions/{uuid}
     * Soft-delete a question entry.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $question = ProductQuestion::where('uuid', $uuid)->first();
        if (!$question) {
            return $this->errorResponse('Question not found.', null, 404);
        }

        $productId = $question->product_id;
        $question->delete();
        $this->questionService->invalidateProductQaCache($productId);

        return $this->successResponse(null, 'Product question deleted.');
    }
}

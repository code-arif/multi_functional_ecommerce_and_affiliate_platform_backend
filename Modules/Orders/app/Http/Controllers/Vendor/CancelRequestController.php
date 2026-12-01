<?php

namespace Modules\Orders\Http\Controllers\Vendor;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Http\Resources\CancelRequestResource;
use Modules\Orders\Models\CancelRequest;
use Modules\Orders\Services\CancelRequestService;

class CancelRequestController
{
    use ApiResponse;

    public function __construct(private CancelRequestService $cancelRequestService) {}

    /**
     * GET /api/v1/vendor/cancel-requests
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $requests = CancelRequest::query()
            ->with(['order:id,uuid,order_number,status,total_amount,vendor_id', 'user:id,uuid,name,email'])
            ->whereHas('order', fn ($q) => $q->where('vendor_id', $vendor->id))
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->latest('id')
            ->paginate(min(50, max(5, (int) $request->query('per_page', 15))));

        return $this->paginatedResponse(CancelRequestResource::collection($requests), 'Shop cancellation requests fetched.');
    }

    /**
     * PATCH /api/v1/vendor/cancel-requests/{cancelRequest}
     */
    public function review(Request $request, CancelRequest $cancelRequest): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || $cancelRequest->order?->vendor_id !== $vendor->id) {
            return $this->errorResponse('Cancellation request not found for your shop.', null, 404);
        }

        $validated = $request->validate([
            'status'         => 'required|string|in:approved,rejected',
            'response'       => 'nullable|string|max:500',
            'admin_response' => 'nullable|string|max:500',
        ]);

        try {
            $updated = $this->cancelRequestService->review(
                $cancelRequest,
                $validated['status'],
                $validated['response'] ?? $validated['admin_response'] ?? null,
                $request->user(),
                'vendor'
            );

            return $this->successResponse(
                new CancelRequestResource($updated->load('order')),
                'Cancellation request reviewed.'
            );
        } catch (\DomainException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }
    }
}

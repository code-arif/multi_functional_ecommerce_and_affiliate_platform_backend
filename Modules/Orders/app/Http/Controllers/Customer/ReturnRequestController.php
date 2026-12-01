<?php

namespace Modules\Orders\Http\Controllers\Customer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Exceptions\InvalidOrderTransitionException;
use Modules\Orders\Http\Resources\ReturnRequestResource;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\ReturnRequest;
use Modules\Orders\Services\ReturnService;

class ReturnRequestController
{
    use ApiResponse;

    public function __construct(private ReturnService $returnService) {}

    public function index(Request $request): JsonResponse
    {
        $returns = $this->returnService->listForCustomer(
            $request->user()->id,
            $request->only(['status', 'per_page'])
        );

        return $this->paginatedResponse(ReturnRequestResource::collection($returns), 'Return requests fetched.');
    }

    public function store(Request $request, string $orderNumber): JsonResponse
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $order) {
            return $this->errorResponse('Order not found.', null, 404);
        }

        $validated = $request->validate([
            'reason_code'                  => 'required|string|max:80',
            'reason_details'               => 'nullable|string|max:2000',
            'resolution_type'              => 'nullable|string|in:refund,store_credit,replacement',
            'evidence_images'              => 'nullable|array|max:6',
            'evidence_images.*'            => 'string|max:500000',
            'items'                        => 'required|array|min:1',
            'items.*.order_item_uuid'      => 'required|uuid|exists:order_items,uuid',
            'items.*.quantity'             => 'required|integer|min:1',
            'items.*.condition_reported'   => 'nullable|string|max:60',
        ]);

        try {
            $rma = $this->returnService->submitReturnRequest($order, $request->user(), $validated);

            return $this->createdResponse(new ReturnRequestResource($rma), 'Return request submitted.');
        } catch (InvalidOrderTransitionException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }
    }

    public function show(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        if ((int) $returnRequest->user_id !== (int) $request->user()->id) {
            return $this->forbiddenResponse();
        }

        $returnRequest->load(['order', 'vendor', 'warehouse', 'items.orderItem', 'returnShipment']);

        return $this->successResponse(new ReturnRequestResource($returnRequest));
    }

    public function dispute(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:5|max:1000',
        ]);

        $updated = $this->returnService->disputeByCustomer($returnRequest, $request->user(), $validated['reason']);

        return $this->successResponse(new ReturnRequestResource($updated), 'Return request escalated to platform arbitration.');
    }
}

<?php

namespace Modules\Orders\Http\Controllers\Vendor;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Http\Resources\ReturnRequestResource;
use Modules\Orders\Models\ReturnRequest;
use Modules\Orders\Services\ReturnService;

class ReturnRequestController
{
    use ApiResponse;

    public function __construct(private ReturnService $returnService) {}

    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $returns = $this->returnService->listForVendor(
            $vendor->id,
            $request->only(['status', 'search', 'per_page'])
        );

        return $this->paginatedResponse(ReturnRequestResource::collection($returns), 'Shop return requests fetched.');
    }

    public function show(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || (int) $returnRequest->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse();
        }

        $returnRequest->load(['order', 'user', 'warehouse', 'items.orderItem', 'returnShipment']);

        return $this->successResponse(new ReturnRequestResource($returnRequest));
    }

    public function review(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || (int) $returnRequest->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'action'          => 'required|string|in:approve,reject',
            'note'            => 'nullable|string|max:1000',
            'warehouse_uuid'  => 'nullable|exists:warehouses,uuid',
            'courier_uuid'    => 'nullable|exists:couriers,uuid',
            'tracking_number' => 'nullable|string|max:100',
        ]);

        $updated = $this->returnService->vendorReview($returnRequest, $validated, $request->user());

        return $this->successResponse(new ReturnRequestResource($updated), 'Return request reviewed.');
    }

    public function submitQc(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || (int) $returnRequest->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'warehouse_uuid'             => 'nullable|exists:warehouses,uuid',
            'qc_result'                  => 'nullable|string|in:passed,failed',
            'qc_notes'                   => 'nullable|string|max:1000',
            'refund_amount'              => 'nullable|numeric|min:0',
            'auto_refund'                => 'boolean',
            'items'                      => 'nullable|array',
            'items.*.return_item_uuid'   => 'required|uuid|exists:return_items,uuid',
            'items.*.qc_outcome'         => 'required|string|in:restockable,damaged,missing',
            'items.*.restocked_quantity' => 'nullable|integer|min:0',
        ]);

        $updated = $this->returnService->submitWarehouseQc($returnRequest, $validated, $request->user());

        return $this->successResponse(new ReturnRequestResource($updated), 'Warehouse QC inspection recorded.');
    }
}

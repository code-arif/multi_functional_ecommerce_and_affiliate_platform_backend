<?php

namespace Modules\Orders\Http\Controllers\Admin;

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
        $returns = $this->returnService->listForAdmin(
            $request->only(['status', 'vendor_id', 'search', 'per_page'])
        );

        return $this->paginatedResponse(ReturnRequestResource::collection($returns), 'All return requests fetched.');
    }

    public function show(ReturnRequest $returnRequest): JsonResponse
    {
        $returnRequest->load(['order', 'vendor', 'user', 'warehouse', 'items.orderItem', 'returnShipment']);

        return $this->successResponse(new ReturnRequestResource($returnRequest));
    }

    public function arbitrate(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $validated = $request->validate([
            'decision'        => 'required|string|in:approve_return,force_refund,reject',
            'note'            => 'nullable|string|max:1000',
            'warehouse_uuid'  => 'nullable|exists:warehouses,uuid',
            'courier_uuid'    => 'nullable|exists:couriers,uuid',
            'tracking_number' => 'nullable|string|max:100',
        ]);

        $updated = $this->returnService->adminArbitrate($returnRequest, $validated, $request->user());

        return $this->successResponse(new ReturnRequestResource($updated), 'Return dispute arbitrated.');
    }

    public function submitQc(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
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

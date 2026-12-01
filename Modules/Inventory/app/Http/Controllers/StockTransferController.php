<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Traits\ApiResponse;
use Modules\Inventory\Models\StockTransfer;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

class StockTransferController
{
    use ApiResponse;

    public function __construct(private WarehouseStockService $stockService) {}

    /**
     * GET /api/v1/vendor/inventory/transfers
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $transfers = StockTransfer::query()
            ->with(['fromWarehouse:id,uuid,name,code', 'toWarehouse:id,uuid,name,code', 'items.product:id,uuid,name,sku', 'items.variant:id,uuid,name,sku'])
            ->where('vendor_id', $vendor->id)
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->latest('id')
            ->paginate(min(50, max(5, (int) $request->query('per_page', 15))));

        return $this->paginatedResponse($transfers);
    }

    /**
     * POST /api/v1/vendor/inventory/transfers
     */
    public function store(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $validated = $request->validate([
            'from_warehouse_uuid'     => 'required|exists:warehouses,uuid',
            'to_warehouse_uuid'       => 'required|exists:warehouses,uuid|different:from_warehouse_uuid',
            'notes'                   => 'nullable|string|max:500',
            'dispatch_immediately'    => 'boolean',
            'items'                   => 'required|array|min:1',
            'items.*.product_uuid'    => 'required|exists:products,uuid',
            'items.*.variant_uuid'    => 'nullable|exists:product_variants,uuid',
            'items.*.quantity'        => 'required|integer|min:1',
        ]);

        $fromWarehouse = Warehouse::where('uuid', $validated['from_warehouse_uuid'])->where('vendor_id', $vendor->id)->firstOrFail();
        $toWarehouse = Warehouse::where('uuid', $validated['to_warehouse_uuid'])->where('vendor_id', $vendor->id)->firstOrFail();

        $resolvedItems = [];
        foreach ($validated['items'] as $entry) {
            $product = Product::where('uuid', $entry['product_uuid'])->where('vendor_id', $vendor->id)->firstOrFail();
            $variantId = null;
            if (! empty($entry['variant_uuid'])) {
                $variant = ProductVariant::where('uuid', $entry['variant_uuid'])->where('product_id', $product->id)->firstOrFail();
                $variantId = $variant->id;
            }
            $resolvedItems[] = [
                'product_id' => $product->id,
                'variant_id' => $variantId,
                'quantity'   => (int) $entry['quantity'],
            ];
        }

        try {
            $transfer = $this->stockService->createTransfer(
                $fromWarehouse,
                $toWarehouse,
                $resolvedItems,
                $request->user(),
                $validated['notes'] ?? null,
                (bool) ($validated['dispatch_immediately'] ?? true)
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->createdResponse($transfer, 'Stock transfer created.');
    }

    /**
     * POST /api/v1/vendor/inventory/transfers/{transfer}/dispatch
     */
    public function dispatch(string $transfer, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        $record = StockTransfer::where('uuid', $transfer)->where('vendor_id', $vendor->id)->firstOrFail();

        try {
            $updated = $this->stockService->dispatchTransfer($record, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse($updated, 'Transfer dispatched.');
    }

    /**
     * POST /api/v1/vendor/inventory/transfers/{transfer}/receive
     */
    public function receive(string $transfer, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        $record = StockTransfer::where('uuid', $transfer)->where('vendor_id', $vendor->id)->firstOrFail();

        try {
            $updated = $this->stockService->receiveTransfer($record, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse($updated, 'Transfer received into destination warehouse.');
    }

    /**
     * POST /api/v1/vendor/inventory/transfers/{transfer}/cancel
     */
    public function cancel(string $transfer, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        $record = StockTransfer::where('uuid', $transfer)->where('vendor_id', $vendor->id)->firstOrFail();

        try {
            $updated = $this->stockService->cancelTransfer($record, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse($updated, 'Transfer cancelled.');
    }
}

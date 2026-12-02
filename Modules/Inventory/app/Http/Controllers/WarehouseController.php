<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Traits\ApiResponse;
use Modules\Inventory\Http\Requests\StoreWarehouseRequest;
use Modules\Inventory\Http\Requests\UpdateWarehouseRequest;
use Modules\Inventory\Http\Resources\WarehouseResource;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Inventory\Services\WarehouseAllocationService;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

class WarehouseController
{
    use ApiResponse;

    public function __construct(
        private WarehouseAllocationService $allocationService,
        private WarehouseStockService $stockService
    ) {}

    /**
     * GET /api/v1/vendor/warehouses
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        // Ensure vendor always has at least one primary warehouse
        $this->allocationService->ensureDefaultWarehouse($vendor->id);

        $warehouses = Warehouse::byVendor($vendor->id)
            ->withCount('stocks')
            ->withSum('stocks as total_on_hand', 'on_hand_quantity')
            ->withSum('stocks as total_reserved', 'reserved_quantity')
            ->when($request->search, function ($q, $s) {
                $q->where(function ($sub) use ($s) {
                    $sub->where('name', 'like', "%{$s}%")
                        ->orWhere('code', 'like', "%{$s}%")
                        ->orWhere('city', 'like', "%{$s}%");
                });
            })
            ->orderByDesc('is_default')
            ->orderBy('priority')
            ->orderBy('name')
            ->get();

        return $this->successResponse(WarehouseResource::collection($warehouses));
    }

    /**
     * POST /api/v1/vendor/warehouses
     */
    public function store(StoreWarehouseRequest $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        $data = $request->validated();
        $data['vendor_id'] = $vendor->id;
        $data['fulfillment_type'] = Warehouse::TYPE_VENDOR;
        $data['slug'] = Str::slug($data['name']) . '-' . $vendor->id . '-' . Str::lower(Str::random(4));
        $data['code'] = ($data['code'] ?? null) ?: ('WH-' . $vendor->id . '-' . str_pad((string) (Warehouse::byVendor($vendor->id)->count() + 1), 2, '0', STR_PAD_LEFT));

        if ($data['is_default'] ?? false) {
            Warehouse::byVendor($vendor->id)->update(['is_default' => false]);
        } elseif (Warehouse::byVendor($vendor->id)->count() === 0) {
            $data['is_default'] = true;
        }

        $warehouse = Warehouse::create($data);

        return $this->createdResponse(new WarehouseResource($warehouse), 'Warehouse created.');
    }

    /**
     * GET /api/v1/vendor/warehouses/{warehouse}
     */
    public function show(Warehouse $warehouse, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || $warehouse->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        $warehouse->loadCount('stocks')
            ->loadSum('stocks as total_on_hand', 'on_hand_quantity')
            ->loadSum('stocks as total_reserved', 'reserved_quantity');

        return $this->successResponse(new WarehouseResource($warehouse));
    }

    /**
     * PUT /api/v1/vendor/warehouses/{warehouse}
     */
    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || $warehouse->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        $data = $request->validated();
        unset($data['fulfillment_type']); // Vendor cannot turn warehouse into platform hub

        if (($data['is_default'] ?? false) && ! $warehouse->is_default) {
            Warehouse::byVendor($vendor->id)->update(['is_default' => false]);
        }

        $warehouse->update($data);

        return $this->successResponse(new WarehouseResource($warehouse->fresh()), 'Warehouse updated.');
    }

    /**
     * DELETE /api/v1/vendor/warehouses/{warehouse}
     */
    public function destroy(Warehouse $warehouse, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || $warehouse->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        if ($warehouse->is_default) {
            return $this->errorResponse('Cannot delete the default warehouse. Assign another default first.', null, 400);
        }

        if ($warehouse->stocks()->where('reserved_quantity', '>', 0)->exists()) {
            return $this->errorResponse('Cannot delete warehouse while orders hold reserved stock inside it.', null, 422);
        }

        $warehouse->delete();

        return $this->noContentResponse('Warehouse deleted.');
    }

    /**
     * GET /api/v1/vendor/warehouses/{warehouse}/stocks
     */
    public function stocks(Warehouse $warehouse, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || $warehouse->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        $perPage = min(50, max(5, (int) $request->query('per_page', 20)));

        $rows = WarehouseStock::query()
            ->with(['product:id,uuid,name,slug,sku,thumbnail,price,sale_price,status', 'variant:id,uuid,name,sku,attributes'])
            ->where('warehouse_id', $warehouse->id)
            ->when($request->search, function ($q, $s) {
                $q->where(function ($sub) use ($s) {
                    $sub->where('bin_location', 'like', "%{$s}%")
                        ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"));
                });
            })
            ->orderBy('on_hand_quantity')
            ->paginate($perPage);

        return $this->paginatedResponse($rows, 'Warehouse stock fetched.');
    }

    /**
     * POST /api/v1/vendor/warehouses/{warehouse}/stocks/adjust
     */
    public function adjustStock(Warehouse $warehouse, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor || $warehouse->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'product_uuid'        => 'required|exists:products,uuid',
            'variant_uuid'        => 'nullable|exists:product_variants,uuid',
            'quantity'            => 'required|integer|not_in:0',
            'bin_location'        => 'nullable|string|max:60',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'notes'               => 'nullable|string|max:500',
        ]);

        $product = Product::where('uuid', $validated['product_uuid'])
            ->where('vendor_id', $vendor->id)
            ->firstOrFail();

        $variant = ! empty($validated['variant_uuid'])
            ? ProductVariant::where('uuid', $validated['variant_uuid'])->where('product_id', $product->id)->firstOrFail()
            : null;

        try {
            $updated = $this->stockService->adjustStock(
                $warehouse,
                $product,
                $variant,
                (int) $validated['quantity'],
                'adjustment',
                $validated['notes'] ?? null,
                $request->user(),
                null,
                null,
                $validated['bin_location'] ?? null,
                $validated['low_stock_threshold'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse($updated->load(['product:id,uuid,name,sku', 'variant:id,uuid,name,sku']), 'Warehouse stock adjusted.');
    }
}

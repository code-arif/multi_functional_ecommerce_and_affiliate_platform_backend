<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Traits\ApiResponse;
use Modules\Inventory\Http\Resources\InventoryLogResource;
use Modules\Inventory\Models\InventoryLog;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Inventory\Services\InventoryService;
use Modules\Inventory\Services\WarehouseAllocationService;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\VendorProductPrice;

class VendorInventoryController
{
    use ApiResponse;

    public function __construct(
        private InventoryService $inventoryService,
        private WarehouseAllocationService $allocationService,
        private WarehouseStockService $stockService
    ) {}

    /**
     * GET /api/v1/vendor/inventory
     * List vendor catalog products with warehouse-level stock breakdown (on_hand / reserved / available).
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        $this->allocationService->ensureDefaultWarehouse($vendor->id);

        $warehouseFilter = null;
        if ($request->filled('warehouse_uuid')) {
            $warehouseFilter = Warehouse::where('uuid', $request->warehouse_uuid)
                ->where('vendor_id', $vendor->id)
                ->first();
        }

        $perPage = min(50, max(5, (int) $request->query('per_page', 20)));

        $query = Product::query()
            ->where('vendor_id', $vendor->id)
            ->with(['variants:id,uuid,product_id,name,sku,price,sale_price,stock_quantity,attributes'])
            ->when($request->search, function ($q, $s) {
                $q->where(function ($sub) use ($s) {
                    $sub->where('name', 'like', "%{$s}%")
                        ->orWhere('sku', 'like', "%{$s}%");
                });
            })
            ->when($request->stock_status === 'out_of_stock', fn ($q) => $q->where('stock_quantity', '<=', 0))
            ->when($request->stock_status === 'low_stock', fn ($q) => $q->where('stock_quantity', '>', 0)->whereColumn('stock_quantity', '<=', 'low_stock_threshold'))
            ->when($request->stock_status === 'in_stock', fn ($q) => $q->where('stock_quantity', '>', 0))
            ->when($warehouseFilter, function ($q) use ($warehouseFilter) {
                $q->whereIn('id', WarehouseStock::where('warehouse_id', $warehouseFilter->id)->pluck('product_id'));
            })
            ->orderByDesc('id');

        $products = $query->paginate($perPage);

        // Attach warehouse_stocks breakdown cleanly in a single batch query
        $productIds = $products->getCollection()->pluck('id')->all();
        $stockRows = WarehouseStock::query()
            ->with('warehouse:id,uuid,name,code,city,is_default,is_active')
            ->whereIn('product_id', $productIds)
            ->when($warehouseFilter, fn ($q) => $q->where('warehouse_id', $warehouseFilter->id))
            ->get()
            ->groupBy('product_id');

        $products->getCollection()->transform(function (Product $p) use ($stockRows, $warehouseFilter) {
            $rows = $stockRows->get($p->id, collect());
            $onHand = $rows->isNotEmpty() ? (int) $rows->sum('on_hand_quantity') : (int) $p->stock_quantity;
            $reserved = (int) $rows->sum('reserved_quantity');
            $available = $rows->isNotEmpty() ? max(0, $onHand - $reserved) : (int) $p->stock_quantity;

            return [
                'id'                   => $p->id,
                'uuid'                 => $p->uuid,
                'product_uuid'         => $p->uuid,
                'name'                 => $p->name,
                'sku'                  => $p->sku,
                'type'                 => $p->type,
                'price'                => (float) $p->current_price,
                'thumbnail'            => $p->thumbnail,
                'thumbnail_url'        => $p->thumbnail_url,
                'low_stock_threshold'  => (int) ($p->low_stock_threshold ?? 5),
                'stock_quantity'       => $available,
                'on_hand_quantity'     => $onHand,
                'reserved_quantity'    => $reserved,
                'available_quantity'   => $available,
                'stock_status'         => $available <= 0 ? 'out_of_stock' : ($available <= ($p->low_stock_threshold ?? 5) ? 'low_stock' : 'in_stock'),
                'filtered_warehouse'   => $warehouseFilter?->uuid,
                'variants'             => $p->variants,
                'warehouse_stocks'     => $rows->map(fn (WarehouseStock $r) => [
                    'uuid'               => $r->uuid,
                    'warehouse_uuid'     => $r->warehouse?->uuid,
                    'warehouse_name'     => $r->warehouse?->name,
                    'warehouse_code'     => $r->warehouse?->code,
                    'variant_id'         => $r->variant_id,
                    'on_hand_quantity'   => (int) $r->on_hand_quantity,
                    'reserved_quantity'  => (int) $r->reserved_quantity,
                    'available_quantity' => $r->available_quantity,
                    'bin_location'       => $r->bin_location,
                ])->values(),
            ];
        });

        return $this->paginatedResponse($products);
    }

    /**
     * GET /api/v1/vendor/inventory/summary
     */
    public function summary(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        $base = Product::where('vendor_id', $vendor->id);
        $totalProducts = (clone $base)->count();
        $outOfStock = (clone $base)->where('stock_quantity', '<=', 0)->count();
        $lowStock = (clone $base)->where('stock_quantity', '>', 0)->whereColumn('stock_quantity', '<=', 'low_stock_threshold')->count();
        $inStock = max(0, $totalProducts - $outOfStock);

        $whStats = WarehouseStock::where('vendor_id', $vendor->id)
            ->selectRaw('COALESCE(SUM(on_hand_quantity), 0) as on_hand, COALESCE(SUM(reserved_quantity), 0) as reserved')
            ->first();

        $totalOnHand = (int) ($whStats?->on_hand ?? 0);
        $totalReserved = (int) ($whStats?->reserved ?? 0);

        return $this->successResponse([
            'total_products'     => $totalProducts,
            'product_count'      => $totalProducts,
            'in_stock'           => $inStock,
            'in_stock_count'     => $inStock,
            'low_stock'          => $lowStock,
            'low_stock_count'    => $lowStock,
            'out_of_stock'       => $outOfStock,
            'out_of_stock_count' => $outOfStock,
            'total_on_hand'      => $totalOnHand,
            'total_reserved'     => $totalReserved,
            'total_available'    => max(0, $totalOnHand - $totalReserved),
            'warehouses_count'   => Warehouse::byVendor($vendor->id)->active()->count(),
        ]);
    }

    public function lowStock(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        return $this->successResponse($this->inventoryService->getLowStockProducts($vendor->id));
    }

    public function outOfStock(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        return $this->successResponse($this->inventoryService->getOutOfStockProducts($vendor->id));
    }

    /**
     * POST /api/v1/vendor/inventory/adjust
     * Supports product_uuid (+ optional variant_uuid, warehouse_uuid) and legacy vendor_product_uuid.
     */
    public function adjust(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        $validated = $request->validate([
            'warehouse_uuid'      => 'nullable|exists:warehouses,uuid',
            'product_uuid'        => 'required_without:vendor_product_uuid|exists:products,uuid',
            'variant_uuid'        => 'nullable|exists:product_variants,uuid',
            'vendor_product_uuid' => 'nullable|exists:vendor_product_prices,uuid',
            'quantity'            => 'required|integer|not_in:0',
            'bin_location'        => 'nullable|string|max:60',
            'notes'               => 'nullable|string|max:500',
        ]);

        $warehouse = ! empty($validated['warehouse_uuid'])
            ? Warehouse::where('uuid', $validated['warehouse_uuid'])->where('vendor_id', $vendor->id)->firstOrFail()
            : $this->allocationService->ensureDefaultWarehouse($vendor->id);

        if (! empty($validated['product_uuid'])) {
            $product = Product::where('uuid', $validated['product_uuid'])
                ->where('vendor_id', $vendor->id)
                ->firstOrFail();

            $variant = ! empty($validated['variant_uuid'])
                ? ProductVariant::where('uuid', $validated['variant_uuid'])->where('product_id', $product->id)->firstOrFail()
                : null;

            try {
                $stock = $this->stockService->adjustStock(
                    $warehouse,
                    $product,
                    $variant,
                    (int) $validated['quantity'],
                    'adjustment',
                    $validated['notes'] ?? null,
                    $request->user(),
                    null,
                    null,
                    $validated['bin_location'] ?? null
                );
            } catch (InvalidArgumentException $e) {
                return $this->errorResponse($e->getMessage(), null, 422);
            }

            return $this->successResponse($stock, 'Stock adjusted successfully.');
        }

        // Legacy VendorProductPrice support
        $vendorProduct = VendorProductPrice::where('uuid', $validated['vendor_product_uuid'])
            ->where('vendor_id', $vendor->id)
            ->firstOrFail();

        $this->inventoryService->adjustVendorProductStock(
            $vendorProduct,
            (int) $validated['quantity'],
            'adjustment',
            $validated['notes'] ?? null,
            $warehouse,
            $request->user()
        );

        return $this->successResponse($vendorProduct->fresh(), 'Stock adjusted successfully.');
    }

    /**
     * GET /api/v1/vendor/inventory/logs
     */
    public function logs(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->errorResponse('You are not a vendor.', null, 403);
        }

        $logs = InventoryLog::with(['product', 'variant', 'createdBy', 'warehouse'])
            ->where('vendor_id', $vendor->id)
            ->when($request->product_uuid, fn ($q, $uuid) => $q->where('product_id', Product::findByUuid($uuid)?->id))
            ->when($request->warehouse_uuid, fn ($q, $uuid) => $q->where('warehouse_id', Warehouse::where('uuid', $uuid)->value('id')))
            ->when($request->type, fn ($q, $t) => $q->where('type', $t))
            ->when($request->search, fn ($q, $s) => $q->whereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")))
            ->latest()
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse(InventoryLogResource::collection($logs));
    }
}

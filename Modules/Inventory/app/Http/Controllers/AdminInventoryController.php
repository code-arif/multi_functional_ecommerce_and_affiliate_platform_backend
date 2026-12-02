<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Core\Traits\ApiResponse;
use Modules\Inventory\Http\Requests\StoreWarehouseRequest;
use Modules\Inventory\Http\Requests\UpdateWarehouseRequest;
use Modules\Inventory\Http\Resources\WarehouseResource;
use Modules\Inventory\Models\StockTransfer;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Inventory\Services\InventoryService;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;

class AdminInventoryController
{
    use ApiResponse;

    public function __construct(private InventoryService $inventoryService) {}

    /**
     * GET /api/v1/admin/inventory/products
     */
    public function products(Request $request): JsonResponse
    {
        $products = Product::with(['category:id,name', 'brand:id,name'])
            ->when($request->status, fn ($q, $s) => $q->where('stock_status', $s))
            ->when($request->search, fn ($q, $s) =>
                $q->where(fn ($sub) => $sub->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")))
            ->orderBy('stock_quantity', 'asc')
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse($products);
    }

    /**
     * GET /api/v1/admin/inventory/warehouse-stocks
     */
    public function warehouseStocks(Request $request): JsonResponse
    {
        $query = WarehouseStock::query()
            ->with([
                'warehouse:id,uuid,name,code,city,fulfillment_type',
                'vendor:id,uuid,shop_name',
                'product:id,uuid,name,sku',
                'variant:id,uuid,name,sku',
            ])
            ->when($request->warehouse_uuid, fn ($q, $u) => $q->where('warehouse_id', Warehouse::where('uuid', $u)->value('id') ?? 0))
            ->when($request->vendor_uuid, fn ($q, $u) => $q->where('vendor_id', Vendor::findByUuid($u)?->id ?? 0))
            ->when($request->search, function ($q, $s) {
                $q->whereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"));
            })
            ->latest('id');

        return $this->paginatedResponse($query->paginate(min(50, max(5, (int) $request->query('per_page', 20)))));
    }

    /**
     * GET /api/v1/admin/inventory/transfers
     */
    public function transfers(Request $request): JsonResponse
    {
        $transfers = StockTransfer::query()
            ->with(['fromWarehouse:id,uuid,name,code', 'toWarehouse:id,uuid,name,code', 'vendor:id,uuid,shop_name'])
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->latest('id')
            ->paginate(min(50, max(5, (int) $request->query('per_page', 20))));

        return $this->paginatedResponse($transfers);
    }

    /**
     * GET /api/v1/admin/inventory/warehouses
     */
    public function warehouses(Request $request): JsonResponse
    {
        $query = Warehouse::query()
            ->with(['vendor:id,uuid,shop_name'])
            ->withCount('stocks')
            ->withSum('stocks as total_on_hand', 'on_hand_quantity')
            ->withSum('stocks as total_reserved', 'reserved_quantity')
            ->when($request->fulfillment_type, fn ($q, $t) => $q->where('fulfillment_type', $t))
            ->when($request->search, function ($q, $s) {
                $q->where(function ($sub) use ($s) {
                    $sub->where('name', 'like', "%{$s}%")
                        ->orWhere('code', 'like', "%{$s}%")
                        ->orWhere('city', 'like', "%{$s}%");
                });
            })
            ->orderByDesc('is_active')
            ->orderBy('priority')
            ->latest('id');

        $paginated = $query->paginate(min(50, max(5, (int) $request->query('per_page', 20))));

        return $this->paginatedResponse(WarehouseResource::collection($paginated));
    }

    /**
     * POST /api/v1/admin/inventory/warehouses
     * Create a platform hub / sortation center (or vendor warehouse override).
     */
    public function storeWarehouse(StoreWarehouseRequest $request): JsonResponse
    {
        $data = $request->validated();
        $vendor = $request->filled('vendor_uuid') ? Vendor::findByUuid($request->vendor_uuid) : null;
        $data['vendor_id'] = $vendor?->id;
        $data['fulfillment_type'] = $data['fulfillment_type'] ?? ($vendor ? Warehouse::TYPE_VENDOR : Warehouse::TYPE_PLATFORM_HUB);
        $data['slug'] = Str::slug($data['name']) . '-' . ($vendor?->id ?? 'hub') . '-' . Str::lower(Str::random(4));
        $data['code'] = ($data['code'] ?? null) ?: ('HUB-' . strtoupper(Str::random(5)));

        $warehouse = Warehouse::create($data);

        return $this->createdResponse(new WarehouseResource($warehouse), 'Warehouse / hub created.');
    }

    /**
     * PUT /api/v1/admin/inventory/warehouses/{warehouse}
     */
    public function updateWarehouse(UpdateWarehouseRequest $request, Warehouse $warehouse): JsonResponse
    {
        $warehouse->update($request->validated());

        return $this->successResponse(new WarehouseResource($warehouse->fresh(['vendor'])), 'Warehouse updated.');
    }

    /**
     * GET /api/v1/admin/inventory/logs
     */
    public function logs(Request $request): JsonResponse
    {
        $query = \Modules\Inventory\Models\InventoryLog::with([
            'product:id,uuid,name,slug,sku',
            'variant:id,uuid,name,sku',
            'vendor:id,uuid,shop_name',
            'warehouse:id,uuid,name,code',
            'createdBy:id,uuid,name',
        ]);

        if ($request->vendor_uuid) {
            $query->where('vendor_id', Vendor::findByUuid($request->vendor_uuid)?->id);
        }
        if ($request->type) {
            $query->where('type', $request->type);
        }
        if ($request->product_uuid) {
            $query->where('product_id', Product::findByUuid($request->product_uuid)?->id);
        }

        $logs = $query->latest()->paginate($request->per_page ?? 20);

        return $this->paginatedResponse($logs);
    }

    /**
     * GET /api/v1/admin/inventory/summary
     */
    public function summary(): JsonResponse
    {
        $totalProducts = Product::count();
        $inStock = Product::where('stock_status', 'in_stock')->count();
        $outOfStock = Product::where('stock_status', 'out_of_stock')->count();
        $backOrder = Product::where('stock_status', 'on_backorder')->count();

        $stockTotals = WarehouseStock::selectRaw('COALESCE(SUM(on_hand_quantity),0) as on_hand, COALESCE(SUM(reserved_quantity),0) as reserved')->first();
        $onHand = (int) ($stockTotals?->on_hand ?? 0);
        $reserved = (int) ($stockTotals?->reserved ?? 0);

        return $this->successResponse([
            'total_products'  => $totalProducts,
            'in_stock'        => $inStock,
            'out_of_stock'    => $outOfStock,
            'on_backorder'    => $backOrder,
            'warehouses'      => Warehouse::count(),
            'platform_hubs'   => Warehouse::platformHubs()->count(),
            'total_on_hand'   => $onHand,
            'total_reserved'  => $reserved,
            'total_available' => max(0, $onHand - $reserved),
        ]);
    }
}

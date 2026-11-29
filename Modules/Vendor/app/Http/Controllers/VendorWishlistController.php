<?php

namespace Modules\Vendor\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cart\Models\Wishlist;
use Modules\Core\Traits\ApiResponse;
use Modules\Product\Models\Product;
use Modules\Product\Models\VendorProductPrice;
use Modules\Product\Transformers\ProductListResource;

class VendorWishlistController
{
    use ApiResponse;

    /**
     * GET /api/v1/vendor/wishlist-products
     * List actual customers (first priority) who wishlisted the vendor's products,
     * along with each customer's wishlisted products and demand/stock insights.
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->errorResponse('Vendor profile not found.', null, 404);
        }

        $validated = $request->validate([
            'search'   => 'nullable|string|max:120',
            'status'   => 'nullable|in:active,inactive,draft,pending',
            'stock'    => 'nullable|in:all,in_stock,low_stock,out_of_stock',
            'sort'     => 'nullable|in:recently_wishlisted,most_wishlists,customer_name',
            'per_page' => 'nullable|integer|min:1|max:50',
            'page'     => 'nullable|integer|min:1',
        ]);

        $linkedProductIds = VendorProductPrice::where('vendor_id', $vendor->id)
            ->where('is_active', true)
            ->pluck('product_id');

        $vendorProductsBase = Product::query()
            ->where(function ($q) use ($vendor, $linkedProductIds) {
                $q->where('products.vendor_id', $vendor->id)
                    ->when($linkedProductIds->isNotEmpty(), fn($sq) => $sq->orWhereIn('products.id', $linkedProductIds));
            });

        $vendorProductIds = (clone $vendorProductsBase)->pluck('products.id');

        if ($vendorProductIds->isEmpty()) {
            return response()->json([
                'success'    => true,
                'message'    => 'Wishlisted products retrieved.',
                'summary'    => [
                    'unique_customers_count'    => 0,
                    'total_wishlists'           => 0,
                    'wishlisted_products_count' => 0,
                    'low_or_out_of_stock_count' => 0,
                ],
                'data'       => [],
                'pagination' => [
                    'total'        => 0,
                    'per_page'     => (int) ($validated['per_page'] ?? 20),
                    'current_page' => 1,
                    'last_page'    => 1,
                    'from'         => null,
                    'to'           => null,
                ],
            ]);
        }

        // Shop-level KPI summary scoped strictly to this vendor's products
        $productStats = (clone $vendorProductsBase)
            ->where('products.wishlist_count', '>', 0)
            ->selectRaw('COALESCE(SUM(wishlist_count), 0) as total_wishlists, COUNT(*) as wishlisted_products_count')
            ->first();

        $lowOrOutCount = (clone $vendorProductsBase)
            ->where('products.wishlist_count', '>', 0)
            ->where(function ($q) {
                $q->where('stock_status', 'out_of_stock')
                    ->orWhereColumn('total_stock', '<=', 'low_stock_threshold')
                    ->orWhere('total_stock', '<=', 0);
            })
            ->count();

        $uniqueCustomersCount = (int) (Wishlist::query()
            ->join('users', 'wishlists.user_id', '=', 'users.id')
            ->whereNull('users.deleted_at')
            ->whereIn('wishlists.product_id', $vendorProductIds)
            ->selectRaw('COUNT(DISTINCT wishlists.user_id) as cnt')
            ->value('cnt') ?? 0);

        // Filtered wishlist query joined with users & products (strictly scoped to vendor products)
        $filteredWishlists = Wishlist::query()
            ->join('users', 'wishlists.user_id', '=', 'users.id')
            ->join('products', 'wishlists.product_id', '=', 'products.id')
            ->whereNull('users.deleted_at')
            ->whereNull('products.deleted_at')
            ->whereIn('wishlists.product_id', $vendorProductIds)
            ->when($validated['search'] ?? null, function ($q, $term) {
                $term = trim((string) $term);
                if ($term === '') {
                    return;
                }
                $q->where(function ($sq) use ($term) {
                    $sq->where('users.name', 'like', "%{$term}%")
                        ->orWhere('users.email', 'like', "%{$term}%")
                        ->orWhere('users.phone', 'like', "%{$term}%")
                        ->orWhere('products.name', 'like', "%{$term}%")
                        ->orWhere('products.sku', 'like', "{$term}%");
                });
            })
            ->when($validated['status'] ?? null, fn($q, $status) => $q->where('products.status', $status))
            ->when($validated['stock'] ?? null, function ($q, $stockFilter) {
                if ($stockFilter === 'out_of_stock') {
                    $q->where(fn($sq) => $sq->where('products.stock_status', 'out_of_stock')
                        ->orWhere('products.total_stock', '<=', 0));
                } elseif ($stockFilter === 'low_stock') {
                    $q->where('products.total_stock', '>', 0)
                        ->whereColumn('products.total_stock', '<=', 'products.low_stock_threshold');
                } elseif ($stockFilter === 'in_stock') {
                    $q->where('products.stock_status', 'in_stock')
                        ->where('products.total_stock', '>', 0);
                }
            });

        // User-first pagination: group by user_id
        $groupedQuery = (clone $filteredWishlists)
            ->selectRaw('wishlists.user_id, COUNT(DISTINCT wishlists.product_id) as wishlisted_count, MAX(wishlists.created_at) as last_wishlisted_at')
            ->groupBy('wishlists.user_id');

        match ($validated['sort'] ?? 'recently_wishlisted') {
            'most_wishlists' => $groupedQuery->orderByDesc('wishlisted_count')->orderByDesc('last_wishlisted_at'),
            'customer_name'  => $groupedQuery->orderByRaw('MAX(users.name) ASC')->orderByDesc('last_wishlisted_at'),
            default          => $groupedQuery->orderByDesc('last_wishlisted_at')->orderByDesc('wishlisted_count'),
        };

        $perPage = (int) ($validated['per_page'] ?? 20);
        $userPaginator = $groupedQuery->paginate($perPage);

        $pageUserRows = $userPaginator->getCollection();
        $pageUserIds = $pageUserRows->pluck('user_id')->all();

        if (empty($pageUserIds)) {
            return response()->json([
                'success' => true,
                'message' => 'Wishlisted products retrieved.',
                'summary' => [
                    'unique_customers_count'    => $uniqueCustomersCount,
                    'total_wishlists'           => (int) ($productStats->total_wishlists ?? 0),
                    'wishlisted_products_count' => (int) ($productStats->wishlisted_products_count ?? 0),
                    'low_or_out_of_stock_count' => (int) $lowOrOutCount,
                ],
                'data'       => [],
                'pagination' => [
                    'total'        => $userPaginator->total(),
                    'per_page'     => $userPaginator->perPage(),
                    'current_page' => $userPaginator->currentPage(),
                    'last_page'    => $userPaginator->lastPage(),
                    'from'         => $userPaginator->firstItem(),
                    'to'           => $userPaginator->lastItem(),
                ],
            ]);
        }

        // Hydrate users and their vendor-scoped wishlisted products only for this page
        $usersById = User::whereIn('id', $pageUserIds)
            ->select(['id', 'uuid', 'name', 'email', 'phone', 'avatar'])
            ->get()
            ->keyBy('id');

        $entriesByUser = (clone $filteredWishlists)
            ->whereIn('wishlists.user_id', $pageUserIds)
            ->select('wishlists.*')
            ->with([
                'product' => fn($q) => $q->select(array_merge(Product::LIST_COLUMNS, ['low_stock_threshold']))
                    ->with([
                        'category:id,uuid,name,slug',
                        'brand:id,uuid,name,slug',
                        'vendor:id,uuid,shop_name,slug',
                        'primaryImage:id,product_id,image_path,is_primary',
                        'vendorProductPrices' => fn($vpq) => $vpq->where('vendor_id', $vendor->id),
                    ]),
            ])
            ->orderByDesc('wishlists.created_at')
            ->get()
            ->groupBy('user_id');

        $items = $pageUserRows->map(function ($row) use ($request, $vendor, $usersById, $entriesByUser) {
            $user = $usersById->get($row->user_id);
            $userEntries = $entriesByUser->get($row->user_id, collect());

            $products = $userEntries
                ->filter(fn($entry) => $entry->product !== null)
                ->map(function ($entry) use ($request, $vendor) {
                    $product = $entry->product;
                    $base = (new ProductListResource($product))->toArray($request);
                    $stockCount = (int) ($base['stock_quantity'] ?? 0);
                    $lowThreshold = (int) ($product->low_stock_threshold ?? 5);

                    return array_merge($base, [
                        'wishlisted_at' => $entry->created_at?->toIso8601String(),
                        'is_owner'      => $product->isOwnedByVendor($vendor->id),
                        'vendor_price'  => $product->vendorProductPrices->first()?->only([
                            'price', 'sale_price', 'stock_quantity', 'is_active',
                        ]),
                        'is_low_stock'  => $stockCount > 0 && $stockCount <= $lowThreshold,
                    ]);
                })
                ->values();

            return [
                'user' => [
                    'uuid'       => $user?->uuid,
                    'name'       => $user?->name ?? 'Customer',
                    'email'      => $user?->email,
                    'phone'      => $user?->phone,
                    'avatar_url' => $user?->avatar_url,
                ],
                'wishlisted_count'   => (int) $row->wishlisted_count,
                'last_wishlisted_at' => $row->last_wishlisted_at,
                'products'           => $products,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Wishlisted products retrieved.',
            'summary' => [
                'unique_customers_count'    => $uniqueCustomersCount,
                'total_wishlists'           => (int) ($productStats->total_wishlists ?? 0),
                'wishlisted_products_count' => (int) ($productStats->wishlisted_products_count ?? 0),
                'low_or_out_of_stock_count' => (int) $lowOrOutCount,
            ],
            'data'       => $items,
            'pagination' => [
                'total'        => $userPaginator->total(),
                'per_page'     => $userPaginator->perPage(),
                'current_page' => $userPaginator->currentPage(),
                'last_page'    => $userPaginator->lastPage(),
                'from'         => $userPaginator->firstItem(),
                'to'           => $userPaginator->lastItem(),
            ],
        ]);
    }
}

<?php

namespace Modules\Cart\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Wishlist;
use Modules\Cart\Services\WishlistService;
use Modules\Core\Traits\ApiResponse;
use Modules\Notifications\Services\NotificationDispatchService;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;

class AdminWishlistController extends Controller
{
    use ApiResponse;
    public function __construct(
        private readonly WishlistService $wishlistService,
        private readonly NotificationDispatchService $notificationDispatchService
    ) {}

    /**
     * Admin Wishlist Monitor: full visibility into which customer wishlisted which product & vendor.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $ownerType = $request->input('owner_type', 'all');
        $vendorUuid = $request->input('vendor_uuid');
        $userUuid = $request->input('user_uuid');
        $productUuid = $request->input('product_uuid');
        $stock = $request->input('stock', 'all');
        $sort = $request->input('sort', 'latest');

        $query = Wishlist::query()
            ->select('wishlists.*')
            ->join('users', 'wishlists.user_id', '=', 'users.id')
            ->join('products', 'wishlists.product_id', '=', 'products.id')
            ->leftJoin('vendors', 'products.vendor_id', '=', 'vendors.id')
            ->whereNull('users.deleted_at')
            ->whereNull('products.deleted_at')
            ->with([
                'user:id,uuid,name,email,phone,avatar,status',
                'product' => function ($q) {
                    $q->select([
                        'id',
                        'uuid',
                        'category_id',
                        'brand_id',
                        'vendor_id',
                        'name',
                        'slug',
                        'sku',
                        'type',
                        'price',
                        'sale_price',
                        'effective_price',
                        'min_price',
                        'max_price',
                        'stock_quantity',
                        'total_stock',
                        'low_stock_threshold',
                        'stock_status',
                        'thumbnail',
                        'wishlist_count',
                        'status',
                    ])->with([
                        'vendor:id,uuid,shop_name,slug,email,phone,status',
                        'category:id,name',
                        'brand:id,name',
                    ]);
                },
            ]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                    ->orWhere('users.email', 'like', "%{$search}%")
                    ->orWhere('users.phone', 'like', "%{$search}%")
                    ->orWhere('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('vendors.shop_name', 'like', "%{$search}%");
            });
        }

        if ($ownerType === 'vendor') {
            $query->whereNotNull('products.vendor_id');
        } elseif ($ownerType === 'platform') {
            $query->whereNull('products.vendor_id');
        }

        if (!empty($vendorUuid)) {
            $query->where('vendors.uuid', $vendorUuid);
        }

        if (!empty($userUuid)) {
            $query->where('users.uuid', $userUuid);
        }

        if (!empty($productUuid)) {
            $query->where('products.uuid', $productUuid);
        }

        if ($stock === 'in_stock') {
            $query->where(function ($q) {
                $q->where('products.total_stock', '>', 0)
                    ->orWhere('products.stock_quantity', '>', 0);
            });
        } elseif ($stock === 'out_of_stock') {
            $query->where('products.total_stock', '<=', 0)
                ->where('products.stock_quantity', '<=', 0);
        } elseif ($stock === 'low_stock') {
            $query->where(function ($q) {
                $q->whereBetween('products.total_stock', [1, 10])
                    ->orWhereBetween('products.stock_quantity', [1, 10]);
            });
        }

        match ($sort) {
            'oldest'     => $query->orderBy('wishlists.created_at'),
            'popular'    => $query->orderByDesc('products.wishlist_count')->orderByDesc('wishlists.created_at'),
            'price_desc' => $query->orderByDesc('products.effective_price')->orderByDesc('wishlists.created_at'),
            'price_asc'  => $query->orderBy('products.effective_price')->orderByDesc('wishlists.created_at'),
            default      => $query->orderByDesc('wishlists.created_at'),
        };

        $wishlists = $query->paginate($perPage);

        $baseActive = Wishlist::query()
            ->join('users', 'wishlists.user_id', '=', 'users.id')
            ->join('products', 'wishlists.product_id', '=', 'products.id')
            ->whereNull('users.deleted_at')
            ->whereNull('products.deleted_at');

        $summary = [
            'total_wishlists'           => (clone $baseActive)->count(),
            'unique_customers'          => (clone $baseActive)->distinct('wishlists.user_id')->count('wishlists.user_id'),
            'unique_products'           => (clone $baseActive)->distinct('wishlists.product_id')->count('wishlists.product_id'),
            'vendor_product_wishlists'  => (clone $baseActive)->whereNotNull('products.vendor_id')->count(),
            'platform_product_wishlists'=> (clone $baseActive)->whereNull('products.vendor_id')->count(),
        ];

        $vendorOptions = Vendor::query()
            ->select(['uuid', 'shop_name'])
            ->orderBy('shop_name')
            ->get();

        $rows = collect($wishlists->items())->map(function (Wishlist $item) {
            $product = $item->product;
            $vendor = $product?->vendor;
            $user = $item->user;

            return [
                'uuid'     => $item->uuid,
                'added_at' => $item->created_at?->toISOString(),
                'user'     => $user ? [
                    'uuid'       => $user->uuid,
                    'name'       => $user->name,
                    'email'      => $user->email,
                    'phone'      => $user->phone,
                    'avatar_url' => $user->avatar_url,
                    'status'     => $user->status,
                ] : null,
                'product'  => $product ? [
                    'uuid'           => $product->uuid,
                    'name'           => $product->name,
                    'slug'           => $product->slug,
                    'sku'            => $product->sku,
                    'thumbnail_url'  => $product->thumbnail_url,
                    'price'          => (float) $product->price,
                    'sale_price'     => $product->sale_price !== null ? (float) $product->sale_price : null,
                    'current_price'  => (float) $product->current_price,
                    'stock_quantity' => (int) ($product->total_stock ?: $product->stock_quantity),
                    'stock_status'   => $product->stock_status,
                    'is_in_stock'    => (bool) $product->is_in_stock,
                    'is_low_stock'   => (bool) $product->is_low_stock,
                    'wishlist_count' => (int) $product->wishlist_count,
                    'status'         => $product->status,
                    'owner_type'     => $product->isPlatformProduct() ? 'platform' : 'vendor',
                    'category_name'  => $product->category?->name,
                    'brand_name'     => $product->brand?->name,
                ] : null,
                'vendor'   => $vendor ? [
                    'uuid'      => $vendor->uuid,
                    'shop_name' => $vendor->shop_name,
                    'slug'      => $vendor->slug,
                    'email'     => $vendor->email,
                    'phone'     => $vendor->phone,
                    'status'    => $vendor->status,
                ] : null,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Admin wishlists fetched successfully.',
            'data'    => $rows,
            'summary' => $summary,
            'vendors' => $vendorOptions,
            'meta'    => [
                'current_page' => $wishlists->currentPage(),
                'last_page'    => $wishlists->lastPage(),
                'per_page'     => $wishlists->perPage(),
                'total'        => $wishlists->total(),
            ],
        ]);
    }

    /**
     * Send an in-app and/or email notification to the customer who owns this wishlist entry.
     */
    public function notifyCustomer(Request $request, string $uuid): JsonResponse
    {
        $wishlist = Wishlist::with(['user', 'product.vendor'])
            ->where('uuid', $uuid)
            ->first();

        if (!$wishlist || !$wishlist->user) {
            return $this->errorResponse('Wishlist entry or customer not found.', null, 404);
        }

        $validated = $request->validate([
            'channel'    => 'required|in:in_app,email,both',
            'title'      => 'required|string|max:160',
            'message'    => 'required|string|max:2000',
            'type'       => 'nullable|string|in:wishlist,promotion,stock,system',
            'action_url' => 'nullable|string|max:255',
        ]);

        $product = $wishlist->product;

        $log = $this->notificationDispatchService->sendToCustomer(
            recipient: $wishlist->user,
            payload: [
                'channel'    => $validated['channel'],
                'title'      => $validated['title'],
                'message'    => $validated['message'],
                'type'       => $validated['type'] ?? 'wishlist',
                'action_url' => $validated['action_url'] ?? ($product ? "/products/{$product->slug}" : null),
                'meta'       => [
                    'wishlist_uuid' => $wishlist->uuid,
                    'vendor_uuid'   => $product?->vendor?->uuid,
                    'vendor_name'   => $product?->vendor?->shop_name,
                    'owner_type'    => $product?->isPlatformProduct() ? 'platform' : 'vendor',
                ],
            ],
            sender: $request->user(),
            product: $product,
            context: 'wishlist_outreach'
        );

        return $this->successResponse([
            'uuid'        => $log->uuid,
            'channel'     => $log->channel,
            'status'      => $log->status,
            'in_app_sent' => $log->in_app_sent,
            'email_sent'  => $log->email_sent,
            'sent_at'     => $log->sent_at?->toISOString(),
        ], 'Customer notification sent successfully.', 201);
    }

    /**
     * Remove a wishlist entry from Admin Wishlist Monitor and resync product wishlist count.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $wishlist = Wishlist::where('uuid', $uuid)->first();

        if (!$wishlist) {
            return $this->errorResponse('Wishlist entry not found.', null, 404);
        }

        $userId = $wishlist->user_id;
        $productId = $wishlist->product_id;

        DB::transaction(function () use ($wishlist, $productId) {
            $deleted = $wishlist->delete();
            if ($deleted && $productId) {
                Product::where('id', $productId)
                    ->where('wishlist_count', '>', 0)
                    ->decrement('wishlist_count');
            }
        });

        $this->wishlistService->invalidateUserCache($userId);

        return $this->successResponse(null, 'Wishlist entry removed.');
    }
}

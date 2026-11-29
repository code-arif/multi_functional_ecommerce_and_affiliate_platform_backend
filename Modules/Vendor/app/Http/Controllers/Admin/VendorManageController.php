<?php

namespace Modules\Vendor\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorDocument;
use Modules\Vendor\Models\VendorFollower;
use Modules\Vendor\Http\Requests\UpdateVendorStatusRequest;
use Modules\Vendor\Transformers\AdminVendorDocumentResource;
use Modules\Vendor\Transformers\AdminVendorListResource;
use Modules\Vendor\Transformers\VendorResource;
use Modules\Vendor\Transformers\VendorListResource;
use Modules\Vendor\Transformers\VendorDocumentResource;
use Modules\Vendor\Http\Requests\Admin\StoreVendorRequest;
use Modules\Vendor\Services\VendorManageService;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Models\Order;
use Modules\Product\Models\Product;
use Modules\Product\Models\VendorProductPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VendorManageController extends Controller
{
    use ApiResponse;

    public function __construct(
        private VendorManageService $vendorManageService
    ) {}

    /**
     * GET /api/v1/admin/vendors/stats
     * Summary counts for admin vendors dashboard & sidebar badges
     */
    public function stats(): JsonResponse
    {
        $counts = Vendor::selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) as suspended,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected
            ")
            ->first();

        $pendingDocs = VendorDocument::where('status', 'pending')->count();
        $trashedCount = Vendor::onlyTrashed()->count();

        return $this->successResponse([
            'total'             => (int) ($counts->total ?? 0),
            'active'            => (int) ($counts->active ?? 0),
            'pending'           => (int) ($counts->pending ?? 0),
            'suspended'         => (int) ($counts->suspended ?? 0),
            'rejected'          => (int) ($counts->rejected ?? 0),
            'pending_documents' => $pendingDocs,
            'trashed'           => $trashedCount,
        ]);
    }

    /**
     * GET /api/v1/admin/vendors
     * List all vendors for admin (lightweight table payload)
     */
    public function index(Request $request): JsonResponse
    {
        $vendors = Vendor::query()
            ->select([
                'id',
                'uuid',
                'user_id',
                'shop_name',
                'email',
                'phone',
                'logo',
                'status',
                'total_earned',
                'followers_count',
                'created_at',
            ])
            ->with(['user:id,name'])
            ->withCount([
                'vendorProductPrices as products_count',
                'orders',
            ])
            ->withSum('orders', 'total_amount')
            ->when($request->status, fn($q, $s) => $q->where('status', $s))
            ->when($request->search, fn($q, $s) => $q->where(function ($sq) use ($s) {
                $sq->where('shop_name', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%")
                    ->orWhereHas('user', fn($uq) => $uq->where('name', 'like', "%{$s}%"));
            }))
            ->when($request->date_from, fn($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($request->date_to, fn($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->when(
                $request->sort === 'oldest',
                fn($q) => $q->oldest(),
                fn($q) => $request->sort === 'name'
                    ? $q->orderBy('shop_name')
                    : ($request->sort === 'followers'
                        ? $q->orderByDesc('followers_count')->latest()
                        : $q->latest())
            )
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse(AdminVendorListResource::collection($vendors));
    }

    /**
     * POST /api/v1/admin/vendors
     * Create a vendor (user account + pending vendor record), then email credentials
     */
    public function store(StoreVendorRequest $request): JsonResponse
    {
        $vendor = $this->vendorManageService->create($request->validated());

        return $this->createdResponse(
            new VendorResource($vendor->load('user')),
            'Vendor created. A welcome email has been sent to the vendor.'
        );
    }

    /**
     * GET /api/v1/admin/vendors/{uuid}
     * Show vendor details with all relations
     */
    public function show(string $uuid): JsonResponse
    {
        $vendor = Vendor::with(['user', 'profile', 'addresses', 'bankAccounts', 'documents', 'staff.user'])
            ->withCount(['orders as total_orders'])
            ->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))
            ->firstOrFail();

        $storeProductsQuery = $this->buildVendorProductsQuery($vendor);
        $totalProductsCount = (clone $storeProductsQuery)->count();

        $storeProducts = (clone $storeProductsQuery)
            ->select(Product::LIST_COLUMNS)
            ->with([
                'primaryImage:id,product_id,image_path,is_primary',
                'category:id,name',
                'brand:id,name',
            ])
            ->orderByDesc('total_sold')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $vendor->setAttribute('products_count', $totalProductsCount);
        $vendor->setAttribute('store_products', $storeProducts);

        return $this->successResponse(new VendorResource($vendor));
    }

    /**
     * GET /api/v1/admin/vendors/{uuid}/products
     * Paginated, searchable & filterable store products for a vendor (scales cleanly for 100+ / 10k+ items).
     */
    public function products(Request $request, string $uuid): JsonResponse
    {
        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))
            ->firstOrFail();

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status');
        $stock = $request->input('stock');
        $sort = $request->input('sort', 'popular');

        $query = $this->buildVendorProductsQuery($vendor)
            ->select(Product::LIST_COLUMNS)
            ->with([
                'primaryImage:id,product_id,image_path,is_primary',
                'category:id,name',
                'brand:id,name',
            ]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        if (in_array($status, ['active', 'inactive', 'pending', 'draft'], true)) {
            $query->where('status', $status);
        }

        if ($stock === 'in_stock') {
            $query->where(fn($q) => $q->where('total_stock', '>', 0)->orWhere('stock_quantity', '>', 0));
        } elseif ($stock === 'out_of_stock') {
            $query->where('total_stock', '<=', 0)->where('stock_quantity', '<=', 0);
        }

        match ($sort) {
            'latest'     => $query->orderByDesc('created_at')->orderByDesc('id'),
            'oldest'     => $query->orderBy('created_at')->orderBy('id'),
            'name'       => $query->orderBy('name')->orderByDesc('id'),
            'price_desc' => $query->orderByDesc('effective_price')->orderByDesc('id'),
            'price_asc'  => $query->orderBy('effective_price')->orderBy('id'),
            default      => $query->orderByDesc('total_sold')->orderByDesc('created_at'),
        };

        $paginator = $query->paginate($perPage);
        $paginator->through(function (Product $product) {
            $isVariable = $product->type === 'variable';
            $stockQty = $isVariable
                ? (int) ($product->total_stock ?: $product->total_variant_stock)
                : (int) $product->stock_quantity;

            return [
                'id'             => $product->id,
                'uuid'           => $product->uuid,
                'name'           => $product->name,
                'slug'           => $product->slug,
                'sku'            => $product->sku,
                'type'           => $product->type,
                'status'         => $product->status,
                'thumbnail'      => $product->thumbnail_url,
                'thumbnail_url'  => $product->thumbnail_url,
                'price'          => $isVariable ? (float) ($product->min_variant_price ?? 0) : (float) $product->current_price,
                'current_price'  => $isVariable ? (float) ($product->min_variant_price ?? 0) : (float) $product->current_price,
                'price_range'    => $isVariable ? [
                    'min' => $product->min_variant_price,
                    'max' => $product->max_variant_price,
                ] : null,
                'stock'          => $stockQty,
                'stock_quantity' => $stockQty,
                'is_in_stock'    => $stockQty > 0,
                'total_sold'     => (int) ($product->total_sold ?? 0),
                'category_name'  => $product->relationLoaded('category') ? $product->category?->name : null,
                'brand_name'     => $product->relationLoaded('brand') ? $product->brand?->name : null,
            ];
        });

        return $this->paginatedResponse($paginator, 'Vendor store products retrieved.');
    }

    /**
     * GET /api/v1/admin/vendors/{uuid}/followers
     * Paginated & searchable followers list for a single vendor store.
     */
    public function followers(Request $request, string $uuid): JsonResponse
    {
        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))
            ->firstOrFail();

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $sort = $request->input('sort', 'newest');

        $query = VendorFollower::query()
            ->select('vendor_followers.*')
            ->join('users', 'vendor_followers.user_id', '=', 'users.id')
            ->whereNull('users.deleted_at')
            ->where('vendor_followers.vendor_id', $vendor->id);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                    ->orWhere('users.email', 'like', "%{$search}%")
                    ->orWhere('users.phone', 'like', "%{$search}%");
            });
        }

        match ($sort) {
            'oldest' => $query->orderBy('vendor_followers.created_at'),
            'name'   => $query->orderBy('users.name')->orderByDesc('vendor_followers.created_at'),
            default  => $query->orderByDesc('vendor_followers.created_at'),
        };

        $followers = $query->with('user:id,uuid,name,email,phone,avatar,status')->paginate($perPage);

        $userIds = collect($followers->items())->pluck('user_id')->unique()->values();
        $orderCounts = $userIds->isEmpty()
            ? collect()
            : Order::where('vendor_id', $vendor->id)
                ->whereIn('user_id', $userIds)
                ->selectRaw('user_id, COUNT(*) as orders_count')
                ->groupBy('user_id')
                ->pluck('orders_count', 'user_id');

        $followers->through(function (VendorFollower $entry) use ($orderCounts) {
            $customer = $entry->user;
            return [
                'uuid'                => $entry->uuid,
                'followed_at'         => $entry->created_at?->toIso8601String(),
                'notify_new_products' => (bool) $entry->notify_new_products,
                'orders_count'        => (int) ($orderCounts[$entry->user_id] ?? 0),
                'customer'            => $customer ? [
                    'uuid'       => $customer->uuid,
                    'name'       => $customer->name,
                    'email'      => $customer->email,
                    'phone'      => $customer->phone,
                    'avatar_url' => $customer->avatar_url,
                    'status'     => $customer->status,
                ] : null,
            ];
        });

        return $this->paginatedResponse($followers, 'Vendor followers retrieved.');
    }

    private function buildVendorProductsQuery(Vendor $vendor)
    {
        $linkedProductIds = VendorProductPrice::where('vendor_id', $vendor->id)->pluck('product_id');

        return Product::query()
            ->where(function ($q) use ($vendor, $linkedProductIds) {
                $q->where('vendor_id', $vendor->id)
                    ->when($linkedProductIds->isNotEmpty(), fn($sq) => $sq->orWhereIn('id', $linkedProductIds));
            });
    }

    /**
     * POST /api/v1/admin/vendors/{uuid}/approve
     * Approve vendor application
     */
    public function approve(string $uuid, Request $request): JsonResponse
    {
        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->first();

        if(!$vendor){
            return $this->notFoundResponse('Vendor not found.');
        }

        $vendor = $this->vendorManageService->approve($vendor, $request->user());
        return $this->successResponse(
            new VendorResource($vendor->load('profile')),
            'Vendor approved successfully!'
        );
    }

    /**
     * POST /api/v1/admin/vendors/{uuid}/reject
     * Reject vendor application
     */
    public function reject(string $uuid, UpdateVendorStatusRequest $request): JsonResponse
    {
        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->first();

        if(!$vendor){
            return $this->notFoundResponse('Vendor not found.');
        }

        $vendor = $this->vendorManageService->reject($vendor, $request->validated('reason'));
        return $this->successResponse(
            new VendorResource($vendor),
            'Vendor rejected successfully!'
        );
    }

    /**
     * POST /api/v1/admin/vendors/{uuid}/suspend
     * Suspend an active vendor
     */
    public function suspend(string $uuid, UpdateVendorStatusRequest $request): JsonResponse
    {
        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->first();

        if(!$vendor){
            return $this->notFoundResponse('Vendor not found.');
        }

        $vendor = $this->vendorManageService->suspend($vendor, $request->validated('reason'));
        return $this->successResponse(
            new VendorResource($vendor),
            'Vendor suspended successfully!'
        );
    }

    /**
     * GET /api/v1/admin/vendors/pending
     * Quick access to pending vendors (paginated)
     */
    public function pending(Request $request): JsonResponse
    {
        $vendors = Vendor::query()
            ->select([
                'id',
                'uuid',
                'user_id',
                'shop_name',
                'email',
                'phone',
                'logo',
                'status',
                'total_earned',
                'followers_count',
                'created_at',
            ])
            ->with(['user:id,name'])
            ->withCount([
                'vendorProductPrices as products_count',
                'orders',
            ])
            ->withSum('orders', 'total_amount')
            ->pending()
            ->when($request->search, fn($q, $s) => $q->where(function ($sq) use ($s) {
                $sq->where('shop_name', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%")
                    ->orWhereHas('user', fn($uq) => $uq->where('name', 'like', "%{$s}%"));
            }))
            ->latest()
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse(AdminVendorListResource::collection($vendors));
    }

    /**
     * GET /api/v1/admin/vendors/documents
     * Centralized KYC document verification queue across all vendors
     */
    public function documents(Request $request): JsonResponse
    {
        $docs = VendorDocument::query()
            ->with(['vendor:id,uuid,shop_name,email,status'])
            ->when($request->status, fn($q, $s) => $q->where('status', $s))
            ->when($request->type, fn($q, $t) => $q->where('type', $t))
            ->when($request->search, function ($q, $search) {
                $search = trim((string) $search);
                $q->where(function ($inner) use ($search) {
                    $inner->where('document_number', 'like', "%{$search}%")
                        ->orWhereHas('vendor', fn($vq) => $vq->where('shop_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"));
                });
            })
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 WHEN status = 'rejected' THEN 1 ELSE 2 END")
            ->latest()
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse(AdminVendorDocumentResource::collection($docs));
    }

    /**
     * PUT /api/v1/admin/vendors/{uuid}/commission
     * Update vendor commission rate & type
     */
    public function updateCommission(string $uuid, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'commission_rate' => 'required|numeric|min:0|max:100',
            'commission_type' => 'required|in:percentage,fixed',
        ]);

        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->first();
        if (!$vendor) {
            return $this->notFoundResponse('Vendor not found.');
        }

        $vendor->update($validated);

        return $this->successResponse(
            new VendorResource($vendor->fresh()),
            'Vendor commission updated successfully.'
        );
    }

    /**
     * DELETE /api/v1/admin/vendors/{uuid}
     * Soft-delete a vendor
     */
    public function destroy(string $uuid): JsonResponse
    {
        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->first();
        if (!$vendor) {
            return $this->notFoundResponse('Vendor not found.');
        }

        $vendor->delete();

        return $this->noContentResponse('Vendor moved to trash successfully.');
    }

    /**
     * GET /api/v1/admin/vendors/trashed
     * List soft-deleted vendors
     */
    public function trashed(Request $request): JsonResponse
    {
        $vendors = Vendor::onlyTrashed()
            ->select([
                'id',
                'uuid',
                'user_id',
                'shop_name',
                'email',
                'phone',
                'logo',
                'status',
                'total_earned',
                'created_at',
                'deleted_at',
            ])
            ->with(['user:id,name'])
            ->withCount([
                'vendorProductPrices as products_count',
                'orders',
            ])
            ->withSum('orders', 'total_amount')
            ->when($request->search, function ($q, $search) {
                $search = trim((string) $search);
                $q->where(function ($inner) use ($search) {
                    $inner->where('shop_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhereHas('user', fn($uq) => $uq->where('name', 'like', "%{$search}%"));
                });
            })
            ->latest('deleted_at')
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse(AdminVendorListResource::collection($vendors));
    }

    /**
     * POST /api/v1/admin/vendors/{uuid}/restore
     * Restore a soft-deleted vendor
     */
    public function restore(string $uuid): JsonResponse
    {
        $vendor = Vendor::onlyTrashed()
            ->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))
            ->first();

        if (!$vendor) {
            return $this->notFoundResponse('Deleted vendor not found.');
        }

        $vendor->restore();

        return $this->successResponse(
            new VendorResource($vendor->fresh()),
            'Vendor restored successfully.'
        );
    }

    /**
     * DELETE /api/v1/admin/vendors/{uuid}/force
     * Permanently delete a soft-deleted vendor
     */
    public function forceDelete(string $uuid): JsonResponse
    {
        $vendor = Vendor::onlyTrashed()
            ->where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))
            ->first();

        if (!$vendor) {
            return $this->notFoundResponse('Deleted vendor not found.');
        }

        $vendor->forceDelete();

        return $this->noContentResponse('Vendor permanently deleted.');
    }

    /**
     * POST /api/v1/admin/vendors/{uuid}/pending
     * Transition vendor status back to pending
     */
    public function makePending(string $uuid): JsonResponse
    {
        $vendor = Vendor::where(fn($q) => $q->where('uuid', $uuid)->orWhere('id', $uuid))->first();

        if(!$vendor){
            return $this->notFoundResponse('Vendor not found.');
        }

        $vendor->update([
            'status' => 'pending',
            'approved_at' => null,
            'approved_by' => null,
        ]);

        return $this->successResponse(
            new VendorResource($vendor),
            'Vendor status updated to pending successfully!'
        );
    }

    /**
     * POST /api/v1/admin/vendors/documents/{document}/verify
     * Verify a vendor document
     */
    public function verifyDocument($document): JsonResponse
    {
        $doc = $document instanceof VendorDocument
            ? $document
            : VendorDocument::where(fn($q) => $q->where('uuid', $document)->orWhere('id', $document))->firstOrFail();

        $doc = $this->vendorManageService->verifyDocument($doc, request()->user());

        return $this->successResponse(
            new VendorDocumentResource($doc),
            'Document verified successfully.'
        );
    }

    /**
     * POST /api/v1/admin/vendors/documents/{document}/reject
     * Reject a vendor document
     */
    public function rejectDocument($document, UpdateVendorStatusRequest $request): JsonResponse
    {
        $doc = $document instanceof VendorDocument
            ? $document
            : VendorDocument::where(fn($q) => $q->where('uuid', $document)->orWhere('id', $document))->firstOrFail();

        $doc = $this->vendorManageService->rejectDocument($doc, $request->validated('reason'));

        return $this->successResponse(
            new VendorDocumentResource($doc),
            'Document rejected.'
        );
    }
}

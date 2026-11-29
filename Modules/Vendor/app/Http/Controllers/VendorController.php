<?php

namespace Modules\Vendor\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Vendor\Http\Requests\ApplyVendorRequest;
use Modules\Vendor\Http\Requests\UpdateVendorRequest;
use Modules\Vendor\Http\Requests\UploadDocumentRequest;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorDocument;
use Modules\Vendor\Models\VendorFollower;
use Modules\Vendor\Services\VendorService;
use Modules\Catalog\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\VendorProductPrice;
use Modules\Vendor\Transformers\PublicVendorDetailResource;
use Modules\Vendor\Transformers\PublicVendorResource;
use Modules\Vendor\Transformers\VendorDocumentResource;
use Modules\Vendor\Transformers\VendorResource;

class VendorController
{
    use ApiResponse;

    public function __construct(
        private VendorService $vendorService
    ) {}

    /**
     * POST /api/v1/vendor/apply
     * Existing authenticated customer applies to become a vendor.
     */
    public function apply(ApplyVendorRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->vendor()->exists()) {
            return $this->errorResponse('You already have a registered shop or pending vendor application.', null, 400);
        }

        $vendor = $this->vendorService->apply($user, $request->validated());

        return $this->createdResponse(
            new VendorResource($vendor),
            'Seller application submitted successfully. Your shop is pending approval.'
        );
    }

    /**
     * GET /api/v1/vendor/profile
     * Get authenticated vendor's profile.
     */
    public function profile(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor?->load(['profile', 'addresses', 'bankAccounts', 'documents']);

        if (!$vendor) {
            return $this->notFoundResponse('Vendor profile not found.');
        }

        return $this->successResponse(new VendorResource($vendor));
    }

    /**
     * PUT /api/v1/vendor/profile
     * Update vendor shop profile.
     */
    public function updateProfile(UpdateVendorRequest $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor) {
            return $this->notFoundResponse('Vendor profile not found.');
        }

        $updatedVendor = $this->vendorService->updateProfile(
            $vendor,
            $request->validated(),
            $request->file('logo'),
            $request->file('banner')
        );

        return $this->successResponse(
            new VendorResource($updatedVendor),
            'Profile updated successfully.'
        );
    }

    /**
     * POST /api/v1/vendor/documents
     * Upload KYC documents for verification.
     */
    public function uploadDocument(UploadDocumentRequest $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor) {
            return $this->notFoundResponse('Vendor profile not found.');
        }

        $document = $this->vendorService->uploadDocument(
            $vendor,
            $request->validated(),
            $request->file('document')
        );

        return $this->createdResponse(
            new VendorDocumentResource($document),
            'Document uploaded successfully for verification.'
        );
    }

    /**
     * GET /api/v1/vendor/documents
     * List vendor's uploaded KYC documents.
     */
    public function documents(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor) {
            return $this->notFoundResponse('Vendor profile not found.');
        }

        $docs = $vendor->documents()->latest()->get();

        return $this->successResponse(
            VendorDocumentResource::collection($docs)
        );
    }

    /**
     * DELETE /api/v1/vendor/documents/{document}
     * Delete a pending or rejected KYC document.
     */
    public function destroyDocument(Request $request, VendorDocument $document): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor || $document->vendor_id !== $vendor->id) {
            return $this->notFoundResponse('Document not found.');
        }

        if ($document->status === 'verified') {
            return $this->errorResponse('Verified documents cannot be deleted.', null, 422);
        }

        $this->vendorService->deleteDocument($document);

        return $this->successResponse(null, 'Document deleted successfully.');
    }

    /**
     * GET /api/v1/vendors
     * Public vendor listing (active shops).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search'   => 'nullable|string|max:120',
            'featured' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:48',
        ]);

        $vendors = Vendor::active()
            ->with(['profile', 'addresses', 'documents' => fn($q) => $q->where('status', 'verified')])
            ->withCount(['products' => fn($q) => $q->active()])
            ->when($validated['search'] ?? null, function ($q, $term) {
                $term = trim((string) $term);
                $q->where(fn($sq) => $sq->where('shop_name', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%"));
            })
            ->when(!empty($validated['featured']), fn($q) => $q->whereHas('profile', fn($pq) => $pq->where('is_featured', true)))
            ->orderByDesc('products_count')
            ->orderBy('shop_name')
            ->paginate((int) ($validated['per_page'] ?? 20));

        if ($authUser = auth('sanctum')->user()) {
            $vendorIds = collect($vendors->items())->pluck('id')->all();
            $followedIds = empty($vendorIds)
                ? []
                : VendorFollower::where('user_id', $authUser->id)
                    ->whereIn('vendor_id', $vendorIds)
                    ->pluck('vendor_id')
                    ->flip()
                    ->all();

            foreach ($vendors->items() as $vendorItem) {
                $vendorItem->setAttribute('is_following_by_viewer', isset($followedIds[$vendorItem->id]));
            }
        }

        return $this->paginatedResponse(PublicVendorResource::collection($vendors));
    }

    /**
     * GET /api/v1/vendors/{slug}
     * Public vendor shop details & filtered catalog by slug.
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $validated = $request->validate([
            'category'  => 'nullable|string|max:120',
            'min_price' => 'nullable|numeric|min:0',
            'max_price' => $request->filled('min_price')
                ? 'nullable|numeric|min:0|gte:min_price'
                : 'nullable|numeric|min:0',
            'rating'    => 'nullable|numeric|min:1|max:5',
            'search'    => 'nullable|string|max:120',
            'in_stock'  => 'nullable|boolean',
            'sort'      => 'nullable|in:relevance,newest,popular,rating,price_asc,price_desc',
            'per_page'  => 'nullable|integer|min:1|max:48',
            'page'      => 'nullable|integer|min:1',
        ]);

        $vendor = Vendor::active()
            ->with([
                'profile',
                'addresses',
                'documents' => fn($q) => $q->where('status', 'verified'),
            ])
            ->where('slug', $slug)
            ->firstOrFail();

        $linkedProductIds = VendorProductPrice::where('vendor_id', $vendor->id)
            ->where('is_active', true)
            ->pluck('product_id');

        $baseQuery = Product::active()->where(function ($q) use ($vendor, $linkedProductIds) {
            $q->where('vendor_id', $vendor->id)
                ->when($linkedProductIds->isNotEmpty(), fn($sq) => $sq->orWhereIn('id', $linkedProductIds));
        });

        // Aggregate shop metrics & facets before applying active filters
        $shopStats = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total_products, COALESCE(AVG(NULLIF(average_rating, 0)), 0) as avg_rating, COALESCE(SUM(total_reviews), 0) as reviews_sum, COALESCE(MIN(effective_price), 0) as min_price, COALESCE(MAX(effective_price), 0) as max_price')
            ->first();

        $categoryIds = (clone $baseQuery)->whereNotNull('category_id')->distinct()->pluck('category_id');
        $availableCategories = $categoryIds->isEmpty()
            ? []
            : Category::active()
                ->where('status', 'approved')
                ->whereIn('id', $categoryIds)
                ->select(['uuid', 'name', 'slug'])
                ->orderBy('name')
                ->get()
                ->map(fn($c) => [
                    'uuid' => $c->uuid,
                    'name' => $c->name,
                    'slug' => $c->slug,
                ])
                ->values()
                ->all();

        $productQuery = (clone $baseQuery)
            ->select(Product::LIST_COLUMNS)
            ->with([
                'category:id,uuid,name,slug',
                'brand:id,uuid,name,slug',
                'vendor:id,uuid,shop_name,slug',
                'primaryImage:id,product_id,image_path,is_primary',
            ])
            ->when($validated['category'] ?? null, function ($q, $catSlug) {
                $catId = Category::active()->where('status', 'approved')->where('slug', $catSlug)->value('id');
                return $catId ? $q->where('category_id', $catId) : $q->whereRaw('1 = 0');
            })
            ->when(isset($validated['min_price']), fn($q) => $q->where('effective_price', '>=', (float) $validated['min_price']))
            ->when(isset($validated['max_price']), fn($q) => $q->where('effective_price', '<=', (float) $validated['max_price']))
            ->when(isset($validated['rating']), fn($q) => $q->where('average_rating', '>=', (float) $validated['rating']))
            ->when(!empty($validated['in_stock']), fn($q) => $q->inStock())
            ->when($validated['search'] ?? null, function ($q, $term) {
                $term = trim((string) $term);
                if ($term === '') {
                    return;
                }
                $q->where(fn($sq) => $sq->where('name', 'like', "%{$term}%")
                    ->orWhere('sku', 'like', "{$term}%"));
            });

        match ($validated['sort'] ?? 'popular') {
            'price_asc'  => $productQuery->orderBy('effective_price')->orderBy('id'),
            'price_desc' => $productQuery->orderByDesc('effective_price')->orderByDesc('id'),
            'newest'     => $productQuery->orderByDesc('created_at')->orderByDesc('id'),
            'rating'     => $productQuery->orderByDesc('average_rating')->orderByDesc('id'),
            default      => $productQuery->orderByDesc('total_sold')->orderByDesc('created_at')->orderByDesc('id'),
        };

        $products = $productQuery->paginate((int) ($validated['per_page'] ?? 20));

        $vendor->setAttribute('storefront_products_count', (int) ($shopStats->total_products ?? 0));
        $vendor->setAttribute('storefront_average_rating', (float) ($shopStats->avg_rating ?? 0));
        $vendor->setAttribute('storefront_total_reviews', (int) ($shopStats->reviews_sum ?? 0));
        if ($authUser = auth('sanctum')->user()) {
            $isFollowing = VendorFollower::where('user_id', $authUser->id)
                ->where('vendor_id', $vendor->id)
                ->exists();
            $vendor->setAttribute('is_following_by_viewer', $isFollowing);
        }
        $vendor->setAttribute('detail_products', $products);
        $vendor->setAttribute('detail_filters', [
            'categories'  => $availableCategories,
            'price_range' => [
                'min' => (float) ($shopStats->min_price ?? 0),
                'max' => (float) ($shopStats->max_price ?? 0),
            ],
        ]);

        return $this->successResponse(
            new PublicVendorDetailResource($vendor),
            'Vendor store details retrieved.'
        );
    }
}

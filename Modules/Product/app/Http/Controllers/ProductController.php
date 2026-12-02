<?php

namespace Modules\Product\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Catalog\Models\Brand;
use Modules\Catalog\Models\Category;
use Modules\Core\Traits\ApiResponse;
use Modules\Product\Http\Requests\StoreProductRequest;
use Modules\Product\Http\Requests\UpdateProductRequest;
use Modules\Product\Models\Product;
use Modules\Product\Services\ProductModerationService;
use Modules\Product\Services\ProductService;
use Modules\Product\Transformers\ProductListResource;
use Modules\Product\Transformers\ProductResource;
use Modules\Vendor\Models\Vendor;
use Throwable;

class ProductController extends Controller
{
    use ApiResponse;

    public function __construct(
        private ProductService $productService,
        private ProductModerationService $moderationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $products = Product::select(Product::LIST_COLUMNS)
            ->with([
                'category:id,uuid,name,slug',
                'brand:id,uuid,name,slug',
                'vendor:id,uuid,shop_name,slug',
                'primaryImage:id,product_id,image_path,is_primary',
            ])
            ->when($request->search, function ($q) use ($request) {
                $term = trim((string) $request->search);
                $q->where(fn ($sq) => $sq->where('name', 'like', "%{$term}%")
                    ->orWhere('sku', 'like', "{$term}%"));
            })
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->when($request->category_id, fn ($q) => $q->where('category_id', $request->category_id))
            ->when($request->owner_type === 'platform', fn ($q) => $q->whereNull('vendor_id'))
            ->when($request->owner_type === 'vendor', fn ($q) => $q->whereNotNull('vendor_id'))
            ->when($request->vendor_uuid, function ($q) use ($request) {
                $vendorId = Vendor::where('uuid', $request->vendor_uuid)->value('id');
                $vendorId ? $q->where('vendor_id', $vendorId) : $q->whereRaw('1 = 0');
            })
            ->orderByDesc('created_at')
            ->paginate(min((int) ($request->per_page ?? 20), 100));

        return $this->paginatedResponse(
            ProductListResource::collection($products)
        );
    }

    /**
     * Store product form admin dashboard
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($request->hasFile('thumbnail')) {
            $data['thumbnail'] = $this->productService->uploadThumbnail($request->file('thumbnail'));
        }

        $product = $this->productService->createProduct($data);

        return $this->createdResponse(new ProductResource($product), 'Product created successfully.');
    }

    public function show(Product $product): JsonResponse
    {
        $product->load(['images', 'videos', 'variants', 'attributes.values', 'category', 'brand', 'vendor', 'creator', 'updater']);

        return $this->successResponse(new ProductResource($product));
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $previousStatus = $product->status;
        $data = $request->validated();

        if ($request->hasFile('thumbnail')) {
            $data['thumbnail'] = $this->productService->uploadThumbnail($request->file('thumbnail'));
        }

        if (($data['status'] ?? null) === 'active' && is_null($product->published_at)) {
            $data['published_at'] = now();
        }

        $product = $this->productService->updateProduct($product, $data);

        if (isset($data['status']) && $data['status'] !== $previousStatus) {
            $this->productService->notifyVendorStatusChange(
                $product,
                $data['status'],
                $request->input('reason')
            );
        }

        return $this->successResponse(new ProductResource($product), 'Product updated successfully.');
    }

    /**
     * GET /api/v1/admin/products/moderation
     * The review queue: vendor products waiting on a decision, oldest submission first.
     */
    public function moderation(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', ProductModerationService::PENDING_REVIEW);

        $products = Product::query()
            ->whereNotNull('vendor_id')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->search, function ($q) use ($request) {
                $term = trim((string) $request->search);
                $q->where(fn ($sq) => $sq->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%"));
            })
            ->when($request->vendor_uuid, function ($q) use ($request) {
                $vendorId = Vendor::where('uuid', $request->vendor_uuid)->value('id');
                $vendorId ? $q->where('vendor_id', $vendorId) : $q->whereRaw('1 = 0');
            })
            ->with([
                'vendor:id,uuid,shop_name,slug',
                'category:id,uuid,name,slug',
                'brand:id,uuid,name,slug',
                'primaryImage:id,product_id,image_path,is_primary',
            ])
            ->orderByRaw('CASE WHEN submitted_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->paginate(min((int) ($request->per_page ?? 20), 100));

        return $this->paginatedResponse(ProductResource::collection($products));
    }

    /**
     * POST /api/v1/admin/products/{product}/approve
     */
    public function approveProduct(Request $request, Product $product): JsonResponse
    {
        try {
            $product = $this->moderationService->approve($product, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse(new ProductResource($product), 'Product approved and published.');
    }

    /**
     * POST /api/v1/admin/products/{product}/reject
     */
    public function rejectProduct(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:10|max:1000',
        ]);

        try {
            $product = $this->moderationService->reject($product, $request->user(), $validated['reason']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse(new ProductResource($product), 'Product rejected and vendor notified.');
    }

    /**
     * PATCH /api/v1/admin/products/{product}/status
     * Constrained status change; every move must be legal in the moderation state machine.
     */
    public function updateStatus(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:draft,pending_review,active,rejected,inactive',
            'reason' => 'nullable|string|max:500',
        ]);

        if ($validated['status'] === ProductModerationService::REJECTED && blank($validated['reason'] ?? null)) {
            return $this->errorResponse('A rejection reason is required.', null, 422);
        }

        try {
            $product = $this->moderationService->transition(
                $product,
                $validated['status'],
                $request->user(),
                'admin',
                $validated['reason'] ?? null,
                [],
                true // admin may publish a draft or override a rejection
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse(
            new ProductResource($product),
            "Product status updated to {$validated['status']}."
        );
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->productService->deleteProduct($product);

        return $this->noContentResponse('Product deleted.');
    }

    /**
     * POST /api/v1/admin/products/import
     *
     * Bulk catalogue import. Imported rows are ALWAYS created as drafts: any
     * status sent by the file (or defaulted by the admin panel) is discarded,
     * so an import can never publish a product without passing the normal
     * submit -> review -> approve path first.
     */
    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*.name' => ['required', 'string', 'max:255'],
            'products.*.sku' => ['nullable', 'string', 'max:255'],
            'products.*.type' => ['nullable', 'in:simple,variable,affiliate'],
            'products.*.price' => ['nullable', 'numeric', 'min:0'],
            'products.*.sale_price' => ['nullable', 'numeric', 'min:0'],
            'products.*.stock_quantity' => ['nullable', 'integer', 'min:0'],
            'products.*.category' => ['nullable', 'string', 'max:255'],
            'products.*.brand' => ['nullable', 'string', 'max:255'],
            'products.*.short_description' => ['nullable', 'string'],
            'products.*.description' => ['nullable', 'string'],
            'products.*.is_featured' => ['nullable', 'boolean'],
        ]);

        $created = 0;
        $skipped = 0;
        $errors = [];
        $seenSkus = [];
        $uuids = [];

        foreach ($validated['products'] as $index => $row) {
            $sku = trim((string) ($row['sku'] ?? ''));

            if ($sku !== '' && (isset($seenSkus[$sku]) || Product::where('sku', $sku)->exists())) {
                $skipped++;

                continue;
            }

            try {
                $product = $this->productService->createProduct([
                    'name' => $row['name'],
                    'sku' => $sku !== '' ? $sku : null,
                    'type' => $row['type'] ?? 'simple',
                    'price' => $row['price'] ?? 0,
                    'sale_price' => $row['sale_price'] ?? null,
                    'stock_quantity' => $row['stock_quantity'] ?? 0,
                    'category_id' => $this->importCategoryId($row['category'] ?? null),
                    'brand_id' => $this->importBrandId($row['brand'] ?? null),
                    'short_description' => $row['short_description'] ?? null,
                    'description' => $row['description'] ?? null,
                    'is_featured' => (bool) ($row['is_featured'] ?? false),
                    // Moderation: imported rows never go live on trust.
                    'status' => Product::STATUS_DRAFT,
                    'published_at' => null,
                ]);

                $seenSkus[$sku] = true;
                $uuids[] = $product->uuid;
                $created++;
            } catch (Throwable $e) {
                $errors[] = ['row' => $index + 1, 'message' => $e->getMessage()];
            }
        }

        return $this->successResponse([
            'created' => $created,
            'skipped' => $skipped,
            'errors' => $errors,
            // Drafts created by this batch, so the panel can queue them for review in one call.
            'uuids' => $uuids,
        ], "Import finished: {$created} product(s) created as drafts awaiting review.");
    }

    /**
     * POST /api/v1/admin/products/submit-for-review
     *
     * Queue a batch of drafts (for example a whole import) for review in one
     * step. Rows are judged individually, so partial failures are reported per
     * product instead of failing the request.
     */
    public function bulkSubmitForReview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'uuids' => ['required', 'array', 'min:1', 'max:500'],
            'uuids.*' => ['required', 'string'],
        ]);

        $products = Product::whereIn('uuid', $validated['uuids'])->orderBy('id')->get();

        $results = $this->moderationService->bulkSubmitForReview($products, $request->user());

        foreach (array_diff($validated['uuids'], $products->pluck('uuid')->all()) as $unknownUuid) {
            $results[] = [
                'uuid' => $unknownUuid,
                'name' => null,
                'submitted' => false,
                'status' => null,
                'message' => 'Product not found.',
            ];
        }

        $submitted = count(array_filter($results, fn ($result) => $result['submitted']));

        return $this->successResponse([
            'submitted' => $submitted,
            'skipped' => count($results) - $submitted,
            'results' => array_values($results),
        ], "{$submitted} product(s) queued for review.");
    }

    private function importCategoryId(?string $name): ?int
    {
        if (blank($name)) {
            return null;
        }

        return Category::where(fn ($q) => $q->where('name', $name)->orWhere('slug', Str::slug($name)))->value('id');
    }

    private function importBrandId(?string $name): ?int
    {
        if (blank($name)) {
            return null;
        }

        return Brand::where(fn ($q) => $q->where('name', $name)->orWhere('slug', Str::slug($name)))->value('id');
    }

    /**
     * POST /api/v1/admin/products/upload-image
     * Handles both gallery images AND thumbnail uploads
     */
    public function uploadImage(Request $request): JsonResponse
    {
        $payload = $this->productService->handleImageUpload($request);

        return $this->successResponse($payload, 'Image uploaded.');
    }

    /**
     * POST /api/v1/admin/products/upload-video
     * Upload a product video file and optional poster image.
     */
    public function uploadVideo(Request $request): JsonResponse
    {
        $payload = $this->productService->handleVideoUpload($request);

        return $this->successResponse($payload, 'Video uploaded.');
    }
}

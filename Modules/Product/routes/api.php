<?php

use Illuminate\Support\Facades\Route;
use Modules\Product\Http\Controllers\AdminQuestionController;
use Modules\Product\Http\Controllers\NewProductController;
use Modules\Product\Http\Controllers\ProductController;
use Modules\Product\Http\Controllers\ProductQuestionController;
use Modules\Vendor\Http\Controllers\VendorProductController;
use Modules\Vendor\Http\Controllers\VendorQuestionController;

Route::middleware(['auth:sanctum', 'admin', 'banned'])->prefix('admin')->group(function () {
    Route::get('products', [ProductController::class, 'index'])->middleware('permission:products.view'); // DONE: Admin product list & filters (ProductsPage, ProductFormPage)

    // Moderation queue — MUST stay above products/{product:uuid} so "moderation" is not bound as a uuid
    Route::get('products/moderation', [ProductController::class, 'moderation'])->middleware('permission:products.approve');
    Route::post('products/{product:uuid}/approve', [ProductController::class, 'approveProduct'])->middleware('permission:products.approve');
    Route::post('products/{product:uuid}/reject', [ProductController::class, 'rejectProduct'])->middleware('permission:products.approve');
    Route::post('products', [ProductController::class, 'store'])->middleware('permission:products.create'); // DONE: Admin create product (ProductFormPage)
    Route::post('products/upload-image', [ProductController::class, 'uploadImage'])->middleware('permission:products.create'); // DONE: Upload product image/thumbnail (ProductFormPage)
    Route::post('products/upload-video', [ProductController::class, 'uploadVideo'])->middleware('permission:products.create'); // DONE: Upload product video/poster (ProductFormPage)
    Route::post('products/import', [ProductController::class, 'import'])->middleware('permission:products.create,products.manage'); // Bulk import — rows always created as drafts for review
    Route::post('products/submit-for-review', [ProductController::class, 'bulkSubmitForReview'])->middleware('permission:products.edit,products.approve'); // Bulk queue drafts for review
    Route::get('products/{product:uuid}', [ProductController::class, 'show'])->middleware('permission:products.view'); // DONE: Admin product details (ProductDetail, ProductFormPage)
    Route::put('products/{product:uuid}', [ProductController::class, 'update'])->middleware('permission:products.edit'); // DONE: Admin update product (ProductFormPage)
    Route::patch('products/{product:uuid}/status', [ProductController::class, 'updateStatus'])->middleware('permission:products.edit'); // DONE: Admin quick status update (ProductsPage)
    Route::delete('products/{product:uuid}', [ProductController::class, 'destroy'])->middleware('permission:products.delete'); // DONE: Admin delete product (ProductsPage)

    // Admin Product Q&A Monitor & SLA Analytics
    Route::get('questions', [AdminQuestionController::class, 'index'])->middleware('permission:products.view');
    Route::post('questions/{uuid}/answer', [AdminQuestionController::class, 'answer'])->middleware('permission:products.edit');
    Route::patch('questions/{uuid}/visibility', [AdminQuestionController::class, 'toggleVisibility'])->middleware('permission:products.edit');
    Route::delete('questions/{uuid}', [AdminQuestionController::class, 'destroy'])->middleware('permission:products.delete');
});

// Vendor products, video upload & Q&A management
// Staff need `products.view` to see the catalogue and `products.manage` to change it.
Route::middleware(['auth:sanctum', 'vendor', 'banned'])->prefix('vendor')->group(function () {
    Route::get('products', [VendorProductController::class, 'index'])->middleware('vendor.permission:products.view,products.manage'); // DONE: Vendor product list (ProductsPage, ProductFormPage)
    Route::post('products', [VendorProductController::class, 'store'])->middleware('vendor.permission:products.manage'); // DONE: Vendor create/link product with videos (ProductFormPage)
    Route::post('products/upload-image', [VendorProductController::class, 'uploadImage'])->middleware('vendor.permission:products.manage'); // DONE: Vendor upload gallery image/thumbnail (ProductFormPage)
    Route::post('products/upload-video', [VendorProductController::class, 'uploadVideo'])->middleware('vendor.permission:products.manage'); // DONE: Vendor upload product video/poster (ProductFormPage)
    Route::get('products/{product:uuid}', [VendorProductController::class, 'show'])->middleware('vendor.permission:products.view,products.manage'); // DONE: Vendor product details (ProductDetailPage, ProductFormPage)
    Route::put('products/{product:uuid}', [VendorProductController::class, 'update'])->middleware('vendor.permission:products.manage'); // DONE: Vendor update product pricing (ProductFormPage)
    Route::delete('products/{product:uuid}', [VendorProductController::class, 'destroy'])->middleware('vendor.permission:products.manage'); // DONE: Vendor remove product (ProductsPage)

    // Moderation actions on vendor-owned products
    Route::post('products/{product:uuid}/submit', [VendorProductController::class, 'submit'])->middleware('vendor.permission:products.manage');
    Route::post('products/{product:uuid}/withdraw', [VendorProductController::class, 'withdraw'])->middleware('vendor.permission:products.manage');
    Route::post('products/{product:uuid}/pause', [VendorProductController::class, 'pause'])->middleware('vendor.permission:products.manage');

    // Vendor Q&A inbox & answer
    Route::get('questions', [VendorQuestionController::class, 'index'])->middleware('vendor.permission:products.view,products.manage');
    Route::post('questions/{uuid}/answer', [VendorQuestionController::class, 'answer'])->middleware('vendor.permission:products.manage');
});

// Products — public browsing & Q&A
Route::prefix('products')->middleware('throttle:api')->group(function () {
    Route::get('/', [NewProductController::class, 'index']);
    Route::get('filters', [NewProductController::class, 'filters']); // DONE: Dynamic facets & ranges for /shop super filters
    Route::get('featured', [NewProductController::class, 'featured']);
    Route::get('new-arrivals', [NewProductController::class, 'newArrivals']);
    Route::get('bestsellers', [NewProductController::class, 'bestsellers']);
    Route::get('{slug}/questions', [ProductQuestionController::class, 'index']);
    // Route::get('{slug}/reviews/stats',  [ReviewController::class, 'stats']);
    // Route::get('{slug}/reviews',        [ReviewController::class, 'index']);
    Route::get('{slug}/related', [NewProductController::class, 'related']); // DONE: Related products for storefront PDP
    Route::get('{slug}/recommendations', [NewProductController::class, 'recommendations']); // P6: also-bought + similar
    Route::get('{slug}', [NewProductController::class, 'show']); // DONE: Public single product details for storefront PDP
});

Route::post('products/{slug}/questions', [ProductQuestionController::class, 'store'])
    ->middleware(['auth:sanctum', 'banned', 'throttle:20,1']);

Route::post('product-questions/{uuid}/helpful', [ProductQuestionController::class, 'helpful'])
    ->middleware('throttle:api');

<?php

use Illuminate\Support\Facades\Route;
use Modules\Reviews\Http\Controllers\ReviewController;
use Modules\Reviews\Http\Controllers\VendorReviewController;

/*
|--------------------------------------------------------------------------
| Reviews Module API Routes
| Prefix: api/v1
|--------------------------------------------------------------------------
*/

// Public storefront routes — product detail page reviews + statistics.
// Restored in P4.1b: f33a4e4 removed these and left the customer review feature
// with no read API.
Route::prefix('products')->middleware('throttle:api')->group(function () {
    Route::get('{productSlug}/reviews/stats', [ReviewController::class, 'stats']); // DONE: product review statistics (PDP)
    Route::get('{productSlug}/reviews', [ReviewController::class, 'index']); // DONE: approved product reviews with filters (PDP)
});

Route::middleware(['auth:sanctum', 'banned'])->group(function () {
    // Reviews — throttled to prevent spam
    Route::post('reviews', [ReviewController::class, 'store'])
        ->middleware('throttle:10,1');

    Route::get('reviews/mine', [ReviewController::class, 'myReviews']); // DONE: the customer's own reviews
    Route::put('reviews/{review}', [ReviewController::class, 'update']); // DONE: edit own pending review
    Route::delete('reviews/{review}', [ReviewController::class, 'destroy']); // DONE: delete own review
    Route::post('reviews/{review}/helpful', [ReviewController::class, 'helpful']); // DONE: mark a review helpful
    Route::delete('reviews/{review}/helpful', [ReviewController::class, 'unhelpful']); // DONE: remove a helpful vote
});

// Vendor replies — the service additionally refuses a review on another shop's product.
Route::middleware(['auth:sanctum', 'vendor', 'banned', 'vendor.permission:products.view,products.manage'])
    ->prefix('vendor/reviews')
    ->group(function () {
        Route::get('/', [VendorReviewController::class, 'index']); // DONE: vendor review inbox
        Route::post('{review}/respond', [VendorReviewController::class, 'respond']); // DONE: vendor reply to a review
    });

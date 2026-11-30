<?php

use Illuminate\Support\Facades\Route;
use Modules\Cart\Http\Controllers\AdminCartController;
use Modules\Cart\Http\Controllers\AdminWishlistController;
use Modules\Cart\Http\Controllers\CartController;
use Modules\Cart\Http\Controllers\WishlistController;


/*
|--------------------------------------------------------------------------
| Cart Module API Routes
| Prefix: api/v1
|--------------------------------------------------------------------------
*/

// Cart — accessible to guests via X-Session-ID header or authenticated users via Sanctum Bearer token
Route::prefix('cart')->middleware('throttle:api')->group(function () {
    Route::get('/', [CartController::class, 'index']);
    Route::post('items', [CartController::class, 'addItem']);
    Route::put('items/{item}', [CartController::class, 'updateItem']);
    Route::delete('items/{item}', [CartController::class, 'removeItem']);
    Route::delete('/', [CartController::class, 'clear']);
    Route::post('coupon', [CartController::class, 'applyCoupon']);
    Route::delete('coupon', [CartController::class, 'removeCoupon']);
    Route::post('validate', [CartController::class, 'validateCart']);
});

Route::middleware(['auth:sanctum', 'banned', 'throttle:api'])->group(function () {
    Route::post('cart/merge', [CartController::class, 'merge']);

    // Wishlist (Scale-ready customer wishlist endpoints)
    Route::get('wishlist', [WishlistController::class, 'index']); // DONE: Paginated user wishlist
    Route::get('wishlist/ids', [WishlistController::class, 'ids']); // DONE: Cached wishlisted product UUIDs
    Route::post('wishlist', [WishlistController::class, 'toggle']); // DONE: Toggle item in wishlist
    Route::post('wishlist/move-to-cart', [WishlistController::class, 'moveToCart']); // DONE: Atomically move wishlist item to cart
    Route::delete('wishlist/{productUuid}', [WishlistController::class, 'destroy']); // DONE: Remove item from wishlist
    Route::delete('wishlist', [WishlistController::class, 'clear']); // DONE: Clear wishlist
});

// Admin Wishlist Monitor & Customer Notification Dispatch
Route::middleware(['auth:sanctum', 'admin', 'banned', 'throttle:api'])
    ->prefix('admin')
    ->group(function () {
        Route::get('wishlists', [AdminWishlistController::class, 'index'])
            ->middleware('permission:products.view');
        Route::post('wishlists/{uuid}/notify', [AdminWishlistController::class, 'notifyCustomer'])
            ->middleware('permission:notifications.send');
        Route::delete('wishlists/{uuid}', [AdminWishlistController::class, 'destroy'])
            ->middleware('permission:products.delete');

        // Admin Cart & Abandoned Cart Recovery Monitor
        Route::get('carts', [AdminCartController::class, 'index'])
            ->middleware('permission:products.view');
        Route::post('carts/{uuid}/notify', [AdminCartController::class, 'notifyCustomer'])
            ->middleware('permission:notifications.send');
        Route::delete('carts/{uuid}', [AdminCartController::class, 'destroy'])
            ->middleware('permission:products.delete');
    });

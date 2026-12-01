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
    Route::get('/', [CartController::class, 'index']); // DONE (Customer Front)
    Route::post('items', [CartController::class, 'addItem']); // DONE (Customer Front)
    Route::put('items/{item}', [CartController::class, 'updateItem']); // DONE (Customer Front)
    Route::delete('items/{item}', [CartController::class, 'removeItem']); // DONE (Customer Front)
    Route::delete('/', [CartController::class, 'clear']); // DONE (Customer Front)
    Route::post('coupon', [CartController::class, 'applyCoupon']); // DONE (Customer Front)
    Route::delete('coupon', [CartController::class, 'removeCoupon']); // DONE (Customer Front)
    Route::post('validate', [CartController::class, 'validateCart']); // DONE (Customer Front)
});

Route::middleware(['auth:sanctum', 'banned', 'throttle:api'])->group(function () {
    Route::post('cart/merge', [CartController::class, 'merge']); // DONE (Customer Front)

    // Wishlist (Scale-ready customer wishlist endpoints)
    Route::get('wishlist', [WishlistController::class, 'index']); // DONE (Customer Front): Paginated user wishlist
    Route::get('wishlist/ids', [WishlistController::class, 'ids']); // DONE (Customer Front): Cached wishlisted product UUIDs
    Route::post('wishlist', [WishlistController::class, 'toggle']); // DONE (Customer Front): Toggle item in wishlist
    Route::post('wishlist/move-to-cart', [WishlistController::class, 'moveToCart']); // DONE (Customer Front): Atomically move wishlist item to cart
    Route::delete('wishlist/{productUuid}', [WishlistController::class, 'destroy']); // DONE (Customer Front): Remove item from wishlist
    Route::delete('wishlist', [WishlistController::class, 'clear']); // DONE (Customer Front): Clear wishlist
});

// Admin Wishlist Monitor & Customer Notification Dispatch
Route::middleware(['auth:sanctum', 'admin', 'banned', 'throttle:api'])
    ->prefix('admin')
    ->group(function () {
        Route::get('wishlists', [AdminWishlistController::class, 'index']) // DONE (Admin Panel)
            ->middleware('permission:products.view');
        Route::post('wishlists/{uuid}/notify', [AdminWishlistController::class, 'notifyCustomer']) // DONE (Admin Panel)
            ->middleware('permission:notifications.send');
        Route::delete('wishlists/{uuid}', [AdminWishlistController::class, 'destroy']) // DONE (Admin Panel)
            ->middleware('permission:products.delete');

        // Admin Cart & Abandoned Cart Recovery Monitor
        Route::get('carts', [AdminCartController::class, 'index']) // DONE (Admin Panel)
            ->middleware('permission:products.view');
        Route::post('carts/bulk-notify', [AdminCartController::class, 'bulkNotify']) // DONE (Admin Panel)
            ->middleware('permission:notifications.send');
        Route::post('carts/bulk-delete', [AdminCartController::class, 'bulkDestroy']) // DONE (Admin Panel)
            ->middleware('permission:products.delete');
        Route::post('carts/{uuid}/notify', [AdminCartController::class, 'notifyCustomer']) // DONE (Admin Panel)
            ->middleware('permission:notifications.send');
        Route::delete('carts/{uuid}', [AdminCartController::class, 'destroy']) // DONE (Admin Panel)
            ->middleware('permission:products.delete');
    });

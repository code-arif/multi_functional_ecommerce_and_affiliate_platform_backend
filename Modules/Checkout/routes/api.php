<?php

use Illuminate\Support\Facades\Route;
use Modules\Checkout\Http\Controllers\CheckoutController;

/*
|--------------------------------------------------------------------------
| Checkout Routes
|--------------------------------------------------------------------------
| Multi-vendor cart checkout with COD & dynamic admin-configured payment gateways
*/

Route::middleware(['auth:sanctum', 'banned'])->prefix('checkout')->group(function () {
    Route::post('/',                [CheckoutController::class, 'process'])->middleware('throttle:checkout'); // DONE
    Route::get('shipping-cost',     [CheckoutController::class, 'shippingCost']);
    Route::post('preview',          [CheckoutController::class, 'preview']); // DONE
    Route::get('shipping-options',  [CheckoutController::class, 'shippingOptions']);
    Route::post('calculate-tax',    [CheckoutController::class, 'calculateTax']);
});

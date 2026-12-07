<?php

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\AdminPaymentGatewayController;
use Modules\Payments\Http\Controllers\AdminRefundController;
use Modules\Payments\Http\Controllers\PaymentController;
use Modules\Payments\Http\Controllers\PaymentWebhookController;

/*
|--------------------------------------------------------------------------
| Public Payment Routes
|--------------------------------------------------------------------------
*/
Route::get('payments/gateways', [PaymentController::class, 'gateways']); // DONE

/*
|--------------------------------------------------------------------------
| Provider Callbacks (no session, verified by the driver)
|--------------------------------------------------------------------------
*/
Route::post('payments/webhook/{provider}', [PaymentWebhookController::class, 'handle'])
    ->where('provider', '[a-z0-9_]+');

// SSLCommerz redirects the browser with POST, clients may probe with GET;
// both are accepted and settle the payment when the payload verifies.
Route::match(['get', 'post'], 'payments/return/{outcome}', [PaymentWebhookController::class, 'handleReturn'])
    ->where('outcome', '[a-z]+');

/*
|--------------------------------------------------------------------------
| Authenticated Payment Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'banned'])->group(function () {

    // Payment processing
    Route::post('payments/process', [PaymentController::class, 'process']);

    // Saved payment methods
    Route::prefix('payments/methods')->group(function () {
        Route::get('/',                   [PaymentController::class, 'methods']);
        Route::post('/',                  [PaymentController::class, 'storeMethod']);
        Route::delete('{method}',         [PaymentController::class, 'destroyMethod']);
    });
});

/*
|--------------------------------------------------------------------------
| Admin Payment & Gateway Management Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'admin', 'banned'])
    ->prefix('admin')
    ->group(function () {

        // Admin Gateway Registry (/settings/payment)
        Route::prefix('payments/gateways')->group(function () {
            Route::get('/',                   [AdminPaymentGatewayController::class, 'index'])->middleware('permission:settings.view');       // DONE
            Route::get('trashed',             [AdminPaymentGatewayController::class, 'trashed'])->middleware('permission:settings.view');     // DONE
            Route::post('/',                  [AdminPaymentGatewayController::class, 'store'])->middleware('permission:settings.manage');     // DONE
            Route::post('reorder',            [AdminPaymentGatewayController::class, 'reorder'])->middleware('permission:settings.manage');   // DONE
            Route::get('{gateway}',           [AdminPaymentGatewayController::class, 'show'])->middleware('permission:settings.view');        // DONE
            Route::put('{gateway}',           [AdminPaymentGatewayController::class, 'update'])->middleware('permission:settings.manage');    // DONE
            Route::patch('{gateway}/toggle',  [AdminPaymentGatewayController::class, 'toggle'])->middleware('permission:settings.manage');    // DONE
            Route::post('{gateway}/restore',  [AdminPaymentGatewayController::class, 'restore'])->middleware('permission:settings.manage');   // DONE
            Route::delete('{gateway}',        [AdminPaymentGatewayController::class, 'destroy'])->middleware('permission:settings.manage');   // DONE
        });

        Route::get('payments/transactions', [AdminPaymentGatewayController::class, 'transactions'])
            ->middleware('permission:payments.view');

        // Money out of the business: permission first, then a 2FA step-up for
        // accounts that have it on.
        Route::post('payments/{payment}/refund', [AdminRefundController::class, 'refund'])
            ->middleware(['permission:payments.refund', 'twofactor']);

        Route::get('orders/{order}/payments', [AdminRefundController::class, 'orderPayment'])
            ->middleware('permission:payments.view');
    });

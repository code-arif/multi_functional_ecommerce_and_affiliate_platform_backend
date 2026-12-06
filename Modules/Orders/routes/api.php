<?php

use Illuminate\Support\Facades\Route;
use Modules\Orders\Http\Controllers\Admin\CancelRequestController as AdminCancelRequestController;
use Modules\Orders\Http\Controllers\Admin\OrderController as AdminOrderController;
use Modules\Orders\Http\Controllers\Admin\ReturnRequestController as AdminReturnRequestController;
use Modules\Orders\Http\Controllers\Customer\CancelRequestController as CustomerCancelRequestController;
use Modules\Orders\Http\Controllers\Customer\OrderController as CustomerOrderController;
use Modules\Orders\Http\Controllers\Customer\ReturnRequestController as CustomerReturnRequestController;
use Modules\Orders\Http\Controllers\Customer\TrackingController;
use Modules\Orders\Http\Controllers\Vendor\CancelRequestController as VendorCancelRequestController;
use Modules\Orders\Http\Controllers\Vendor\OrderController as VendorOrderController;
use Modules\Orders\Http\Controllers\Vendor\ReturnRequestController as VendorReturnRequestController;

/*
|--------------------------------------------------------------------------
| Orders Module API Routes
| Registered automatically via the module RouteServiceProvider under /api/v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // ─────────────────────────────────────────────────────────────────────────
    // PUBLIC — guest order tracking by token
    // ─────────────────────────────────────────────────────────────────────────

    Route::get('orders/track/{token}', [TrackingController::class, 'trackGuest']);

    // ─────────────────────────────────────────────────────────────────────────
    // CUSTOMER — authenticated shopper orders
    // ─────────────────────────────────────────────────────────────────────────

    Route::middleware(['auth:sanctum', 'banned'])->prefix('orders')->group(function () {
        Route::get('/',                            [CustomerOrderController::class, 'index']); // DONE
        Route::get('summary',                      [CustomerOrderController::class, 'summary']);
        Route::get('{orderNumber}',                [CustomerOrderController::class, 'show']); // DONE
        Route::get('{orderNumber}/status-history', [CustomerOrderController::class, 'statusHistory']);
        Route::get('{orderNumber}/invoice',        [CustomerOrderController::class, 'invoice']); // DONE
        Route::post('{orderNumber}/cancel-request',[CustomerCancelRequestController::class, 'store']); // DONE
        Route::post('{orderNumber}/returns',       [CustomerReturnRequestController::class, 'store']); // DONE
    });

    Route::middleware(['auth:sanctum', 'banned'])->prefix('returns')->group(function () {
        Route::get('/',                        [CustomerReturnRequestController::class, 'index']);   // DONE
        Route::get('{returnRequest}',          [CustomerReturnRequestController::class, 'show']);
        Route::post('{returnRequest}/dispute', [CustomerReturnRequestController::class, 'dispute']); // DONE
    });

    // ─────────────────────────────────────────────────────────────────────────
    // VENDOR — Daraz-style vendor order & package fulfillment
    // ─────────────────────────────────────────────────────────────────────────

    // Staff work the order desk; `orders.view` to look, `orders.manage` to act.
    Route::middleware(['auth:sanctum', 'vendor', 'banned'])->prefix('vendor')->group(function () {
        Route::prefix('orders')->middleware('vendor.permission:orders.view,orders.manage')->group(function () {
            Route::get('/',                    [VendorOrderController::class, 'index']);         // DONE
            Route::get('stats',                [VendorOrderController::class, 'stats']);         // DONE
            Route::post('bulk-status',         [VendorOrderController::class, 'bulkStatus'])->middleware('vendor.permission:orders.manage');    // DONE
            Route::get('{order}',              [VendorOrderController::class, 'show']);          // DONE
            Route::patch('{order}/status',     [VendorOrderController::class, 'updateStatus'])->middleware('vendor.permission:orders.manage');  // DONE
            Route::patch('{order}/tracking',   [VendorOrderController::class, 'updateTracking'])->middleware('vendor.permission:orders.manage'); // DONE
            Route::post('{order}/pack',        [VendorOrderController::class, 'pack'])->middleware('vendor.permission:orders.manage');          // DONE
            Route::post('{order}/dispatch',    [VendorOrderController::class, 'dispatch'])->middleware('vendor.permission:orders.manage');      // DONE
            Route::get('{order}/packing-slip', [VendorOrderController::class, 'packingSlip']);   // DONE
            Route::get('{order}/invoice',      [VendorOrderController::class, 'invoice']);
        });

        Route::prefix('cancel-requests')->middleware('vendor.permission:orders.view,orders.manage')->group(function () {
            Route::get('/',                  [VendorCancelRequestController::class, 'index']);   // DONE
            Route::patch('{cancelRequest}',  [VendorCancelRequestController::class, 'review'])->middleware('vendor.permission:orders.manage');  // DONE
        });

        Route::prefix('returns')->middleware('vendor.permission:orders.view,orders.manage')->group(function () {
            Route::get('/',                         [VendorReturnRequestController::class, 'index']);    // DONE
            Route::get('{returnRequest}',           [VendorReturnRequestController::class, 'show']);
            Route::patch('{returnRequest}/review',  [VendorReturnRequestController::class, 'review'])->middleware('vendor.permission:orders.manage');   // DONE
            Route::post('{returnRequest}/qc',       [VendorReturnRequestController::class, 'submitQc'])->middleware('vendor.permission:orders.manage'); // DONE
        });
    });

    // ─────────────────────────────────────────────────────────────────────────
    // ADMIN / SUPER ADMIN — platform-wide order management & SLA monitoring
    // ─────────────────────────────────────────────────────────────────────────

    Route::middleware(['auth:sanctum', 'admin', 'banned'])->prefix('admin')->group(function () {
        Route::prefix('orders')->middleware('permission:orders.view')->group(function () {
            Route::get('/',                    [AdminOrderController::class, 'index']);          // DONE
            Route::get('stats',                [AdminOrderController::class, 'stats']);          // DONE
            Route::get('audit',                [AdminOrderController::class, 'audit'])->middleware('permission:logs.view');
            Route::post('bulk-status',         [AdminOrderController::class, 'bulkStatus'])->middleware('permission:orders.manage'); // DONE
            Route::get('{order}',              [AdminOrderController::class, 'show']);           // DONE
            Route::patch('{order}/status',     [AdminOrderController::class, 'updateStatus'])->middleware('permission:orders.manage'); // DONE
            Route::patch('{order}/note',       [AdminOrderController::class, 'updateAdminNote'])->middleware('permission:orders.manage'); // DONE
            Route::post('{order}/refund',      [AdminOrderController::class, 'refund'])->middleware('permission:orders.refund');
            Route::post('{order}/dispatch',    [AdminOrderController::class, 'dispatch'])->middleware('permission:orders.manage'); // DONE
            Route::get('{order}/packing-slip', [AdminOrderController::class, 'packingSlip']);    // DONE
            Route::get('{order}/invoice',      [AdminOrderController::class, 'invoice']);
        });

        Route::prefix('cancel-requests')->middleware('permission:orders.manage')->group(function () {
            Route::get('/',               [AdminCancelRequestController::class, 'index']);
            Route::get('{cancelRequest}', [AdminCancelRequestController::class, 'show']);
            Route::patch('{cancelRequest}', [AdminCancelRequestController::class, 'review']);
        });

        Route::prefix('returns')->middleware('permission:orders.manage')->group(function () {
            Route::get('/',                            [AdminReturnRequestController::class, 'index']);     // DONE
            Route::get('{returnRequest}',              [AdminReturnRequestController::class, 'show']);
            Route::patch('{returnRequest}/arbitrate',  [AdminReturnRequestController::class, 'arbitrate']); // DONE
            Route::post('{returnRequest}/qc',          [AdminReturnRequestController::class, 'submitQc']);  // DONE
        });
    });
});

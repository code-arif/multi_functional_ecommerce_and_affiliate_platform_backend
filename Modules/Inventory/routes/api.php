<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\AdminInventoryController;
use Modules\Inventory\Http\Controllers\StockTransferController;
use Modules\Inventory\Http\Controllers\VendorInventoryController;
use Modules\Inventory\Http\Controllers\WarehouseController;

/*
|--------------------------------------------------------------------------
| Vendor Inventory & Warehouse Routes (auth:sanctum + vendor role)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'vendor', 'banned'])->prefix('vendor')->group(function () {

    // Warehouses & Per-Warehouse Stock
    Route::prefix('warehouses')->group(function () {
        Route::get('/',                        [WarehouseController::class, 'index']);       // DONE
        Route::post('/',                       [WarehouseController::class, 'store']);       // DONE
        Route::get('{warehouse}',              [WarehouseController::class, 'show']);        // DONE
        Route::put('{warehouse}',              [WarehouseController::class, 'update']);      // DONE
        Route::delete('{warehouse}',           [WarehouseController::class, 'destroy']);     // DONE
        Route::get('{warehouse}/stocks',       [WarehouseController::class, 'stocks']);      // DONE
        Route::post('{warehouse}/stocks/adjust', [WarehouseController::class, 'adjustStock']);
    });

    // Inventory & Inter-Warehouse Transfers
    Route::prefix('inventory')->group(function () {
        Route::get('/',                           [VendorInventoryController::class, 'index']);      // DONE
        Route::get('summary',                     [VendorInventoryController::class, 'summary']);    // DONE
        Route::get('low-stock',                   [VendorInventoryController::class, 'lowStock']);
        Route::get('out-of-stock',                [VendorInventoryController::class, 'outOfStock']);
        Route::post('adjust',                     [VendorInventoryController::class, 'adjust']);     // DONE
        Route::get('logs',                        [VendorInventoryController::class, 'logs']);       // DONE

        Route::get('transfers',                   [StockTransferController::class, 'index']);       // DONE
        Route::post('transfers',                  [StockTransferController::class, 'store']);       // DONE
        Route::post('transfers/{transfer}/dispatch', [StockTransferController::class, 'dispatch']);
        Route::post('transfers/{transfer}/receive',  [StockTransferController::class, 'receive']);  // DONE
        Route::post('transfers/{transfer}/cancel',   [StockTransferController::class, 'cancel']);   // DONE
    });
});

/*
|--------------------------------------------------------------------------
| Admin Inventory & Platform Warehouse Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'admin', 'banned'])
    ->prefix('admin')
    ->group(function () {

        Route::prefix('inventory')->group(function () {
            Route::get('products',                  [AdminInventoryController::class, 'products'])
                ->middleware('permission:inventory.view');
            Route::get('warehouses',                [AdminInventoryController::class, 'warehouses'])      // DONE
                ->middleware('permission:inventory.view');
            Route::post('warehouses',               [AdminInventoryController::class, 'storeWarehouse'])  // DONE
                ->middleware('permission:inventory.manage');
            Route::put('warehouses/{warehouse}',    [AdminInventoryController::class, 'updateWarehouse']) // DONE
                ->middleware('permission:inventory.manage');
            Route::get('warehouse-stocks',          [AdminInventoryController::class, 'warehouseStocks']) // DONE
                ->middleware('permission:inventory.view');
            Route::get('transfers',                 [AdminInventoryController::class, 'transfers'])       // DONE
                ->middleware('permission:inventory.view');
            Route::get('logs',                      [AdminInventoryController::class, 'logs'])            // DONE
                ->middleware('permission:inventory.view');
            Route::get('summary',                   [AdminInventoryController::class, 'summary'])         // DONE
                ->middleware('permission:inventory.view');
        });
    });

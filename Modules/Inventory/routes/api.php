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
        Route::get('/',                        [WarehouseController::class, 'index'])->middleware('vendor.permission:inventory.view,inventory.manage');       // DONE
        Route::post('/',                       [WarehouseController::class, 'store'])->middleware('vendor.permission:inventory.manage');       // DONE
        Route::get('{warehouse}',              [WarehouseController::class, 'show'])->middleware('vendor.permission:inventory.view,inventory.manage');        // DONE
        Route::put('{warehouse}',              [WarehouseController::class, 'update'])->middleware('vendor.permission:inventory.manage');      // DONE
        Route::delete('{warehouse}',           [WarehouseController::class, 'destroy'])->middleware('vendor.permission:inventory.manage');     // DONE
        Route::get('{warehouse}/stocks',       [WarehouseController::class, 'stocks'])->middleware('vendor.permission:inventory.view,inventory.manage');      // DONE
        Route::post('{warehouse}/stocks/adjust', [WarehouseController::class, 'adjustStock'])->middleware('vendor.permission:inventory.manage');
    });

    // Inventory & Inter-Warehouse Transfers
    Route::prefix('inventory')->group(function () {
        Route::get('/',                           [VendorInventoryController::class, 'index'])->middleware('vendor.permission:inventory.view,inventory.manage');      // DONE
        Route::get('summary',                     [VendorInventoryController::class, 'summary'])->middleware('vendor.permission:inventory.view,inventory.manage');    // DONE
        Route::get('low-stock',                   [VendorInventoryController::class, 'lowStock'])->middleware('vendor.permission:inventory.view,inventory.manage');
        Route::get('out-of-stock',                [VendorInventoryController::class, 'outOfStock'])->middleware('vendor.permission:inventory.view,inventory.manage');
        Route::post('adjust',                     [VendorInventoryController::class, 'adjust'])->middleware('vendor.permission:inventory.manage');     // DONE
        Route::get('logs',                        [VendorInventoryController::class, 'logs'])->middleware('vendor.permission:inventory.view,inventory.manage');       // DONE

        Route::get('transfers',                   [StockTransferController::class, 'index'])->middleware('vendor.permission:inventory.view,inventory.manage');       // DONE
        Route::post('transfers',                  [StockTransferController::class, 'store'])->middleware('vendor.permission:inventory.manage');       // DONE
        Route::post('transfers/{transfer}/dispatch', [StockTransferController::class, 'dispatch'])->middleware('vendor.permission:inventory.manage');
        Route::post('transfers/{transfer}/receive',  [StockTransferController::class, 'receive'])->middleware('vendor.permission:inventory.manage');  // DONE
        Route::post('transfers/{transfer}/cancel',   [StockTransferController::class, 'cancel'])->middleware('vendor.permission:inventory.manage');   // DONE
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

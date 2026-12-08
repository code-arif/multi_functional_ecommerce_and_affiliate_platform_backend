<?php

use Illuminate\Support\Facades\Route;
use Modules\Promotions\Http\Controllers\FlashSaleController;
use Modules\Promotions\Http\Controllers\PromotionController;
use Modules\Promotions\Http\Controllers\AdminPromotionController;

/*
|--------------------------------------------------------------------------
| Public Promotion Routes
|--------------------------------------------------------------------------
*/

Route::prefix('promotions')->middleware('throttle:api')->group(function () {
    Route::get('/',            [PromotionController::class, 'index']);
    Route::get('flash-sales',  [PromotionController::class, 'flashSales']);
    Route::get('upcoming',     [PromotionController::class, 'upcoming']);
});

// P6: top-level flash-sale surface with stock pools (also aliased under /promotions).
Route::get('flash-sales', [FlashSaleController::class, 'index'])->middleware('throttle:api');

/*
|--------------------------------------------------------------------------
| Admin Promotion Routes
|--------------------------------------------------------------------------
|
| Registered in main routes/api/v1/api.php under admin middleware.
|
*/

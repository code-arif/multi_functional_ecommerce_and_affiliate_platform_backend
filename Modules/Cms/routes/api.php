<?php

use Illuminate\Support\Facades\Route;
use Modules\Cms\Http\Controllers\AdminBannerController;
use Modules\Cms\Http\Controllers\AdminCmsBlockController;
use Modules\Cms\Http\Controllers\AdminCmsMenuController;
use Modules\Cms\Http\Controllers\AdminCmsPageController;
use Modules\Cms\Http\Controllers\CmsController;
use Modules\Cms\Http\Controllers\SeoController;

/*
|--------------------------------------------------------------------------
| CMS Module API Routes
| Loaded by routes/api.php under /api/v1
|--------------------------------------------------------------------------
*/

// CMS — public content
Route::prefix('cms')->middleware('throttle:api')->group(function () {
    Route::get('pages',             [CmsController::class, 'pages']);
    Route::get('pages/{slug}',      [CmsController::class, 'page']);
    Route::get('blocks',            [CmsController::class, 'blocks']);
    Route::get('blocks/{slug}',     [CmsController::class, 'block']);
    Route::get('menus',             [CmsController::class, 'menus']);
    Route::get('menus/{location}',  [CmsController::class, 'menu']);
    Route::get('banners',           [CmsController::class, 'allBanners']);
    Route::get('banners/{pos}',     [CmsController::class, 'banners']);
    Route::get('homepage',          [CmsController::class, 'homepage']);
    Route::get('settings',          [CmsController::class, 'settings']);
});

// SEO — public metadata & sitemap
Route::prefix('seo')->middleware('throttle:api')->group(function () {
    Route::get('homepage',          [SeoController::class, 'homepage']);
    Route::get('product/{slug}',    [SeoController::class, 'product']);
    Route::get('category/{slug}',   [SeoController::class, 'category']);
    Route::get('page/{slug}',       [SeoController::class, 'page']);
});

Route::get('sitemap.xml',           [SeoController::class, 'sitemap']);

// ─────────────────────────────────────────────────────────────────────────────
// ADMIN CMS & BANNER ROUTES — auth:sanctum + admin middleware
// ─────────────────────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'admin', 'banned'])->prefix('admin')->group(function () {
    // Banners
    Route::get('banners',                    [AdminBannerController::class, 'index'])->middleware('permission:banners.view');
    Route::get('banners/{banner}',           [AdminBannerController::class, 'show'])->middleware('permission:banners.view');
    Route::post('banners',                   [AdminBannerController::class, 'store'])->middleware('permission:banners.manage');
    Route::put('banners/{banner}',           [AdminBannerController::class, 'update'])->middleware('permission:banners.manage');
    Route::post('banners/{banner}/toggle',   [AdminBannerController::class, 'toggle'])->middleware('permission:banners.manage');
    Route::delete('banners/{banner}',        [AdminBannerController::class, 'destroy'])->middleware('permission:banners.manage');

    // CMS Pages
    Route::apiResource('pages', AdminCmsPageController::class)->middleware('permission:cms.manage');
    Route::post('pages/{page}/toggle',       [AdminCmsPageController::class, 'toggle'])->middleware('permission:cms.manage');

    // CMS Blocks
    Route::apiResource('blocks', AdminCmsBlockController::class)->middleware('permission:cms.manage');

    // CMS Menus
    Route::apiResource('menus', AdminCmsMenuController::class)->middleware('permission:cms.manage');
});

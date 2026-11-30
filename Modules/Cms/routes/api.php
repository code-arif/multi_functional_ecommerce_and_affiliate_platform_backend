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
    Route::get('pages/{slug}',      [CmsController::class, 'page']); // DONE (Customer Front)
    Route::get('blocks',            [CmsController::class, 'blocks']);
    Route::get('blocks/{slug}',     [CmsController::class, 'block']);
    Route::get('menus',             [CmsController::class, 'menus']);
    Route::get('menus/{location}',  [CmsController::class, 'menu']);
    Route::get('banners',           [CmsController::class, 'allBanners']);
    Route::get('banners/{pos}',     [CmsController::class, 'banners']); // DONE (Customer Front)
    Route::get('homepage',          [CmsController::class, 'homepage']); // DONE (Customer Front)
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
    Route::get('banners',                    [AdminBannerController::class, 'index'])->middleware('permission:banners.view'); // DONE (Admin Panel)
    Route::post('banners/bulk-status',       [AdminBannerController::class, 'bulkStatus'])->middleware('permission:banners.manage'); // DONE (Admin Panel)
    Route::get('banners/{banner}',           [AdminBannerController::class, 'show'])->middleware('permission:banners.view');
    Route::post('banners',                   [AdminBannerController::class, 'store'])->middleware('permission:banners.manage'); // DONE (Admin Panel)
    Route::put('banners/{banner}',           [AdminBannerController::class, 'update'])->middleware('permission:banners.manage'); // DONE (Admin Panel)
    Route::post('banners/{banner}/toggle',   [AdminBannerController::class, 'toggle'])->middleware('permission:banners.manage'); // DONE (Admin Panel)
    Route::delete('banners/{banner}',        [AdminBannerController::class, 'destroy'])->middleware('permission:banners.manage'); // DONE (Admin Panel)

    // CMS Pages
    Route::get('pages',                      [AdminCmsPageController::class, 'index'])->middleware('permission:cms.manage'); // DONE (Admin Panel)
    Route::post('pages/bulk-status',         [AdminCmsPageController::class, 'bulkStatus'])->middleware('permission:cms.manage'); // DONE (Admin Panel)
    Route::post('pages',                     [AdminCmsPageController::class, 'store'])->middleware('permission:cms.manage'); // DONE (Admin Panel)
    Route::get('pages/{page}',               [AdminCmsPageController::class, 'show'])->middleware('permission:cms.manage');
    Route::put('pages/{page}',               [AdminCmsPageController::class, 'update'])->middleware('permission:cms.manage'); // DONE (Admin Panel)
    Route::post('pages/{page}/toggle',       [AdminCmsPageController::class, 'toggle'])->middleware('permission:cms.manage'); // DONE (Admin Panel)
    Route::delete('pages/{page}',            [AdminCmsPageController::class, 'destroy'])->middleware('permission:cms.manage'); // DONE (Admin Panel)

    // CMS Blocks
    Route::get('blocks',                     [AdminCmsBlockController::class, 'index'])->middleware('permission:cms.manage');
    Route::post('blocks',                    [AdminCmsBlockController::class, 'store'])->middleware('permission:cms.manage');
    Route::get('blocks/{block}',             [AdminCmsBlockController::class, 'show'])->middleware('permission:cms.manage');
    Route::put('blocks/{block}',             [AdminCmsBlockController::class, 'update'])->middleware('permission:cms.manage');
    Route::delete('blocks/{block}',          [AdminCmsBlockController::class, 'destroy'])->middleware('permission:cms.manage');

    // CMS Menus
    Route::get('menus',                      [AdminCmsMenuController::class, 'index'])->middleware('permission:cms.manage');
    Route::post('menus',                     [AdminCmsMenuController::class, 'store'])->middleware('permission:cms.manage');
    Route::get('menus/{menu}',               [AdminCmsMenuController::class, 'show'])->middleware('permission:cms.manage');
    Route::put('menus/{menu}',               [AdminCmsMenuController::class, 'update'])->middleware('permission:cms.manage');
    Route::delete('menus/{menu}',            [AdminCmsMenuController::class, 'destroy'])->middleware('permission:cms.manage');
});

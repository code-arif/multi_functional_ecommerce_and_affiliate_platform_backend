<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module API Routes (loaded in order)
| Each module owns its own routes, following the modular architecture.
|--------------------------------------------------------------------------
*/

// Cart module routes
Route::prefix('v1')->group(base_path('Modules/Cart/routes/api.php'));

// Product module routes
Route::prefix('v1')->group(base_path('Modules/Product/routes/api.php'));

// Checkout module routes
Route::prefix('v1')->group(base_path('Modules/Checkout/routes/api.php'));

// Reviews module routes
Route::prefix('v1')->group(base_path('Modules/Reviews/routes/api.php'));

// CMS module routes (public CMS, SEO)
Route::prefix('v1')->group(base_path('Modules/Cms/routes/api.php'));

// Affiliate module routes
Route::prefix('v1')->group(base_path('Modules/Affiliate/routes/api.php'));

// Core module public routes (locations, currencies, languages, media, info)
Route::prefix('v1')->middleware('throttle:api')->group(base_path('Modules/Core/routes/api.php'));

// Support module routes (public FAQ, customer tickets/disputes/chat, admin support)
Route::prefix('v1')->group(base_path('Modules/Support/routes/api.php'));

// Inventory module routes (vendor + admin)
Route::prefix('v1')->group(base_path('Modules/Inventory/routes/api.php'));

// Search module routes (public + admin)
Route::prefix('v1')->group(base_path('Modules/Search/routes/api.php'));

// Finance module routes (wallet, transactions, commissions, payouts, settlements)
Route::prefix('v1')->group(base_path('Modules/Finance/routes/api.php'));

// Shipping module routes (couriers, zones, rates, shipments, pickups)
Route::prefix('v1')->group(base_path('Modules/Shipping/routes/api.php'));

// Payments module routes (payment processing, refunds)
Route::prefix('v1')->group(base_path('Modules/Payments/routes/api.php'));

// Promotions module routes (public promotion listings)
// Admin promotion routes are in routes/api/v1/api.php under admin middleware
Route::prefix('v1')->group(base_path('Modules/Promotions/routes/api.php'));

// Main api.php (admin routes, cross-cutting concern routes)
Route::prefix('v1')->group(base_path('routes/api/v1/api.php'));

// Sitemap: /sitemap.xml is written by the scheduled `sitemap:generate`
// command (app/Console/Commands/GenerateSitemapCommand.php). The five
// /api/v1/seo/* routes were removed in Part 3b-iii — 0 consumers.

/*
|--------------------------------------------------------------------------
| Self-versioning modules
| Their route files declare the v1 prefix themselves. Mounted once here at the
| API root so their paths stay /api/v1/*; previously each module
| RouteServiceProvider also served them under prefix('api').
|--------------------------------------------------------------------------
*/
Route::group([], base_path('Modules/Auth/routes/api.php'));
Route::group([], base_path('Modules/Catalog/routes/api.php'));
Route::group([], base_path('Modules/Customer/routes/api.php'));
Route::group([], base_path('Modules/Notifications/routes/api.php'));
Route::group([], base_path('Modules/Orders/routes/api.php'));
Route::group([], base_path('Modules/RBAC/routes/api.php'));
Route::group([], base_path('Modules/Vendor/routes/api.php'));

// Health check (versioned; /up remains the unversioned liveness probe)
Route::get('v1/health', fn () => response()->json([
    'status' => 'ok',
    'message' => 'API is healthy and running.',
    'version' => 'v1',
    'time' => now()->toDateTimeString(),
]));

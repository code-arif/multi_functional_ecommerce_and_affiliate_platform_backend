<?php

use Illuminate\Support\Facades\Route;
use Modules\Vendor\Http\Controllers\Admin\AdminVendorFollowerController;
use Modules\Vendor\Http\Controllers\Admin\VendorManageController;
use Modules\Vendor\Http\Controllers\CustomerFollowerController;
use Modules\Vendor\Http\Controllers\VendorAddressController;
use Modules\Vendor\Http\Controllers\VendorBankAccountController;
use Modules\Vendor\Http\Controllers\VendorController;
use Modules\Vendor\Http\Controllers\VendorDashboardController;
use Modules\Vendor\Http\Controllers\VendorFollowerController;
use Modules\Vendor\Http\Controllers\VendorSettingsController;
use Modules\Vendor\Http\Controllers\VendorStaffController;
use Modules\Vendor\Http\Controllers\VendorWishlistController;

/*
|--------------------------------------------------------------------------
| Vendor Module API Routes
| Prefix: api/v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // Public staff invitation acceptance: the invitee holds a single-use token.
    Route::post('vendor/staff/invitations/accept', [VendorStaffController::class, 'acceptInvitation'])
        ->middleware('throttle:auth'); // DONE: accept a staff invitation and set a password

    // Public Storefront Routes
    Route::prefix('vendors')->middleware('throttle:api')->group(function () {
        Route::get('/', [VendorController::class, 'index']); // DONE: Public storefront vendor directory
        Route::get('{slug}', [VendorController::class, 'show']); // DONE: Public storefront vendor shop details & products
    });

    // Customer Upgrade & Store Following
    Route::middleware(['auth:sanctum', 'banned'])->prefix('vendor')->group(function () {
        Route::post('apply', [VendorController::class, 'apply']); // DONE: apply as vendor
    });

    Route::middleware(['auth:sanctum', 'banned', 'throttle:api'])->group(function () {
        Route::get('following-vendors', [CustomerFollowerController::class, 'index']); // DONE: Paginated customer followed stores
        Route::get('following-vendors/ids', [CustomerFollowerController::class, 'ids']); // DONE: Cached followed vendor UUIDs
        Route::post('vendors/{vendorUuid}/follow', [CustomerFollowerController::class, 'toggle']); // DONE: Toggle follow & notify vendor
        Route::delete('following-vendors/{vendorUuid}', [CustomerFollowerController::class, 'destroy']); // DONE: Unfollow store
    });

    // Compliance & Read-Only Shop Routes (Accessible when pending / suspended / rejected)
    // KYC documents and the shop profile legal data stay with the owner.
    Route::middleware(['auth:sanctum', 'vendor.auth', 'vendor.owner', 'banned'])->prefix('vendor')->group(function () {
        Route::get('profile', [VendorController::class, 'profile']); // DONE: get vendor profile

        Route::get('documents', [VendorController::class, 'documents']); // DONE: list KYC documents
        Route::post('documents', [VendorController::class, 'uploadDocument']); // DONE: upload KYC document
        Route::delete('documents/{document}', [VendorController::class, 'destroyDocument']); // DONE: delete KYC document
    });

    // Authenticated Vendor Management (Scoped to Active Vendor)
    Route::middleware(['auth:sanctum', 'vendor', 'banned'])->prefix('vendor')->group(function () {
        // The dashboard reports orders, revenue and top products, so it belongs to
        // the order desk — a catalogue-only or inventory-only grant cannot see it.
        Route::get('dashboard', [VendorDashboardController::class, 'index'])->middleware('vendor.permission:orders.view,orders.manage'); // DONE: vendor dashboard stats
        Route::get('wishlist-products', [VendorWishlistController::class, 'index'])->middleware('vendor.permission:products.view,products.manage'); // DONE: wishlisted products & demand insights for vendor
        // Store growth and marketing stay with the owner.
        Route::get('followers', [VendorFollowerController::class, 'index'])->middleware('vendor.owner'); // DONE: store followers & growth metrics for vendor

        // The shop's own administration stays with the owner (`vendor.owner`).
        Route::put('profile', [VendorController::class, 'updateProfile'])->middleware('vendor.owner'); // DONE: update shop profile

        Route::get('settings', [VendorSettingsController::class, 'index'])->middleware('vendor.owner'); // DONE: get vendor settings
        Route::post('settings', [VendorSettingsController::class, 'update'])->middleware('vendor.owner'); // DONE: update vendor settings

        Route::get('bank-accounts', [VendorBankAccountController::class, 'index'])->middleware('vendor.owner'); // DONE: list payout accounts
        Route::post('bank-accounts', [VendorBankAccountController::class, 'store'])->middleware('vendor.owner'); // DONE: add payout account
        Route::put('bank-accounts/{bankAccount}', [VendorBankAccountController::class, 'update'])->middleware('vendor.owner'); // DONE: update payout account
        Route::post('bank-accounts/{bankAccount}/default', [VendorBankAccountController::class, 'setDefault'])->middleware('vendor.owner'); // DONE: set default payout account
        Route::delete('bank-accounts/{bankAccount}', [VendorBankAccountController::class, 'destroy'])->middleware('vendor.owner'); // DONE: delete payout account

        Route::get('addresses', [VendorAddressController::class, 'index'])->middleware('vendor.owner'); // DONE: list shop addresses
        Route::post('addresses', [VendorAddressController::class, 'store'])->middleware('vendor.owner'); // DONE: add shop address
        Route::put('addresses/{address}', [VendorAddressController::class, 'update'])->middleware('vendor.owner'); // DONE: update shop address
        Route::post('addresses/{address}/default', [VendorAddressController::class, 'setDefault'])->middleware('vendor.owner'); // DONE: set default shop address
        Route::delete('addresses/{address}', [VendorAddressController::class, 'destroy'])->middleware('vendor.owner'); // DONE: delete shop address

        Route::get('staff/invitations', [VendorStaffController::class, 'invitations'])->middleware('vendor.owner'); // DONE: list pending staff invitations
        Route::post('staff/invitations', [VendorStaffController::class, 'invite'])->middleware('vendor.owner'); // DONE: invite a staff member by email
        Route::delete('staff/invitations/{invitation}', [VendorStaffController::class, 'revokeInvitation'])->middleware('vendor.owner'); // P3.1: cancel a pending invite so the emailed link dies
        Route::get('staff', [VendorStaffController::class, 'index'])->middleware('vendor.owner'); // DONE: list shop staff
        Route::post('staff', [VendorStaffController::class, 'store'])->middleware('vendor.owner'); // DONE: invite/add shop staff
        Route::put('staff/{staff}', [VendorStaffController::class, 'update'])->middleware('vendor.owner'); // DONE: update staff role
        Route::post('staff/{staff}/toggle-status', [VendorStaffController::class, 'toggleStatus'])->middleware('vendor.owner'); // DONE: toggle staff status
        Route::delete('staff/{staff}', [VendorStaffController::class, 'destroy'])->middleware('vendor.owner'); // DONE: remove shop staff
    });

    // Admin-Facing Vendor Moderation & Management
    Route::middleware(['auth:sanctum', 'admin', 'banned'])->prefix('admin')->group(function () {
        Route::prefix('vendors')->middleware('permission:vendors.view')->group(function () {
            Route::get('/', [VendorManageController::class, 'index']); // DONE: list vendors for admin
            Route::get('stats', [VendorManageController::class, 'stats']); // DONE: vendor stats
            Route::get('pending', [VendorManageController::class, 'pending']); // DONE: pending vendors
            Route::get('trashed', [VendorManageController::class, 'trashed']); // DONE: trashed vendors
            Route::get('documents', [VendorManageController::class, 'documents']); // DONE: vendor documents
            // Route::post('/', [VendorManageController::class, 'store'])->middleware('permission:vendors.create'); // DONE: create vendor
            Route::post('/store', [VendorManageController::class, 'store'])->middleware('permission:vendors.create'); // DONE: create vendor
            Route::get('{uuid}', [VendorManageController::class, 'show']); // DONE: Vendor details
            Route::get('{uuid}/products', [VendorManageController::class, 'products']); // DONE: Paginated & searchable vendor store products
            Route::get('{uuid}/followers', [VendorManageController::class, 'followers']); // DONE: Paginated & searchable vendor store followers
            Route::delete('{uuid}', [VendorManageController::class, 'destroy'])->middleware('permission:vendors.manage'); // DONE: vendor delete
            Route::post('{uuid}/restore', [VendorManageController::class, 'restore'])->middleware('permission:vendors.manage'); // DONE: vendor restore
            Route::delete('{uuid}/force', [VendorManageController::class, 'forceDelete'])->middleware('permission:vendors.manage'); // DONE: vendor force delete
            Route::put('{uuid}/commission', [VendorManageController::class, 'updateCommission'])->middleware('permission:vendors.manage'); // DONE: vendor commission update
            Route::post('{uuid}/approve', [VendorManageController::class, 'approve'])->middleware('permission:vendors.approve'); // DONE: approve vendor
            Route::post('{uuid}/reject', [VendorManageController::class, 'reject'])->middleware('permission:vendors.approve'); // DONE: reject vendor
            Route::post('{uuid}/suspend', [VendorManageController::class, 'suspend'])->middleware('permission:vendors.manage'); // DONE: suspend vendor
            Route::post('{uuid}/pending', [VendorManageController::class, 'makePending'])->middleware('permission:vendors.manage'); // DONE: make pending vendor
            Route::post('documents/{document}/verify', [VendorManageController::class, 'verifyDocument'])->middleware('permission:vendors.manage'); // DONE: verify vendor document
            Route::post('documents/{document}/reject', [VendorManageController::class, 'rejectDocument'])->middleware('permission:vendors.manage'); // DONE: reject vendor document
        });

        // Admin Store Followers Monitor
        Route::get('vendor-followers', [AdminVendorFollowerController::class, 'index'])->middleware('permission:vendors.view'); // DONE: Global admin store followers monitor
        Route::post('vendor-followers/{uuid}/notify', [AdminVendorFollowerController::class, 'notifyCustomer'])->middleware('permission:notifications.send'); // DONE: Notify store follower (app + email)
        Route::delete('vendor-followers/{uuid}', [AdminVendorFollowerController::class, 'destroy'])->middleware('permission:vendors.manage'); // DONE: Remove follow record & resync count
    });
});

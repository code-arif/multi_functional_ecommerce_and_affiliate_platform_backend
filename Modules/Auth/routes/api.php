<?php

use Illuminate\Support\Facades\Route;

use Modules\Auth\Http\Controllers\AccountPrivacyController;
use Modules\Auth\Http\Controllers\AuthController;
use Modules\Auth\Http\Controllers\AdminPassLessAuthController;
use Modules\Auth\Http\Controllers\VendorPassLessAuthController;
use Modules\Auth\Http\Controllers\AddressController;
use Modules\Auth\Http\Controllers\OtpController;
use Modules\Auth\Http\Controllers\PasswordResetController;
use Modules\Auth\Http\Controllers\EmailVerificationController;
use Modules\Auth\Http\Controllers\DeviceController;
use Modules\Auth\Http\Controllers\TwoFactorController;

/*
|--------------------------------------------------------------------------
| Auth Module API Routes
|
| Prefix: api/v1/auth
|--------------------------------------------------------------------------
*/

// Public Auth Routes (no authentication required)
// Rate-limited to prevent brute force attacks
Route::group(['prefix' => 'v1'], function () {

    Route::prefix('auth')->middleware('throttle:auth')->group(function () {
        // Registration & Login
        Route::post('/user/register', [AuthController::class, 'register']); // DONE: User registration
        Route::post('/user/login', [AuthController::class, 'login']); // DONE: User Login
        Route::post('/vendor/register', [AuthController::class, 'vendorRegister']); // DONE: Self-service vendor registration (customer-front)

        // Password-based admin login
        Route::post('admin/login', [AuthController::class, 'adminLogin']); // DONE: Admin login (password based)

        // Password-based vendor login
        Route::post('vendor/login', [AuthController::class, 'vendorLogin']); // DONE: Vendor Login (password based)

        // Passwordless admin login (OTP-based)
        Route::post('admin/otp/send', [AdminPassLessAuthController::class, 'adminOtpSend']); // DONE: OTP Send (only for admin)
        Route::post('admin/otp/verify', [AdminPassLessAuthController::class, 'adminOtpVerify']); // DONE: OTP Verify (only for admin)

        // Passwordless vendor login (OTP-based)
        Route::post('vendor/otp/send', [VendorPassLessAuthController::class, 'vendorOtpSend']); // DONE: OTP Send (only for vendor)
        Route::post('vendor/otp/verify', [VendorPassLessAuthController::class, 'vendorOtpVerify']); // DONE: OTP Verify (only for vendor)

        // Password Reset
        Route::post('password/forgot', [PasswordResetController::class, 'forgot']);
        Route::post('password/reset',  [PasswordResetController::class, 'reset']);

        // OTP (no auth required for password reset flow)
        Route::post('otp/send', [OtpController::class, 'send']);
        Route::post('otp/verify', [OtpController::class, 'verify']);
    });

    // ─── Authenticated User Routes ──────────────────────────────────
    Route::middleware(['auth:sanctum', 'banned'])->group(function () {
        // Auth — Profile & Session
        Route::post('auth/logout',         [AuthController::class, 'logout']); // DONE: User logout
        Route::post('auth/logout-all',     [AuthController::class, 'logoutAll']);
        Route::get('auth/me',              [AuthController::class, 'me']); // DONE: Get authenticated user profile
        Route::put('auth/profile',         [AuthController::class, 'updateProfile']);
        Route::post('auth/avatar',         [AuthController::class, 'updateAvatar']);

        // P7 privacy: export everything we hold, or erase the account
        Route::get('auth/data-export', [AccountPrivacyController::class, 'export']);
        Route::delete('auth/account',  [AccountPrivacyController::class, 'destroy']);

        // Email Verification
        Route::post('auth/email/verify/send', [EmailVerificationController::class, 'sendVerification']);
        Route::post('auth/email/verify',      [EmailVerificationController::class, 'verify']);
        Route::get('auth/email/status',       [EmailVerificationController::class, 'status']);

        // Password Change
        Route::post('auth/password/change', [PasswordResetController::class, 'change']);

        // Device Management
        Route::get('auth/devices',                [DeviceController::class, 'index']);
        Route::delete('auth/devices',             [DeviceController::class, 'revokeAll']);
        Route::post('auth/devices/{device}/trust', [DeviceController::class, 'trust']);
        Route::delete('auth/devices/{device}',    [DeviceController::class, 'destroy']);

        // Two-factor: enrol, confirm, and the step-up challenge the money routes ask for
        Route::get('auth/2fa/status',     [TwoFactorController::class, 'status']);
        Route::post('auth/2fa/enrol',     [TwoFactorController::class, 'enrol']);
        // A code is worth guessing: five wrong ones a minute, then wait.
        Route::post('auth/2fa/confirm',   [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor');
        Route::post('auth/2fa/challenge', [TwoFactorController::class, 'challenge'])->middleware('throttle:two-factor');
        Route::delete('auth/2fa',         [TwoFactorController::class, 'disable']);

        // Addresses
        Route::apiResource('addresses', AddressController::class);
    });
});

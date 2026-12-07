<?php

use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\AdminNotificationController;
use Modules\Notifications\Http\Controllers\NotificationController;
use Modules\Notifications\Http\Controllers\NotificationPreferenceController;

/*
|--------------------------------------------------------------------------
| Notifications Module API Routes
| Prefix: api/v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->middleware('auth:sanctum')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::delete('notifications/{id}', [NotificationController::class, 'destroy']);
    Route::delete('notifications', [NotificationController::class, 'destroyAll']);

    // P5: per-category SMS / push opt-in
    Route::get('notifications/preferences', [NotificationPreferenceController::class, 'index']);
    Route::put('notifications/preferences', [NotificationPreferenceController::class, 'update']);
});

Route::prefix('v1/admin/notifications')
    ->middleware(['auth:sanctum', 'admin', 'banned'])
    ->group(function () {
        Route::get('dispatches', [AdminNotificationController::class, 'index'])
            ->middleware('permission:notifications.view');
        Route::post('send', [AdminNotificationController::class, 'send'])
            ->middleware('permission:notifications.send');
        Route::delete('dispatches/{uuid}', [AdminNotificationController::class, 'destroy'])
            ->middleware('permission:notifications.manage');
    });

<?php

use Illuminate\Support\Facades\Route;
use Modules\Finance\Http\Controllers\VendorFinanceController;
use Modules\Finance\Http\Controllers\AdminFinanceController;

/*
|--------------------------------------------------------------------------
| Vendor Finance Routes
|--------------------------------------------------------------------------
*/
// Money is the owner's: staff accounts never see the shop's wallet or payouts.
Route::middleware(['auth:sanctum', 'vendor', 'vendor.owner', 'banned'])->prefix('vendor/finance')->group(function () {
    Route::get('wallet',           [VendorFinanceController::class, 'wallet']);
    Route::get('transactions',     [VendorFinanceController::class, 'transactions']);
    Route::get('commissions',      [VendorFinanceController::class, 'commissions']);
    // Asking for money to leave the wallet is a step-up action too.
    Route::post('payouts',         [VendorFinanceController::class, 'requestPayout'])->middleware('twofactor');
    Route::get('payouts',          [VendorFinanceController::class, 'payouts']);
    Route::get('settlements',      [VendorFinanceController::class, 'settlements']);
    Route::get('cod-collections',  [VendorFinanceController::class, 'codCollections']); // DONE
});

/*
|--------------------------------------------------------------------------
| Admin Finance Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'admin', 'banned'])
    ->prefix('admin')
    ->group(function () {

        Route::prefix('finance')->group(function () {
            // Commissions
            Route::get('commissions',                [AdminFinanceController::class, 'commissions'])
                ->middleware('permission:finance.view');
            Route::post('commissions/{commission}/approve', [AdminFinanceController::class, 'approveCommission'])
                ->middleware(['permission:finance.manage', 'twofactor']);

            // Payouts
            Route::get('payouts',                    [AdminFinanceController::class, 'payouts'])
                ->middleware('permission:finance.view');
            Route::get('payouts/summary',            [AdminFinanceController::class, 'payoutSummary'])
                ->middleware('permission:finance.view');
            Route::post('payouts/{payout}/approve',    [AdminFinanceController::class, 'approvePayout'])
                ->middleware(['permission:finance.manage', 'twofactor']);
            Route::post('payouts/{payout}/reject',     [AdminFinanceController::class, 'rejectPayout'])
                ->middleware(['permission:finance.manage', 'twofactor']);
            Route::post('payouts/{payout}/complete',   [AdminFinanceController::class, 'completePayout'])
                ->middleware(['permission:finance.manage', 'twofactor']);

            // Settlements
            Route::get('settlements',                [AdminFinanceController::class, 'settlements'])
                ->middleware('permission:finance.view');
            Route::post('settlements/generate',       [AdminFinanceController::class, 'generateSettlement'])
                ->middleware(['permission:finance.manage', 'twofactor']);
            Route::post('settlements/{settlement}/finalize', [AdminFinanceController::class, 'finalizeSettlement'])
                ->middleware(['permission:finance.manage', 'twofactor']);

            // COD Collections & Remittance
            Route::get('cod-collections',                            [AdminFinanceController::class, 'codCollections'])
                ->middleware('permission:finance.view'); // DONE
            Route::post('cod-collections/{codCollection}/remit',     [AdminFinanceController::class, 'remitCod'])
                ->middleware(['permission:finance.manage', 'twofactor']); // DONE
            Route::post('cod-collections/{codCollection}/settle',    [AdminFinanceController::class, 'settleCod'])
                ->middleware(['permission:finance.manage', 'twofactor']); // DONE

            // Settlement reconciliation (T9)
            Route::get('reconciliation-runs',        [AdminFinanceController::class, 'reconciliationRuns'])
                ->middleware('permission:finance.view');
            Route::get('reconciliation-runs/{run:uuid}', [AdminFinanceController::class, 'reconciliationRun'])
                ->middleware('permission:finance.view');
            Route::get('reconciliation-mismatches',  [AdminFinanceController::class, 'reconciliationMismatches'])
                ->middleware('permission:finance.view');
            Route::post('reconciliation-mismatches/{mismatch:uuid}/resolve', [AdminFinanceController::class, 'resolveReconciliationMismatch'])
                ->middleware(['permission:finance.manage', 'twofactor']);
        });
    });

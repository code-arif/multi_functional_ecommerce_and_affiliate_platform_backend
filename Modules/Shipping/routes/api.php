<?php

use Illuminate\Support\Facades\Route;

use Modules\Shipping\Http\Controllers\CourierController;
use Modules\Shipping\Http\Controllers\CourierWebhookController;
use Modules\Shipping\Http\Controllers\ZoneController;
use Modules\Shipping\Http\Controllers\RateController;
use Modules\Shipping\Http\Controllers\ShipmentController;
use Modules\Shipping\Http\Controllers\PickupController;

/*
|--------------------------------------------------------------------------
| Shipping Module API Routes
|--------------------------------------------------------------------------
*/

// ─── Public Routes ──────────────────────────────────────────────
Route::prefix('shipping')->middleware('throttle:api')->group(function () {

    // Track a shipment by its tracking number (no auth required)
    Route::get('track/{trackingNumber}', [ShipmentController::class, 'trackByNumber']);

    // Find available shipping rates for a destination
    Route::get('rates/find', [RateController::class, 'findRates']);

    // List active couriers (unauthenticated)
    Route::get('couriers', [CourierController::class, 'index']);
    Route::get('couriers/{courier}', [CourierController::class, 'show']);

    // Courier shipment callbacks (P4.3) — public because the courier has no
    // session; the HMAC signature over the raw body is the authentication.
    Route::post('webhook/{courier}', [CourierWebhookController::class, 'handle'])
        ->where('courier', '[a-z0-9_]+');
});

// ─── Customer Routes ────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'banned'])
    ->prefix('shipping')
    ->group(function () {
        // Customer confirms receipt with the delivery code (P4.2 proof of delivery)
        Route::post('shipments/{shipment}/confirm-delivery', [ShipmentController::class, 'confirmDelivery']);
        // Buyer asks for a fresh code when the first was missed or has expired
        Route::post('shipments/{shipment}/resend-delivery-code', [ShipmentController::class, 'resendDeliveryCode']);
    });

// ─── Admin Routes ───────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'admin', 'banned'])
    ->prefix('admin/shipping')
    ->group(function () {

        // Couriers
        Route::get('couriers', [CourierController::class, 'index'])
            ->middleware('permission:shipping.view'); // DONE: Admin couriers list & filter dropdowns (CouriersPage, ShipmentsPage, PickupsPage, RatesPage)
        Route::post('couriers', [CourierController::class, 'store'])
            ->middleware('permission:shipping.manage'); // DONE: Admin create courier (CouriersPage)
        Route::get('couriers/{courier}', [CourierController::class, 'show'])
            ->middleware('permission:shipping.view');
        Route::put('couriers/{courier}', [CourierController::class, 'update'])
            ->middleware('permission:shipping.manage'); // DONE: Admin update courier (CouriersPage)
        Route::delete('couriers/{courier}', [CourierController::class, 'destroy'])
            ->middleware('permission:shipping.manage'); // DONE: Admin delete courier (CouriersPage)

        // Zones (individual routes for granular permission control)
        Route::get('zones', [ZoneController::class, 'index'])
            ->middleware('permission:shipping.view'); // DONE: Admin zones list & filter options (ZonesPage, RatesPage)
        Route::post('zones', [ZoneController::class, 'store'])
            ->middleware('permission:shipping.manage'); // DONE: Admin create shipping zone (ZonesPage)
        Route::get('zones/{zone}', [ZoneController::class, 'show'])
            ->middleware('permission:shipping.view');
        Route::put('zones/{zone}', [ZoneController::class, 'update'])
            ->middleware('permission:shipping.manage'); // DONE: Admin update shipping zone (ZonesPage)
        Route::delete('zones/{zone}', [ZoneController::class, 'destroy'])
            ->middleware('permission:shipping.manage'); // DONE: Admin delete shipping zone (ZonesPage)

        // Rates
        Route::get('rates', [RateController::class, 'index'])
            ->middleware('permission:shipping.view'); // DONE: Admin shipping rates list & calculator options (RatesPage)
        Route::post('rates', [RateController::class, 'store'])
            ->middleware('permission:shipping.manage'); // DONE: Admin create shipping rate (RatesPage)
        Route::get('rates/{rate}', [RateController::class, 'show'])
            ->middleware('permission:shipping.view');
        Route::put('rates/{rate}', [RateController::class, 'update'])
            ->middleware('permission:shipping.manage'); // DONE: Admin update shipping rate (RatesPage)
        Route::delete('rates/{rate}', [RateController::class, 'destroy'])
            ->middleware('permission:shipping.manage'); // DONE: Admin delete shipping rate (RatesPage)
        Route::post('rates/calculate', [RateController::class, 'calculate'])
            ->middleware('permission:shipping.view'); // DONE: Admin live shipping rate calculator (RatesPage)

        // Shipments & SLA Summary
        Route::get('summary', [ShipmentController::class, 'summary'])
            ->middleware('permission:shipping.view'); // DONE: Admin shipping & pickup SLA summary KPIs (ShipmentsPage, PickupsPage)
        Route::get('shipments', [ShipmentController::class, 'index'])
            ->middleware('permission:shipping.view'); // DONE: Admin shipments monitor list & filters (ShipmentsPage)
        Route::post('shipments', [ShipmentController::class, 'store'])
            ->middleware('permission:shipping.manage'); // DONE: Admin create shipment from order (ShipmentsPage)
        Route::post('shipments/bulk-status', [ShipmentController::class, 'bulkStatus'])
            ->middleware('permission:shipping.manage'); // DONE: Admin bulk shipment status update (ShipmentsPage)
        Route::get('shipments/{shipment}', [ShipmentController::class, 'show'])
            ->middleware('permission:shipping.view'); // DONE: Admin shipment detail & tracking timeline (ShipmentsPage)
        Route::post('shipments/{shipment}/status', [ShipmentController::class, 'updateStatus'])
            ->middleware('permission:shipping.manage'); // DONE: Admin update shipment status (ShipmentsPage)
        Route::post('shipments/{shipment}/confirm-delivery', [ShipmentController::class, 'adminConfirmDelivery'])
            ->middleware('permission:shipping.manage'); // P4.2: audited proof-of-delivery override
        Route::post('shipments/{shipment}/assign-courier', [ShipmentController::class, 'assignCourier'])
            ->middleware('permission:shipping.manage'); // DONE: Admin assign courier & tracking (ShipmentsPage)

        // Printable documents (P4.5) — generated from order_packages
        Route::get('shipments/{shipment}/awb', [ShipmentController::class, 'awb'])
            ->middleware('permission:shipping.view');
        Route::get('shipments/{shipment}/packing-slip', [ShipmentController::class, 'packingSlip'])
            ->middleware('permission:shipping.view');

        // Pickup Requests (admin view)
        Route::get('pickups', [PickupController::class, 'adminIndex'])
            ->middleware('permission:shipping.view'); // DONE: Admin vendor pickup queue & filters (PickupsPage)
        Route::post('pickups/{pickup}/schedule', [PickupController::class, 'schedule'])
            ->middleware('permission:shipping.manage'); // DONE: Admin schedule vendor pickup (PickupsPage)
        Route::post('pickups/{pickup}/picked-up', [PickupController::class, 'markPickedUp'])
            ->middleware('permission:shipping.manage'); // DONE: Admin mark pickup collected (PickupsPage)
    });

// ─── Vendor Routes ──────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'vendor', 'banned'])
    ->prefix('vendor/shipping')
    ->group(function () {

        // Active Couriers (for vendor assignment & pickup selection)
        Route::get('couriers', [CourierController::class, 'index'])->middleware('vendor.permission:shipping.view,shipping.manage'); // DONE: Vendor active couriers list (ShippingPage, PickupsPage)

        // Vendor Shipping SLA Summary
        Route::get('summary', [ShipmentController::class, 'vendorSummary'])->middleware('vendor.permission:shipping.view,shipping.manage'); // DONE: Vendor shipping & pickup KPIs (ShippingPage, PickupsPage)

        // Shipments (vendor's own — auto-scoped by vendor_id)
        Route::get('shipments', [ShipmentController::class, 'vendorIndex'])->middleware('vendor.permission:shipping.view,shipping.manage'); // DONE: Vendor shipments list & filters (ShippingPage)
        Route::post('shipments', [ShipmentController::class, 'vendorStore'])->middleware('vendor.permission:shipping.manage'); // DONE: Vendor create shipment for own order (ShippingPage)
        Route::get('shipments/{shipment}', [ShipmentController::class, 'vendorShow'])->middleware('vendor.permission:shipping.view,shipping.manage'); // DONE: Vendor shipment details & timeline (ShippingPage)
        Route::post('shipments/{shipment}/status', [ShipmentController::class, 'vendorUpdateStatus'])->middleware('vendor.permission:shipping.manage'); // DONE: Vendor update shipment status (ShippingPage)
        Route::post('shipments/{shipment}/assign-courier', [ShipmentController::class, 'vendorAssignCourier'])->middleware('vendor.permission:shipping.manage'); // DONE: Vendor assign courier & tracking (ShippingPage)

        // Printable documents (P4.5) — package-scoped AWB and packing slip
        Route::get('shipments/{shipment}/awb', [ShipmentController::class, 'vendorAwb'])->middleware('vendor.permission:shipping.view,shipping.manage');
        Route::get('shipments/{shipment}/packing-slip', [ShipmentController::class, 'vendorPackingSlip'])->middleware('vendor.permission:shipping.view,shipping.manage');

        // Tracking (vendor scoped)
        Route::get('shipments/{shipment}/tracking', [ShipmentController::class, 'vendorTracking'])->middleware('vendor.permission:shipping.view,shipping.manage');

        // Pickup Requests (vendor's own)
        Route::get('pickups', [PickupController::class, 'index'])->middleware('vendor.permission:shipping.view,shipping.manage'); // DONE: Vendor pickup requests list & filters (PickupsPage)
        Route::post('pickups', [PickupController::class, 'store'])->middleware('vendor.permission:shipping.manage'); // DONE: Vendor request courier pickup (PickupsPage)
        Route::post('pickups/{pickup}/cancel', [PickupController::class, 'cancel'])->middleware('vendor.permission:shipping.manage'); // DONE: Vendor cancel pending pickup (PickupsPage)
    });

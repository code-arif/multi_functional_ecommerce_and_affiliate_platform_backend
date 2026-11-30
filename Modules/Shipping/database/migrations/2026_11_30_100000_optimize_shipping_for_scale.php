<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->index('carrier_tracking_code', 'shipments_carrier_tracking_idx');
            $table->index(['status', 'created_at'], 'shipments_status_created_idx');
            $table->index(['vendor_id', 'status', 'created_at'], 'shipments_vendor_status_created_idx');
            $table->index(['courier_id', 'status', 'created_at'], 'shipments_courier_status_created_idx');
            $table->index(['status', 'delivered_at'], 'shipments_status_delivered_idx');
            $table->index(['order_id', 'vendor_id'], 'shipments_order_vendor_idx');
        });

        Schema::table('pickup_requests', function (Blueprint $table) {
            $table->index(['status', 'pickup_date'], 'pickups_status_date_idx');
            $table->index(['vendor_id', 'status', 'created_at'], 'pickups_vendor_status_created_idx');
            $table->index(['courier_id', 'status', 'pickup_date'], 'pickups_courier_status_date_idx');
        });

        Schema::table('shipping_rates', function (Blueprint $table) {
            $table->index(['is_active', 'shipping_zone_id', 'method'], 'rates_active_zone_method_idx');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex('shipments_carrier_tracking_idx');
            $table->dropIndex('shipments_status_created_idx');
            $table->dropIndex('shipments_vendor_status_created_idx');
            $table->dropIndex('shipments_courier_status_created_idx');
            $table->dropIndex('shipments_status_delivered_idx');
            $table->dropIndex('shipments_order_vendor_idx');
        });

        Schema::table('pickup_requests', function (Blueprint $table) {
            $table->dropIndex('pickups_status_date_idx');
            $table->dropIndex('pickups_vendor_status_created_idx');
            $table->dropIndex('pickups_courier_status_date_idx');
        });

        Schema::table('shipping_rates', function (Blueprint $table) {
            $table->dropIndex('rates_active_zone_method_idx');
        });
    }
};

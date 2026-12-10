<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (! Schema::hasColumn('shipments', 'warehouse_id')) {
                $table->unsignedBigInteger('warehouse_id')->nullable()->after('vendor_id')->index();
            }
            if (! Schema::hasColumn('shipments', 'order_package_id')) {
                $table->unsignedBigInteger('order_package_id')->nullable()->after('order_id')->index();
            }
        });

        Schema::table('pickup_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('pickup_requests', 'warehouse_id')) {
                $table->unsignedBigInteger('warehouse_id')->nullable()->after('vendor_id')->index();
            }
        });

        if (! Schema::hasTable('pickup_request_orders')) {
            Schema::create('pickup_request_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('pickup_request_id')->constrained('pickup_requests')->cascadeOnDelete();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('order_package_id')->nullable()->index();
                $table->timestamps();

                $table->unique(['pickup_request_id', 'order_id'], 'pickup_request_order_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pickup_request_orders');

        Schema::table('pickup_requests', function (Blueprint $table) {
            if (Schema::hasColumn('pickup_requests', 'warehouse_id')) {
                $table->dropIndex(['warehouse_id']);
                $table->dropColumn('warehouse_id');
            }
        });

        Schema::table('shipments', function (Blueprint $table) {
            if (Schema::hasColumn('shipments', 'order_package_id')) {
                $table->dropIndex(['order_package_id']);
                $table->dropColumn('order_package_id');
            }
            if (Schema::hasColumn('shipments', 'warehouse_id')) {
                $table->dropIndex(['warehouse_id']);
                $table->dropColumn('warehouse_id');
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->index(['user_id', 'created_at'], 'orders_user_created_idx');
                $table->index(['vendor_id', 'status', 'created_at'], 'orders_vendor_status_created_idx');
                $table->index(['status', 'confirm_deadline_at'], 'orders_status_confirm_sla_idx');
                $table->index(['status', 'ship_deadline_at'], 'orders_status_ship_sla_idx');
                $table->index(['payment_status', 'status', 'created_at'], 'orders_payment_status_created_idx');
            });
        }

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->index(['order_id', 'vendor_id'], 'order_items_order_vendor_idx');
                $table->index(['product_id'], 'order_items_product_idx');
            });
        }

        if (Schema::hasTable('coupon_usages')) {
            Schema::table('coupon_usages', function (Blueprint $table) {
                if (! Schema::hasColumn('coupon_usages', 'group_id')) {
                    $table->uuid('group_id')->nullable()->after('order_id')->index('coupon_usages_group_idx');
                }
                $table->index(['coupon_id', 'user_id'], 'coupon_usages_coupon_user_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex('orders_user_created_idx');
                $table->dropIndex('orders_vendor_status_created_idx');
                $table->dropIndex('orders_status_confirm_sla_idx');
                $table->dropIndex('orders_status_ship_sla_idx');
                $table->dropIndex('orders_payment_status_created_idx');
            });
        }

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropIndex('order_items_order_vendor_idx');
                $table->dropIndex('order_items_product_idx');
            });
        }

        if (Schema::hasTable('coupon_usages')) {
            Schema::table('coupon_usages', function (Blueprint $table) {
                $table->dropIndex('coupon_usages_coupon_user_idx');
                if (Schema::hasColumn('coupon_usages', 'group_id')) {
                    $table->dropIndex('coupon_usages_group_idx');
                    $table->dropColumn('group_id');
                }
            });
        }
    }
};

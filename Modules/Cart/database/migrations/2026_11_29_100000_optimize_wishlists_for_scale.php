<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wishlists', function (Blueprint $table) {
            $table->index(['user_id', 'created_at', 'id'], 'wishlists_user_created_idx');
            $table->index(['product_id', 'created_at'], 'wishlists_product_created_idx');
        });

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'wishlist_count')) {
                $table->unsignedInteger('wishlist_count')->default(0)->after('total_sold');
            }
            $table->index(['vendor_id', 'wishlist_count'], 'products_vendor_wishlist_idx');
        });

        // Backfill wishlist counts cleanly for any existing wishlisted rows
        $counts = DB::table('wishlists')
            ->selectRaw('product_id, COUNT(*) as cnt')
            ->groupBy('product_id')
            ->pluck('cnt', 'product_id');

        foreach ($counts as $productId => $cnt) {
            DB::table('products')
                ->where('id', $productId)
                ->update(['wishlist_count' => (int) $cnt]);
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_vendor_wishlist_idx');
            if (Schema::hasColumn('products', 'wishlist_count')) {
                $table->dropColumn('wishlist_count');
            }
        });

        Schema::table('wishlists', function (Blueprint $table) {
            $table->dropIndex('wishlists_user_created_idx');
            $table->dropIndex('wishlists_product_created_idx');
        });
    }
};

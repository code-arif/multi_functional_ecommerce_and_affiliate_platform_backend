<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One review per customer per product per purchase.
 *
 * The original index was `unique(product_id, user_id, order_id)`, but `order_id` is
 * nullable and SQL treats NULLs as distinct — so a customer could post unlimited
 * reviews with no order attached, which is exactly the review that needed a guard.
 * `order_key` is the non-nullable form of the same value (0 for "no order") and the
 * unique index sits on that instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('order_key')->default(0)->after('order_id');
        });

        DB::table('reviews')->update([
            'order_key' => DB::raw('COALESCE(order_id, 0)'),
        ]);

        // Fail loudly rather than silently dropping reviews if the data already
        // contains duplicates the new index cannot hold.
        $duplicates = DB::table('reviews')
            ->selectRaw('product_id, user_id, order_key, COUNT(*) as c')
            ->groupBy('product_id', 'user_id', 'order_key')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'reviews contains ' . $duplicates->count() . ' duplicate (product, user, order) group(s); '
                . 'merge them before running this migration.'
            );
        }

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropUnique('reviews_product_id_user_id_order_id_unique');
            $table->unique(['product_id', 'user_id', 'order_key'], 'reviews_product_user_order_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropUnique('reviews_product_user_order_key_unique');
            $table->unique(['product_id', 'user_id', 'order_id'], 'reviews_product_id_user_id_order_id_unique');
            $table->dropColumn('order_key');
        });
    }
};

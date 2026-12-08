<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flash_sale_reservations') || Schema::hasColumn('flash_sale_reservations', 'released_quantity')) {
            return;
        }

        Schema::table('flash_sale_reservations', function (Blueprint $table) {
            // The order line this claim became: lets a partial return give back
            // only the units on that line instead of the whole order.
            $table->foreignId('order_item_id')
                ->nullable()
                ->after('order_id')
                ->constrained('order_items')
                ->nullOnDelete();

            // Units already given back. A reservation is only `released` once
            // this reaches `quantity`, so partial returns stay auditable.
            $table->unsignedInteger('released_quantity')->default(0)->after('quantity');

            $table->index(['order_id', 'status']);
            $table->index(['order_item_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('flash_sale_reservations', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'status']);
            $table->dropIndex(['order_item_id', 'status']);
            $table->dropConstrainedForeignId('order_item_id');
            $table->dropColumn('released_quantity');
        });
    }
};

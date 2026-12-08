<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flash_sale_reservations') || Schema::hasColumn('flash_sale_reservations', 'cart_item_id')) {
            return;
        }

        Schema::table('flash_sale_reservations', function (Blueprint $table) {
            $table->foreignId('cart_item_id')
                ->nullable()
                ->after('user_id')
                ->constrained('cart_items')
                ->nullOnDelete();

            $table->index(['cart_item_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('flash_sale_reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cart_item_id');
        });
    }
};

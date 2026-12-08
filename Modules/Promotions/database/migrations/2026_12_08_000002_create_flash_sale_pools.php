<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flash_sale_items')) {
            Schema::create('flash_sale_items', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                // Null = the pool applies to the product, not one specific variant.
                $table->unsignedBigInteger('variant_id')->nullable();
                $table->decimal('sale_price', 12, 2)->nullable();
                $table->unsignedInteger('stock_pool')->default(0);
                $table->unsignedInteger('sold_count')->default(0);
                $table->unsignedInteger('per_user_limit')->default(1);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['promotion_id', 'product_id', 'variant_id'], 'flash_sale_items_pool_unique');
                $table->index(['promotion_id', 'is_active']);
                $table->index('product_id');
            });
        }

        if (! Schema::hasTable('flash_sale_reservations')) {
            Schema::create('flash_sale_reservations', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('flash_sale_item_id')->constrained('flash_sale_items')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('quantity');
                // reserved → consumed (order placed) | released (cart abandoned/refunded)
                $table->string('status', 20)->default('reserved');
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();

                $table->index(['flash_sale_item_id', 'status']);
                $table->index(['user_id', 'flash_sale_item_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('flash_sale_reservations');
        Schema::dropIfExists('flash_sale_items');
    }
};

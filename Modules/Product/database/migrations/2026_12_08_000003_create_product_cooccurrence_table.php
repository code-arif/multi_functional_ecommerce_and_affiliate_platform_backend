<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_cooccurrence')) {
            return;
        }

        Schema::create('product_cooccurrence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('related_product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('score', 12, 4)->default(0);
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'related_product_id'], 'product_cooccurrence_pair_unique');
            $table->index(['product_id', 'score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_cooccurrence');
    }
};

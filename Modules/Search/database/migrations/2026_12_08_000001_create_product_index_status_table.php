<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_index_status')) {
            return;
        }

        Schema::create('product_index_status', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->timestamp('indexed_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'indexed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_index_status');
    }
};

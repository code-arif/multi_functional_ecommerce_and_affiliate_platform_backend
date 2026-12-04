<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tax rate data, replacing the hardcoded country map in CheckoutService.
 *
 * `rate` is stored as a fraction (0.0500 = 5%), matching the arithmetic the code
 * already uses (`subtotal * rate`). `country` holds an ISO-3166 alpha-2 code —
 * GB for the United Kingdom, not the colloquial "UK" — and a null scope column
 * means "applies to any value", which is how platform-wide defaults will resolve.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tax_classes')) {
            Schema::create('tax_classes', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('name', 100);
                $table->string('code', 50)->unique();
                $table->boolean('is_default')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('tax_rates')) {
            Schema::create('tax_rates', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('tax_class_id')->constrained('tax_classes')->cascadeOnDelete();

                // Scope. All nullable: a null column matches anything at that level.
                $table->string('country', 2)->nullable();
                $table->string('state', 100)->nullable();
                $table->string('city', 100)->nullable();
                $table->unsignedBigInteger('category_id')->nullable();

                $table->decimal('rate', 8, 4);
                $table->boolean('is_inclusive')->default(false);
                $table->unsignedInteger('priority')->default(0);
                $table->date('effective_from')->nullable();
                $table->date('effective_to')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['country', 'state', 'city', 'priority'], 'tax_rates_scope_index');
                $table->index('category_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('tax_classes');
    }
};

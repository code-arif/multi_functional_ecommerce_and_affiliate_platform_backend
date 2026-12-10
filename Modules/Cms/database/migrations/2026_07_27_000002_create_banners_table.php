<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('banners')) {
            Schema::create('banners', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('title', 200);
                $table->string('subtitle', 500)->nullable();
                $table->text('description')->nullable();
                $table->string('badge', 100)->nullable();
                $table->string('price_note', 150)->nullable();
                $table->string('image');
                $table->string('mobile_image')->nullable();
                $table->string('link', 500)->nullable();
                $table->string('button_text', 100)->nullable();
                $table->string('position', 60)->default('hero_slider');
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index('position');
                $table->index('is_active');
                $table->index(['position', 'is_active', 'sort_order']);
            });
        } else {
            Schema::table('banners', function (Blueprint $table) {
                if (! Schema::hasColumn('banners', 'description')) {
                    $table->text('description')->nullable()->after('subtitle');
                }
                if (! Schema::hasColumn('banners', 'badge')) {
                    $table->string('badge', 100)->nullable()->after('description');
                }
                if (! Schema::hasColumn('banners', 'price_note')) {
                    $table->string('price_note', 150)->nullable()->after('badge');
                }
                if (! Schema::hasColumn('banners', 'button_text')) {
                    $table->string('button_text', 100)->nullable()->after('link');
                }
                if (! Schema::hasColumn('banners', 'ends_at')) {
                    $table->timestamp('ends_at')->nullable()->after('starts_at');
                }
                if (Schema::hasColumn('banners', 'position')) {
                    $table->string('position', 60)->default('hero_slider')->change();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('banners');
    }
};

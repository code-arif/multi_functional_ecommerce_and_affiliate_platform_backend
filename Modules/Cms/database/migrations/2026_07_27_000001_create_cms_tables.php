<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cms_pages')) {
            Schema::create('cms_pages', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('title', 200);
                $table->string('slug', 200)->unique();
                $table->longText('content')->nullable();
                $table->string('excerpt', 500)->nullable();
                $table->string('meta_title', 100)->nullable();
                $table->string('meta_description', 255)->nullable();
                $table->string('meta_keywords', 255)->nullable();
                $table->string('og_image')->nullable();
                $table->string('template', 50)->default('default');
                $table->boolean('is_published')->default(false);
                $table->timestamp('published_at')->nullable();
                $table->integer('order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->index('slug');
                $table->index('is_published');
                $table->index('template');
            });
        } else {
            Schema::table('cms_pages', function (Blueprint $table) {
                if (! Schema::hasColumn('cms_pages', 'title')) {
                    $table->string('title', 200)->after('uuid');
                }
                if (! Schema::hasColumn('cms_pages', 'slug')) {
                    $table->string('slug', 200)->unique()->after('title');
                }
                if (! Schema::hasColumn('cms_pages', 'content')) {
                    $table->longText('content')->nullable()->after('slug');
                }
                if (! Schema::hasColumn('cms_pages', 'excerpt')) {
                    $table->string('excerpt', 500)->nullable()->after('content');
                }
                if (! Schema::hasColumn('cms_pages', 'meta_title')) {
                    $table->string('meta_title', 100)->nullable()->after('excerpt');
                }
                if (! Schema::hasColumn('cms_pages', 'meta_description')) {
                    $table->string('meta_description', 255)->nullable()->after('meta_title');
                }
                if (! Schema::hasColumn('cms_pages', 'meta_keywords')) {
                    $table->string('meta_keywords', 255)->nullable()->after('meta_description');
                }
                if (! Schema::hasColumn('cms_pages', 'og_image')) {
                    $table->string('og_image')->nullable()->after('meta_keywords');
                }
                if (! Schema::hasColumn('cms_pages', 'template')) {
                    $table->string('template', 50)->default('default')->after('og_image');
                }
                if (! Schema::hasColumn('cms_pages', 'is_published')) {
                    $table->boolean('is_published')->default(false)->after('template');
                }
                if (! Schema::hasColumn('cms_pages', 'published_at')) {
                    $table->timestamp('published_at')->nullable()->after('is_published');
                }
                if (! Schema::hasColumn('cms_pages', 'order')) {
                    $table->integer('order')->default(0)->after('published_at');
                }
                if (! Schema::hasColumn('cms_pages', 'deleted_at')) {
                    $table->softDeletes();
                }
            });
        }

        if (! Schema::hasTable('cms_blocks')) {
            Schema::create('cms_blocks', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('name');
                $table->string('slug')->unique();
                $table->enum('type', ['html', 'markdown', 'image', 'slider'])->default('html');
                $table->longText('content')->nullable();
                $table->json('data')->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->index('slug');
                $table->index('type');
                $table->index('is_active');
            });
        }

        if (! Schema::hasTable('cms_menus')) {
            Schema::create('cms_menus', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('name');
                $table->string('slug')->unique();
                $table->enum('location', ['header', 'footer', 'sidebar', 'mobile'])->default('header');
                $table->json('items')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->softDeletes();

                $table->index('location');
                $table->index('is_active');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_menus');
        Schema::dropIfExists('cms_blocks');
        Schema::dropIfExists('cms_pages');
    }
};

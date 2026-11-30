<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('banners') && Schema::hasColumn('banners', 'position')) {
            Schema::table('banners', function (Blueprint $table) {
                $table->string('position', 60)->default('hero_slider')->change();
            });
        }
    }

    public function down(): void
    {
        // Keep VARCHAR(60) on rollback to avoid truncating extended CMS banner positions
    }
};

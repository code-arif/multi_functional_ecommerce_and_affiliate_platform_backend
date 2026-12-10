<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vendors', 'followers_count')) {
            Schema::table('vendors', function (Blueprint $table) {
                $table->unsignedBigInteger('followers_count')->default(0)->after('total_withdrawn');
                $table->index('followers_count');
            });
        }

        Schema::create('vendor_followers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->boolean('notify_new_products')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'vendor_id'], 'vendor_followers_user_vendor_unique');
            $table->index(['vendor_id', 'created_at'], 'vendor_followers_vendor_created_idx');
            $table->index(['user_id', 'created_at'], 'vendor_followers_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_followers');

        if (Schema::hasColumn('vendors', 'followers_count')) {
            Schema::table('vendors', function (Blueprint $table) {
                $table->dropIndex(['followers_count']);
                $table->dropColumn('followers_count');
            });
        }
    }
};

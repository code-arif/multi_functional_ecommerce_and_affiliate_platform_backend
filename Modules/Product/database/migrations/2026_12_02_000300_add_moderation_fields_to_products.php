<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `products.status` was created as enum('active','inactive','draft') and only widened
     * to VARCHAR on MySQL via a raw ALTER. SQLite therefore still enforced a CHECK that
     * rejects the moderation states ('pending_review', 'rejected').
     *
     * `->change()` is portable: MySQL alters the column, SQLite rebuilds the table.
     */
    public function up(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->string('status', 20)->default('draft')->change();

            if (! Schema::hasColumn('products', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('published_at');
            }
            if (! Schema::hasColumn('products', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('submitted_at');
            }
            if (! Schema::hasColumn('products', 'reviewed_by')) {
                $table->unsignedBigInteger('reviewed_by')->nullable()->after('reviewed_at');
            }
            if (! Schema::hasColumn('products', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('reviewed_by');
            }
        });

        // Legacy rows written through the old admin endpoint used 'pending'; fold them in.
        DB::table('products')->where('status', 'pending')->update(['status' => 'pending_review']);
    }

    public function down(): void
    {
        // Intentionally irreversible: narrowing back to the original enum would reject rows
        // that already hold the moderation states.
    }
};

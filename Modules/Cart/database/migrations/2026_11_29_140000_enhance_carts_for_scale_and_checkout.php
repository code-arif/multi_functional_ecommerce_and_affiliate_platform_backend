<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            if (! Schema::hasColumn('carts', 'coupon_code')) {
                $table->string('coupon_code', 64)->nullable()->after('coupon_id');
            }
            if (! Schema::hasColumn('carts', 'notes')) {
                $table->text('notes')->nullable()->after('discount_amount');
            }
            if (! Schema::hasColumn('carts', 'last_activity_at')) {
                $table->timestamp('last_activity_at')->nullable()->after('expires_at');
            }

            $table->index(['user_id', 'last_activity_at'], 'carts_user_activity_idx');
            $table->index(['session_id', 'last_activity_at'], 'carts_session_activity_idx');
            $table->index('last_activity_at', 'carts_last_activity_idx');
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            $table->dropIndex('carts_user_activity_idx');
            $table->dropIndex('carts_session_activity_idx');
            $table->dropIndex('carts_last_activity_idx');

            $cols = array_filter(['coupon_code', 'notes', 'last_activity_at'], fn ($c) => Schema::hasColumn('carts', $c));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};

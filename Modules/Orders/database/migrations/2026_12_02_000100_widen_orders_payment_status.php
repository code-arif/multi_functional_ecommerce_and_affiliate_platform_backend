<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `payment_status` was created as a native enum, which SQLite materialises as a
     * CHECK constraint. The payment, refund and COD pipelines write states the original
     * enum never listed ('unpaid', 'partially_refunded', 'cancelled'), so a fresh SQLite
     * database rejected perfectly valid orders.
     *
     * A plain `->change()` is used instead of `ALTER TABLE ... MODIFY` so the same
     * migration is correct on every driver: MySQL alters the column, SQLite rebuilds
     * the table and carries its indexes across.
     */
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_status', 40)->default('pending')->change();
        });
    }

    /**
     * Intentionally irreversible: narrowing back to the enum would reject rows that
     * already hold the newer payment states.
     */
    public function down(): void
    {
        //
    }
};

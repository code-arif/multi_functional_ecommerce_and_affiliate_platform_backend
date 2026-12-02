<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `actor_type` was created as a native enum, which SQLite materialises as a CHECK
     * constraint. Courier/webhook driven order transitions write actor types the enum
     * never listed (e.g. 'courier'), so the status history insert failed and the whole
     * order-status sync was rolled back inside the shipment sync's try/catch.
     *
     * `->change()` keeps this portable: MySQL alters the enum to VARCHAR, SQLite rebuilds
     * the table and re-applies its indexes.
     */
    public function up(): void
    {
        if (! Schema::hasTable('order_status_histories')) {
            return;
        }

        Schema::table('order_status_histories', function (Blueprint $table) {
            $table->string('actor_type', 30)->default('system')->change();
        });
    }

    public function down(): void
    {
        // Intentionally irreversible: existing rows may hold actor types outside the old enum.
    }
};

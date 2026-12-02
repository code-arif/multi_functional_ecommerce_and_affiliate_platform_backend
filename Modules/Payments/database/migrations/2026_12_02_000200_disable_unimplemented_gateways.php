<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * bKash, Nagad and SSLCommerz are seeded with `requires_online_action = true` but have
     * no driver registered in PaymentService, so checkout could offer a method that can
     * never capture money. Seeded defaults already ship inactive; existing databases may
     * still hold an activated row, so force them off here.
     */
    public function up(): void
    {
        if (! Schema::hasTable('payment_gateways')) {
            return;
        }

        DB::table('payment_gateways')
            ->whereIn('code', ['bkash', 'nagad', 'sslcommerz'])
            ->update([
                'is_active' => false,
                'is_default' => false,
                'updated_at' => now(),
            ]);
    }

    /**
     * Intentionally not reversible: re-enabling these gateways would expose payment
     * methods that cannot collect money.
     */
    public function down(): void
    {
        //
    }
};

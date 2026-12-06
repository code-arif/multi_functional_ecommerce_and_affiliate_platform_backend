<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1 T12 — acceptance gate for online gateways.
 *
 * `is_active` alone says an admin switched a gateway on. It does not say anyone
 * ever took a payment through it, so an untested live gateway could be offered
 * to customers and fail at capture time. `acceptance_tested_at` records the
 * moment a real (sandbox) transaction was confirmed end to end, and a live
 * online gateway without it is not sellable.
 *
 * Nullable on purpose: offline methods (COD, manual transfer) never need it, and
 * existing rows stay exactly as usable as they are today until an admin records
 * a test.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_gateways', 'acceptance_tested_at')) {
            Schema::table('payment_gateways', function (Blueprint $table) {
                $table->timestamp('acceptance_tested_at')->nullable()->after('mode');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_gateways', 'acceptance_tested_at')) {
            Schema::table('payment_gateways', function (Blueprint $table) {
                $table->dropColumn('acceptance_tested_at');
            });
        }
    }
};

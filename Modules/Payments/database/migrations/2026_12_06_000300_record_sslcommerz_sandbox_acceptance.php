<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SSLCommerz was accepted in sandbox on 2026-12-05: a real payment settled from a
 * live IPN and the replay was idempotent (docs/DEVELOPMENT_PROGRESS.md §3.22).
 *
 * That run happened before `acceptance_tested_at` existed, so the row would look
 * untested and the gateway would silently lose sellability the moment an admin
 * switched it to live. Record the state that is already true instead of asking
 * someone to pretend to test it again.
 *
 * Only rows that have no evidence are touched; a gateway an admin has since
 * signed off (or deliberately withdrawn) is left alone.
 */
return new class extends Migration
{
    private const ACCEPTED_AT = '2026-12-05 12:00:00';

    public function up(): void
    {
        DB::table('payment_gateways')
            ->where('code', 'sslcommerz')
            ->whereNull('acceptance_tested_at')
            ->update(['acceptance_tested_at' => self::ACCEPTED_AT]);
    }

    public function down(): void
    {
        DB::table('payment_gateways')
            ->where('code', 'sslcommerz')
            ->where('acceptance_tested_at', self::ACCEPTED_AT)
            ->update(['acceptance_tested_at' => null]);
    }
};

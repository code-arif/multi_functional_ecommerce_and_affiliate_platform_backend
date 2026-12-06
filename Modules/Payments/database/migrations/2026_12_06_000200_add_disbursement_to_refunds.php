<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1 T13 — manual refund disbursement references.
 *
 * An online refund is provable: the provider returns a refund transaction id.
 * A COD or bank-transfer refund leaves the platform as cash or a bank transfer,
 * and without a recorded method and reference nothing ties the completed refund
 * row to money that actually left. These columns close that gap for the manual
 * path only; gateway refunds keep using `refund_transaction_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            if (! Schema::hasColumn('refunds', 'disbursement_method')) {
                $table->string('disbursement_method', 30)->nullable()->after('status');
            }
            if (! Schema::hasColumn('refunds', 'disbursement_reference')) {
                $table->string('disbursement_reference', 120)->nullable()->after('disbursement_method');
            }
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            if (Schema::hasColumn('refunds', 'disbursement_reference')) {
                $table->dropColumn('disbursement_reference');
            }
            if (Schema::hasColumn('refunds', 'disbursement_method')) {
                $table->dropColumn('disbursement_method');
            }
        });
    }
};

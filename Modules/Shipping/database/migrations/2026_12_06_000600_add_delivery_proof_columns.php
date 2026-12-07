<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P4.2 — Proof of delivery.
 *
 * A shipment carries the customer delivery OTP (hashed) issued when the parcel
 * goes out for delivery; the order carries the resulting proof so commission is
 * only released on a delivery the customer actually acknowledged (or an admin
 * explicitly overrode, with the reason recorded).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('delivery_otp_hash', 64)->nullable();
            $table->timestamp('delivery_otp_sent_at')->nullable();
            $table->timestamp('delivery_otp_expires_at')->nullable();
            $table->unsignedTinyInteger('delivery_otp_attempts')->default(0);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('delivery_proof', 20)->nullable()->index();
            $table->timestamp('delivery_proof_at')->nullable();
            $table->foreignId('delivery_proof_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('delivery_proof_note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_proof_by');
            $table->dropColumn(['delivery_proof', 'delivery_proof_at', 'delivery_proof_note']);
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn([
                'delivery_otp_hash',
                'delivery_otp_sent_at',
                'delivery_otp_expires_at',
                'delivery_otp_attempts',
            ]);
        });
    }
};

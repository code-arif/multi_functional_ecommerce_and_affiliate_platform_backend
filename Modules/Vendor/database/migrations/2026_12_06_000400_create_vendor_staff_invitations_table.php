<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_staff_invitations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();

            $table->string('email');
            $table->string('role', 50)->default('staff');
            $table->json('permissions')->nullable();

            // Only the hash is stored: the plaintext token exists in the invite email.
            $table->string('token_hash', 64)->unique();

            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One invitation per email per shop; re-inviting refreshes that row.
            $table->unique(['vendor_id', 'email']);
            $table->index(['vendor_id', 'accepted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_staff_invitations');
    }
};

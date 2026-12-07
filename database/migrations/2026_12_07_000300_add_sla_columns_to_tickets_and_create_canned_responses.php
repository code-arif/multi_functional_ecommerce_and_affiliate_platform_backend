<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            // First-response clock: set on creation from the priority, stopped by
            // the first admin reply, flagged by support:check-sla when it lapses.
            $table->timestamp('first_response_due_at')->nullable()->after('assigned_to');
            $table->timestamp('first_responded_at')->nullable()->after('first_response_due_at');
            $table->timestamp('sla_breached_at')->nullable()->after('first_responded_at');
        });

        Schema::create('canned_responses', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->string('category')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canned_responses');

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn(['first_response_due_at', 'first_responded_at', 'sla_breached_at']);
        });
    }
};

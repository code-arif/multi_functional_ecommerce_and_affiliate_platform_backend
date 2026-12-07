<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courier_webhook_events')) {
            return;
        }

        Schema::create('courier_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('courier_id')->constrained('couriers')->cascadeOnDelete();
            $table->string('event_id', 191);
            $table->string('event_type', 100)->nullable();
            $table->boolean('signature_valid')->default(false);
            $table->json('payload')->nullable();
            $table->string('status', 30)->default('received'); // received|processed|ignored|duplicate|failed
            $table->foreignId('shipment_id')->nullable()->constrained('shipments')->nullOnDelete();
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            // Replaying the same provider event never applies a second state change.
            $table->unique(['courier_id', 'event_id']);
            $table->index(['status', 'created_at']);
            $table->index('shipment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_webhook_events');
    }
};

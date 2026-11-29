<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recipient_group', 32)->default('user'); // user, vendor, admins
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('context', 64)->default('general'); // general, wishlist_outreach, wishlist_vendor_alert, wishlist_admin_alert
            $table->string('channel', 32)->default('in_app'); // in_app, email, both
            $table->string('type', 64)->default('system');
            $table->string('title');
            $table->text('message');
            $table->string('action_url')->nullable();
            $table->boolean('in_app_sent')->default(false);
            $table->boolean('email_sent')->default(false);
            $table->string('status', 32)->default('dispatched'); // dispatched, partial, failed
            $table->text('error_message')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['context', 'created_at']);
            $table->index(['channel', 'created_at']);
            $table->index(['recipient_id', 'created_at']);
            $table->index(['product_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
    }
};

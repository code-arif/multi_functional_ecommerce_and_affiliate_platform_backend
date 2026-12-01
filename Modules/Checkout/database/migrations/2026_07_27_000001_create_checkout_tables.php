<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('checkout_idempotency_keys')) {
            Schema::create('checkout_idempotency_keys', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('idempotency_key', 120);
                $table->string('request_hash', 64)->nullable();
                $table->string('cart_uuid', 64)->nullable();
                $table->string('group_id', 64)->nullable();
                $table->string('status', 32)->default('processing'); // processing, completed, failed
                $table->unsignedSmallInteger('response_status')->default(201);
                $table->longText('response_payload')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'idempotency_key'], 'checkout_user_idempotency_unique');
                $table->index(['status', 'expires_at']);
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'payment_fee')) {
                    $table->decimal('payment_fee', 12, 2)->default(0)->after('tax_amount');
                }
                if (! Schema::hasColumn('orders', 'idempotency_key')) {
                    $table->string('idempotency_key', 120)->nullable()->index()->after('tracking_token');
                }
            });

            if (DB::getDriverName() !== 'sqlite') {
                try {
                    DB::statement("ALTER TABLE orders MODIFY payment_method VARCHAR(50) NOT NULL DEFAULT 'cod'");
                } catch (\Throwable) {
                    // Ignore if driver or column already widened
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_idempotency_keys');
    }
};

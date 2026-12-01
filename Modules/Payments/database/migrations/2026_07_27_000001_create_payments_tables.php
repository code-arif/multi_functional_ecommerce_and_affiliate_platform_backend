<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payments')) {
            Schema::create('payments', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('order_id')
                    ->constrained('orders')
                    ->cascadeOnDelete();
                $table->string('payment_method', 50)->default('cod');
                $table->string('payment_status', 40)->default('pending');
                $table->string('gateway', 50)->default('cod');
                $table->string('status', 40)->default('pending');
                $table->string('transaction_id')->nullable()->unique();
                $table->decimal('amount', 12, 2);
                $table->decimal('fee', 12, 2)->default(0);
                $table->decimal('net', 12, 2)->default(0);
                $table->string('currency', 10)->default('BDT');
                $table->json('gateway_response')->nullable();
                $table->string('payment_method_details')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();

                $table->index('order_id');
                $table->index('gateway');
                $table->index('status');
                $table->index('payment_status');
            });
        }

        if (! Schema::hasTable('payment_gateways')) {
            Schema::create('payment_gateways', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('code', 50)->unique();       // cod, stripe, sslcommerz, bkash, nagad, bank_transfer
                $table->string('driver', 50)->default('manual'); // cod, stripe, sslcommerz, bkash, nagad, manual
                $table->string('name', 120);
                $table->string('category', 30)->default('online'); // cod, online, manual
                $table->text('description')->nullable();
                $table->text('instructions')->nullable();
                $table->string('icon', 50)->nullable();
                $table->string('mode', 20)->default('sandbox'); // sandbox | live
                $table->boolean('is_active')->default(false);
                $table->boolean('is_default')->default(false);
                $table->boolean('requires_online_action')->default(true);
                $table->string('fee_type', 20)->default('none'); // none | fixed | percentage
                $table->decimal('fee_amount', 12, 2)->default(0);
                $table->decimal('min_order_amount', 12, 2)->nullable();
                $table->decimal('max_order_amount', 12, 2)->nullable();
                $table->json('supported_currencies')->nullable();
                $table->longText('credentials')->nullable(); // encrypted JSON
                $table->json('config')->nullable();          // public non-secret metadata
                $table->json('settings')->nullable();        // operational rules (COD inspection, partial payment, etc.)
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['is_active', 'sort_order']);
                $table->index('category');
            });
        }

        if (! Schema::hasTable('transactions')) {
            Schema::create('transactions', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('payment_id')
                    ->constrained('payments')
                    ->cascadeOnDelete();
                $table->foreignId('order_id')
                    ->constrained('orders')
                    ->cascadeOnDelete();
                $table->string('transaction_id')->nullable();
                $table->string('type', 30); // payment, refund, chargeback, adjustment
                $table->decimal('amount', 12, 2);
                $table->decimal('fee', 12, 2)->default(0);
                $table->decimal('net', 12, 2)->default(0);
                $table->string('currency', 10)->default('BDT');
                $table->string('status', 30)->default('pending');
                $table->json('gateway_response')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['payment_id', 'type']);
                $table->index('order_id');
                $table->index('transaction_id');
            });
        }

        if (! Schema::hasTable('refunds')) {
            Schema::create('refunds', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('payment_id')
                    ->constrained('payments')
                    ->cascadeOnDelete();
                $table->foreignId('order_id')
                    ->constrained('orders')
                    ->cascadeOnDelete();
                $table->string('refund_transaction_id')->nullable();
                $table->decimal('amount', 12, 2);
                $table->decimal('fee', 12, 2)->default(0);
                $table->string('currency', 10)->default('BDT');
                $table->text('reason')->nullable();
                $table->string('status', 30)->default('pending');
                $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('processed_at')->nullable();
                $table->json('gateway_response')->nullable();
                $table->timestamps();

                $table->index(['payment_id', 'status']);
                $table->index('order_id');
            });
        }

        if (! Schema::hasTable('payment_methods')) {
            Schema::create('payment_methods', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->string('gateway', 50);
                $table->string('gateway_method_id', 100);
                $table->string('type', 50)->nullable();
                $table->string('label', 100)->nullable();
                $table->json('details')->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->index(['user_id', 'gateway']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('payment_gateways');
        Schema::dropIfExists('payments');
    }
};

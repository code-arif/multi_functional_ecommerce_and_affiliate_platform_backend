<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('return_requests')) {
            Schema::create('return_requests', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('rma_number', 40)->unique();
                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->unsignedBigInteger('warehouse_id')->nullable()->index();
                $table->string('status', 32)->default('requested')->index();
                $table->string('reason_code', 80);
                $table->text('reason_details')->nullable();
                $table->json('evidence_images')->nullable();
                $table->string('resolution_type', 30)->default('refund'); // refund, store_credit, replacement
                $table->decimal('refund_amount', 12, 2)->default(0);
                $table->decimal('refunded_amount', 12, 2)->default(0);
                $table->unsignedBigInteger('return_shipment_id')->nullable()->index();
                $table->string('return_tracking_number', 100)->nullable();
                $table->text('vendor_notes')->nullable();
                $table->text('admin_notes')->nullable();
                $table->text('qc_notes')->nullable();
                $table->foreignId('inspected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('received_at')->nullable();
                $table->timestamp('inspected_at')->nullable();
                $table->timestamp('refunded_at')->nullable();
                $table->timestamp('disputed_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['vendor_id', 'status']);
                $table->index(['user_id', 'status']);
                $table->index(['order_id', 'status']);
            });
        }

        if (! Schema::hasTable('return_items')) {
            Schema::create('return_items', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('return_request_id')->constrained('return_requests')->cascadeOnDelete();
                $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
                $table->unsignedInteger('quantity');
                $table->string('condition_reported', 60)->nullable();
                $table->string('qc_outcome', 30)->default('pending'); // pending, restockable, damaged, missing
                $table->unsignedInteger('restocked_quantity')->default(0);
                $table->decimal('unit_refund_amount', 12, 2)->default(0);
                $table->timestamps();

                $table->index(['return_request_id', 'qc_outcome']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('return_items');
        Schema::dropIfExists('return_requests');
    }
};

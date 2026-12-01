<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            if (! Schema::hasColumn('commissions', 'reversed_amount')) {
                $table->decimal('reversed_amount', 15, 2)->default(0)->after('commission_amount');
            }
            if (! Schema::hasColumn('commissions', 'reversed_at')) {
                $table->timestamp('reversed_at')->nullable()->after('approved_at');
            }
            if (! Schema::hasColumn('commissions', 'reversal_notes')) {
                $table->text('reversal_notes')->nullable()->after('reversed_at');
            }
            if (! Schema::hasColumn('commissions', 'return_request_id')) {
                $table->unsignedBigInteger('return_request_id')->nullable()->after('order_id')->index();
            }
        });

        if (! Schema::hasTable('cod_collections')) {
            Schema::create('cod_collections', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->unsignedBigInteger('shipment_id')->nullable()->index();
                $table->unsignedBigInteger('courier_id')->nullable()->index();
                $table->decimal('expected_amount', 12, 2)->default(0);
                $table->decimal('collected_amount', 12, 2)->default(0);
                $table->decimal('courier_fee', 12, 2)->default(0);
                $table->decimal('net_remittable_amount', 12, 2)->default(0);
                $table->string('settlement_status', 32)->default('pending')->index();
                // pending | collected_by_courier | remitted_to_platform | settled_to_vendor | refund_adjusted
                $table->timestamp('collected_at')->nullable();
                $table->timestamp('courier_remitted_at')->nullable();
                $table->timestamp('vendor_settled_at')->nullable();
                $table->string('reference_code', 100)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['vendor_id', 'settlement_status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cod_collections');

        Schema::table('commissions', function (Blueprint $table) {
            foreach (['return_request_id', 'reversal_notes', 'reversed_at', 'reversed_amount'] as $col) {
                if (Schema::hasColumn('commissions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

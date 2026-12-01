<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            if (DB::getDriverName() !== 'sqlite') {
                try {
                    DB::statement("ALTER TABLE orders MODIFY status VARCHAR(50) NOT NULL DEFAULT 'pending'");
                } catch (\Throwable) {
                    // Ignore if already string
                }
            }

            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'confirm_deadline_at')) {
                    $table->timestamp('confirm_deadline_at')->nullable()->index()->after('confirmed_at');
                }
                if (! Schema::hasColumn('orders', 'ship_deadline_at')) {
                    $table->timestamp('ship_deadline_at')->nullable()->index()->after('confirm_deadline_at');
                }
                if (! Schema::hasColumn('orders', 'sla_breached_at')) {
                    $table->timestamp('sla_breached_at')->nullable()->index()->after('ship_deadline_at');
                }
                if (! Schema::hasColumn('orders', 'packed_at')) {
                    $table->timestamp('packed_at')->nullable()->after('processed_at');
                }
                if (! Schema::hasColumn('orders', 'ready_to_ship_at')) {
                    $table->timestamp('ready_to_ship_at')->nullable()->after('packed_at');
                }
                if (! Schema::hasColumn('orders', 'out_for_delivery_at')) {
                    $table->timestamp('out_for_delivery_at')->nullable()->after('shipped_at');
                }
                if (! Schema::hasColumn('orders', 'failed_delivery_at')) {
                    $table->timestamp('failed_delivery_at')->nullable()->after('delivered_at');
                }
                if (! Schema::hasColumn('orders', 'returned_at')) {
                    $table->timestamp('returned_at')->nullable()->after('failed_delivery_at');
                }
                if (! Schema::hasColumn('orders', 'cancellation_source')) {
                    $table->string('cancellation_source', 30)->nullable()->after('cancel_reason');
                }
            });
        }

        if (! Schema::hasTable('order_packages')) {
            Schema::create('order_packages', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->unsignedBigInteger('warehouse_id')->nullable()->index();
                $table->string('package_number', 40)->unique();
                $table->string('status', 40)->default('pending')->index();
                $table->string('courier_name', 100)->nullable();
                $table->string('tracking_number', 100)->nullable()->index();
                $table->decimal('weight', 8, 2)->nullable();
                $table->json('dimensions')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('packed_at')->nullable();
                $table->timestamp('ready_to_ship_at')->nullable();
                $table->timestamp('shipped_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('label_printed_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                if (! Schema::hasColumn('order_items', 'package_id')) {
                    $table->unsignedBigInteger('package_id')->nullable()->index()->after('warehouse_id');
                }
                if (! Schema::hasColumn('order_items', 'fulfillment_status')) {
                    $table->string('fulfillment_status', 40)->default('pending')->after('subtotal');
                }
                if (! Schema::hasColumn('order_items', 'packed_quantity')) {
                    $table->unsignedInteger('packed_quantity')->default(0)->after('fulfillment_status');
                }
                if (! Schema::hasColumn('order_items', 'shipped_quantity')) {
                    $table->unsignedInteger('shipped_quantity')->default(0)->after('packed_quantity');
                }
                if (! Schema::hasColumn('order_items', 'cancelled_quantity')) {
                    $table->unsignedInteger('cancelled_quantity')->default(0)->after('shipped_quantity');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_packages');
    }
};

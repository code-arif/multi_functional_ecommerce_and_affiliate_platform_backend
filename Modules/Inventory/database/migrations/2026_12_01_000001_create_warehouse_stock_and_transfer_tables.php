<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Upgrade warehouses for multi-owner (vendor + platform hubs) & priority routing
        if (Schema::hasTable('warehouses')) {
            if (DB::getDriverName() !== 'sqlite') {
                try {
                    DB::statement('ALTER TABLE warehouses MODIFY vendor_id BIGINT UNSIGNED NULL');
                } catch (\Throwable) {
                    // Ignore if already nullable
                }
            }

            Schema::table('warehouses', function (Blueprint $table) {
                if (! Schema::hasColumn('warehouses', 'code')) {
                    $table->string('code', 50)->nullable()->index()->after('slug');
                }
                if (! Schema::hasColumn('warehouses', 'fulfillment_type')) {
                    $table->string('fulfillment_type', 32)->default('vendor_warehouse')->index()->after('code');
                }
                if (! Schema::hasColumn('warehouses', 'priority')) {
                    $table->unsignedSmallInteger('priority')->default(1)->after('fulfillment_type');
                }
                if (! Schema::hasColumn('warehouses', 'cutoff_time')) {
                    $table->string('cutoff_time', 10)->nullable()->after('priority');
                }
                if (! Schema::hasColumn('warehouses', 'operating_days')) {
                    $table->json('operating_days')->nullable()->after('cutoff_time');
                }
            });
        }

        // 2. Per-warehouse stock & reservation ledger
        if (! Schema::hasTable('warehouse_stocks')) {
            Schema::create('warehouse_stocks', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('variant_id')->nullable()->index();
                $table->unsignedBigInteger('variant_key')->default(0); // 0 for simple product, variant_id otherwise
                $table->integer('on_hand_quantity')->default(0);
                $table->integer('reserved_quantity')->default(0);
                $table->integer('low_stock_threshold')->default(5);
                $table->string('bin_location', 60)->nullable();
                $table->timestamps();

                $table->unique(['warehouse_id', 'product_id', 'variant_key'], 'wh_stock_unique');
                $table->index(['vendor_id', 'product_id']);
                $table->index(['product_id', 'variant_id']);
            });
        }

        // 3. Inter-warehouse stock transfers
        if (! Schema::hasTable('stock_transfers')) {
            Schema::create('stock_transfers', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('transfer_number', 40)->unique();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->foreignId('from_warehouse_id')->constrained('warehouses')->cascadeOnDelete();
                $table->foreignId('to_warehouse_id')->constrained('warehouses')->cascadeOnDelete();
                $table->string('status', 30)->default('draft')->index(); // draft, in_transit, received, cancelled
                $table->text('notes')->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('received_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('stock_transfer_items')) {
            Schema::create('stock_transfer_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('variant_id')->nullable()->index();
                $table->integer('quantity');
                $table->integer('received_quantity')->default(0);
                $table->timestamps();
            });
        }

        // 4. Widen inventory_logs.type for reservation/release/return audit states
        if (Schema::hasTable('inventory_logs') && DB::getDriverName() !== 'sqlite') {
            try {
                DB::statement("ALTER TABLE inventory_logs MODIFY type VARCHAR(40) NOT NULL DEFAULT 'adjustment'");
            } catch (\Throwable) {
                // Ignore if already widened
            }
        }

        // 5. Link orders & order_items to assigned warehouse & reservation state
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'warehouse_id')) {
                    $table->unsignedBigInteger('warehouse_id')->nullable()->index()->after('vendor_id');
                }
                if (! Schema::hasColumn('orders', 'stock_reservation_status')) {
                    $table->string('stock_reservation_status', 30)->default('none')->after('warehouse_id'); // none, reserved, committed, released
                }
            });
        }

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                if (! Schema::hasColumn('order_items', 'warehouse_id')) {
                    $table->unsignedBigInteger('warehouse_id')->nullable()->index()->after('vendor_id');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('warehouse_stocks');
    }
};

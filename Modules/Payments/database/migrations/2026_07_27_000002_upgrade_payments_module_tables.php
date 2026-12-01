<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                if (! Schema::hasColumn('payments', 'payment_method')) {
                    $table->string('payment_method', 50)->default('cod')->after('order_id');
                }
                if (! Schema::hasColumn('payments', 'payment_status')) {
                    $table->string('payment_status', 40)->default('pending')->after('payment_method');
                }
                if (! Schema::hasColumn('payments', 'fee')) {
                    $table->decimal('fee', 12, 2)->default(0)->after('amount');
                }
                if (! Schema::hasColumn('payments', 'net')) {
                    $table->decimal('net', 12, 2)->default(0)->after('fee');
                }
            });

            if (DB::getDriverName() !== 'sqlite') {
                try {
                    DB::statement("ALTER TABLE payments MODIFY status VARCHAR(40) NOT NULL DEFAULT 'pending'");
                } catch (\Throwable) {
                    // Ignore if already compatible
                }
            }
        }

        if (! Schema::hasTable('payment_gateways')) {
            Schema::create('payment_gateways', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('code', 50)->unique();
                $table->string('driver', 50)->default('manual');
                $table->string('name', 120);
                $table->string('category', 30)->default('online');
                $table->text('description')->nullable();
                $table->text('instructions')->nullable();
                $table->string('icon', 50)->nullable();
                $table->string('mode', 20)->default('sandbox');
                $table->boolean('is_active')->default(false);
                $table->boolean('is_default')->default(false);
                $table->boolean('requires_online_action')->default(true);
                $table->string('fee_type', 20)->default('none');
                $table->decimal('fee_amount', 12, 2)->default(0);
                $table->decimal('min_order_amount', 12, 2)->nullable();
                $table->decimal('max_order_amount', 12, 2)->nullable();
                $table->json('supported_currencies')->nullable();
                $table->longText('credentials')->nullable();
                $table->json('config')->nullable();
                $table->json('settings')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['is_active', 'sort_order']);
                $table->index('category');
            });
        }
    }

    public function down(): void
    {
        // Non-destructive upgrade migration
    }
};

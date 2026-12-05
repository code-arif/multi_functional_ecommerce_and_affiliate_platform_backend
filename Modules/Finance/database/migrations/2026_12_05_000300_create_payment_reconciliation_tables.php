<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T9 — reading a settlement report is only useful if the run that consumed it is
 * auditable. Every import writes one run row plus one row per disagreement, so
 * "we reconciled the 5th and three payments were short" survives the console
 * output scrolling away, and finance can work the exceptions down to zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_reconciliation_runs')) {
            Schema::create('payment_reconciliation_runs', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('provider', 32);
                $table->date('settled_on');
                $table->string('source', 16)->default('csv');
                $table->string('file_name')->nullable();
                $table->unsignedInteger('provider_rows')->default(0);
                $table->unsignedInteger('app_rows')->default(0);
                $table->unsignedInteger('matched_rows')->default(0);
                $table->unsignedInteger('mismatch_count')->default(0);
                // balanced | mismatched | failed
                $table->string('status', 16)->default('balanced');
                $table->text('error')->nullable();
                $table->foreignId('run_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['provider', 'settled_on']);
                $table->index('status');
            });
        }

        if (! Schema::hasTable('payment_reconciliation_mismatches')) {
            Schema::create('payment_reconciliation_mismatches', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('run_id')->constrained('payment_reconciliation_runs')->cascadeOnDelete();
                // missing_in_app | missing_at_provider | amount_mismatch
                // | currency_mismatch | duplicate_provider_row
                $table->string('type', 32);
                $table->string('provider_transaction_id')->nullable();
                $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
                $table->decimal('provider_amount', 15, 2)->nullable();
                $table->decimal('app_amount', 15, 2)->nullable();
                $table->string('provider_currency', 8)->nullable();
                $table->string('app_currency', 8)->nullable();
                $table->json('details')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('resolution_note')->nullable();
                $table->timestamps();

                $table->index(['run_id', 'type']);
                $table->index('provider_transaction_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliation_mismatches');
        Schema::dropIfExists('payment_reconciliation_runs');
    }
};

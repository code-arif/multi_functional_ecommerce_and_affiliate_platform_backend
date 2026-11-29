<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_questions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('asker_name', 120)->nullable();
            $table->text('question');
            $table->text('answer')->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('answered_by_role', 24)->nullable(); // vendor, admin
            $table->timestamp('answered_at')->nullable();
            $table->unsignedInteger('response_seconds')->nullable();
            $table->string('status', 24)->default('pending'); // pending, answered, hidden
            $table->unsignedInteger('helpful_count')->default(0);
            $table->boolean('is_public')->default(true);
            $table->timestamps();
            $table->softDeletes();

            // High-scale composite indexes for millions of Q&A records
            $table->index(['product_id', 'is_public', 'status', 'created_at'], 'pq_product_public_status_idx');
            $table->index(['vendor_id', 'status', 'created_at'], 'pq_vendor_status_created_idx');
            $table->index(['status', 'created_at'], 'pq_status_created_idx');
            $table->index(['answered_by_role', 'answered_at'], 'pq_role_answered_idx');
            $table->index('response_seconds', 'pq_response_seconds_idx');
        });

        Schema::create('product_question_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained('product_questions')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('voter_key', 64);
            $table->timestamps();

            $table->unique(['question_id', 'voter_key'], 'pq_votes_question_voter_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_question_votes');
        Schema::dropIfExists('product_questions');
    }
};

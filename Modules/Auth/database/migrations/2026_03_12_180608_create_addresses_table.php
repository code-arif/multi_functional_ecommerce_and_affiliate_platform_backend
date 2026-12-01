<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('addresses')) {
            Schema::create('addresses', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->string('label')->default('home');
                $table->string('recipient_name');
                $table->string('phone', 20);
                $table->string('email')->nullable();
                $table->text('address_line1');
                $table->text('address_line2')->nullable();
                $table->string('city');
                $table->string('state')->nullable();
                $table->string('postal_code', 20)->nullable();
                $table->string('country')->default('Bangladesh');
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->index('user_id');
                $table->index(['user_id', 'is_default']);
            });
        } else {
            Schema::table('addresses', function (Blueprint $table) {
                if (! Schema::hasColumn('addresses', 'latitude')) {
                    $table->decimal('latitude', 10, 7)->nullable()->after('country');
                }
                if (! Schema::hasColumn('addresses', 'longitude')) {
                    $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('addresses');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sequences')) {
            Schema::create('sequences', function (Blueprint $table) {
                $table->id();
                $table->string('name', 80)->unique();
                $table->unsignedBigInteger('current_value')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};

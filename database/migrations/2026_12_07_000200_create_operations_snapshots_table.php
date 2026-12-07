<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operations_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('captured_on')->unique();
            // The same payload the dashboard renders, frozen for the day.
            $table->json('metrics');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_snapshots');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sync_status', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('sync_key', 100)->unique();
            $table->timestampTz('last_sync_at')->nullable();
            $table->timestampTz('next_sync_at')->nullable();
            $table->string('status', 50)->default('idle');
            $table->integer('total_records')->default(0);
            $table->text('errors')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_status');
    }
};


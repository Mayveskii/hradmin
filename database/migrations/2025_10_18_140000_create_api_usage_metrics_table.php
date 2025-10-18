<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_usage_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('method');
            $table->string('endpoint');
            $table->integer('duration_ms');
            $table->integer('status_code');
            $table->boolean('is_error')->default(false);
            $table->text('error_message')->nullable();
            $table->timestamp('created_at');
            
            $table->index(['created_at', 'method']);
            $table->index(['is_error', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_usage_metrics');
    }
};

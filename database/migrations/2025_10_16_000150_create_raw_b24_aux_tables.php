<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('raw_b24_user')) {
            Schema::create('raw_b24_user', function (Blueprint $table) {
                $table->bigInteger('id')->primary();
                $table->json('data');
                $table->timestamp('updated_at')->index();
            });
        }

        if (!Schema::hasTable('raw_b24_status')) {
            Schema::create('raw_b24_status', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('entity_id')->index();
                $table->string('status_id')->index();
                $table->string('name')->nullable();
                $table->json('data')->nullable();
                $table->timestamp('updated_at')->nullable()->index();
                $table->unique(['entity_id', 'status_id']);
            });
        }

        if (!Schema::hasTable('raw_b24_category')) {
            Schema::create('raw_b24_category', function (Blueprint $table) {
                $table->bigInteger('id')->primary();
                $table->string('name')->nullable();
                $table->json('data')->nullable();
                $table->timestamp('updated_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('raw_b24_category');
        Schema::dropIfExists('raw_b24_status');
        Schema::dropIfExists('raw_b24_user');
    }
};



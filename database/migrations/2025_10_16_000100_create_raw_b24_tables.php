<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('raw_b24_events', function (Blueprint $table) {
            $table->id();
            $table->string('event')->nullable();
            $table->json('payload');
            $table->timestamp('received_at')->index();
        });

        Schema::create('raw_b24_deal', function (Blueprint $table) {
            $table->bigInteger('id')->primary();
            $table->json('data');
            $table->timestamp('updated_at')->index();
        });

        Schema::create('raw_b24_stage', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('deal_id')->index();
            $table->string('stage_id');
            $table->timestampTz('changed_at')->index();
            $table->json('data')->nullable();
        });

        Schema::create('raw_b24_uf', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('deal_id')->index();
            $table->json('data');
            $table->timestamp('updated_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('raw_b24_uf');
        Schema::dropIfExists('raw_b24_stage');
        Schema::dropIfExists('raw_b24_deal');
        Schema::dropIfExists('raw_b24_events');
    }
};



<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('dim_recruiter', function (Blueprint $table) {
            $table->id();
            $table->string('ext_id')->nullable()->unique();
            $table->string('name');
        });

        Schema::create('dim_department', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('dim_source', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('dim_city', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('dim_customer', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('dim_stage_map', function (Blueprint $table) {
            $table->id();
            $table->string('raw_stage')->index();
            $table->string('unified_stage')->index();
            $table->boolean('is_success')->default(false);
            $table->boolean('is_reject')->default(false);
        });

        Schema::create('fact_vacancy', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('vacancy_id')->index();
            $table->date('open_date')->nullable()->index();
            $table->date('close_date')->nullable()->index();
            $table->date('plan_close_date')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('recruiter_id')->nullable();
            $table->foreignId('department_id')->nullable();
            $table->foreignId('source_id')->nullable();
        });

        Schema::create('fact_candidate_stage', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('deal_id')->index();
            $table->string('candidate_id')->nullable();
            $table->string('raw_stage');
            $table->string('unified_stage')->index();
            $table->timestampTz('ts')->index();
            $table->foreignId('recruiter_id')->nullable();
            $table->foreignId('vacancy_pk')->nullable();
            $table->foreignId('department_id')->nullable();
            $table->foreignId('source_id')->nullable();
        });

        Schema::create('fact_planning', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->date('week_start_date')->index();
            $table->foreignId('recruiter_id')->nullable();
            $table->foreignId('department_id')->nullable();
            $table->json('targets_by_stage')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fact_planning');
        Schema::dropIfExists('fact_candidate_stage');
        Schema::dropIfExists('fact_vacancy');
        Schema::dropIfExists('dim_stage_map');
        Schema::dropIfExists('dim_customer');
        Schema::dropIfExists('dim_city');
        Schema::dropIfExists('dim_source');
        Schema::dropIfExists('dim_department');
        Schema::dropIfExists('dim_recruiter');
    }
};



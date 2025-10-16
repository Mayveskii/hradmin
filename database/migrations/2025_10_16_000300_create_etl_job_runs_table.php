<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('etl_job_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('job_name');
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->string('status')->default('running'); // running|success|failed
            $table->integer('rows_processed')->default(0);
            $table->text('error')->nullable();
            $table->index(['job_name', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('etl_job_runs');
    }
};



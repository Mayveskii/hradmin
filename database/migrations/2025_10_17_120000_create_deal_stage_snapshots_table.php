<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('deal_stage_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('deal_id');
            $table->string('stage_id', 100);
            $table->timestampTz('changed_at');
            $table->timestampTz('synced_at')->nullable();
            
            $table->index(['deal_id', 'changed_at']);
            $table->index(['stage_id', 'changed_at']);
            $table->index('synced_at');
            $table->unique(['deal_id', 'changed_at', 'stage_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deal_stage_snapshots');
    }
};


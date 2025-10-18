<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->string('deal_title')->nullable();
            $table->string('deal_phone')->nullable();
            $table->string('deal_email')->nullable();
            $table->integer('assigned_by_id')->nullable();
            $table->integer('category_id')->nullable();
            $table->string('source_description')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropColumn([
                'deal_title',
                'deal_phone', 
                'deal_email',
                'assigned_by_id',
                'category_id',
                'source_description'
            ]);
        });
    }
};

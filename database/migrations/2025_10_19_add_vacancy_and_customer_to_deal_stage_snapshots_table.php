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
            $table->string('vacancy_title')->nullable()->after('deal_title');
            $table->string('customer_name')->nullable()->after('vacancy_title');
            $table->string('uf_crm_selected')->nullable()->after('source_description'); // UF_CRM_1758696624647
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropColumn(['vacancy_title', 'customer_name', 'uf_crm_selected']);
        });
    }
};


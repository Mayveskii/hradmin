<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('dim_stage_map', function (Blueprint $table) {
            if (!Schema::hasColumn('dim_stage_map', 'stage_label')) {
                $table->string('stage_label')->nullable()->index();
            }
            if (!Schema::hasColumn('dim_stage_map', 'category_id')) {
                $table->integer('category_id')->nullable()->index();
            }
            if (!Schema::hasColumn('dim_stage_map', 'stage_order')) {
                $table->integer('stage_order')->nullable()->index();
            }
        });

        // Backfill from raw_b24_status if available
        // Try to parse label and order, and category from codes like C3:NEW -> category_id=3
        DB::unprepared(<<<SQL
UPDATE dim_stage_map m
SET stage_label = COALESCE(m.stage_label, s.data->>'NAME', s.data->>'VALUE')
FROM raw_b24_status s
WHERE s.entity_id = 'DEAL_STAGE' AND s.id = m.raw_stage;
SQL);

        DB::unprepared(<<<SQL
UPDATE dim_stage_map
SET category_id = NULLIF(regexp_replace(raw_stage, '^C([0-9]+):.*$', '\1'), raw_stage)::int
WHERE category_id IS NULL AND raw_stage LIKE 'C%:%';
SQL);

        DB::unprepared(<<<SQL
UPDATE dim_stage_map m
SET stage_order = COALESCE(m.stage_order, NULLIF((s.data->>'STATUS_SORT')::int, 0), NULLIF((s.data->>'SORT')::int, 0))
FROM raw_b24_status s
WHERE s.entity_id = 'DEAL_STAGE' AND s.id = m.raw_stage;
SQL);
    }

    public function down(): void
    {
        Schema::table('dim_stage_map', function (Blueprint $table) {
            if (Schema::hasColumn('dim_stage_map', 'stage_label')) {
                $table->dropColumn('stage_label');
            }
            if (Schema::hasColumn('dim_stage_map', 'category_id')) {
                $table->dropColumn('category_id');
            }
            if (Schema::hasColumn('dim_stage_map', 'stage_order')) {
                $table->dropColumn('stage_order');
            }
        });
    }
};



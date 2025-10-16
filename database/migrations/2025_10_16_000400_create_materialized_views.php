<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<SQL
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_daily_metrics AS
SELECT
    date_trunc('day', ts) AS report_date,
    unified_stage,
    count(*)::bigint AS cnt
FROM fact_candidate_stage
GROUP BY 1,2;
SQL);

        DB::unprepared(<<<SQL
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_weekly_metrics AS
SELECT
    date_trunc('week', ts) AS week_start,
    unified_stage,
    count(*)::bigint AS cnt
FROM fact_candidate_stage
GROUP BY 1,2;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP MATERIALIZED VIEW IF EXISTS mv_weekly_metrics');
        DB::unprepared('DROP MATERIALIZED VIEW IF EXISTS mv_daily_metrics');
    }
};



<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Recreate MV with stage_label/category/order
        DB::unprepared('DROP MATERIALIZED VIEW IF EXISTS mv_daily_metrics');
        DB::unprepared('DROP MATERIALIZED VIEW IF EXISTS mv_weekly_metrics');

        DB::unprepared(<<<SQL
CREATE MATERIALIZED VIEW mv_daily_metrics AS
SELECT
    date_trunc('day', f.ts) AS report_date,
    f.unified_stage,
    COALESCE(m.stage_label, f.unified_stage) AS stage_label,
    m.category_id,
    m.stage_order,
    count(*)::bigint AS cnt
FROM fact_candidate_stage f
LEFT JOIN dim_stage_map m ON m.raw_stage = f.unified_stage
GROUP BY 1,2,3,4,5;
SQL);

        DB::unprepared(<<<SQL
CREATE MATERIALIZED VIEW mv_weekly_metrics AS
SELECT
    date_trunc('week', f.ts) AS week_start,
    f.unified_stage,
    COALESCE(m.stage_label, f.unified_stage) AS stage_label,
    m.category_id,
    m.stage_order,
    count(*)::bigint AS cnt
FROM fact_candidate_stage f
LEFT JOIN dim_stage_map m ON m.raw_stage = f.unified_stage
GROUP BY 1,2,3,4,5;
SQL);

        // Helpful indexes
        DB::unprepared("CREATE INDEX IF NOT EXISTS idx_mv_daily_metrics_date ON mv_daily_metrics(report_date)");
        DB::unprepared("CREATE INDEX IF NOT EXISTS idx_mv_daily_metrics_category ON mv_daily_metrics(category_id, report_date)");
        DB::unprepared("CREATE INDEX IF NOT EXISTS idx_mv_weekly_metrics_week ON mv_weekly_metrics(week_start)");
        DB::unprepared("CREATE INDEX IF NOT EXISTS idx_mv_weekly_metrics_category ON mv_weekly_metrics(category_id, week_start)");
    }

    public function down(): void
    {
        DB::unprepared('DROP MATERIALIZED VIEW IF EXISTS mv_weekly_metrics');
        DB::unprepared('DROP MATERIALIZED VIEW IF EXISTS mv_daily_metrics');
    }
};



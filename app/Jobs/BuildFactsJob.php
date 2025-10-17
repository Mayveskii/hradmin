<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class BuildFactsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        // Инкрементальная простая догрузка: вставляем отсутствующие (в демо — без меток прогресса)
        DB::statement(<<<SQL
INSERT INTO fact_candidate_stage (deal_id, candidate_id, raw_stage, unified_stage, ts, recruiter_id, vacancy_pk, department_id, source_id)
SELECT rs.deal_id::text,
       NULL,
       rs.stage_id,
       COALESCE(m.unified_stage, rs.stage_id),
       rs.changed_at AT TIME ZONE 'UTC',
       NULL,NULL,NULL,NULL
FROM raw_b24_stage rs
LEFT JOIN dim_stage_map m ON m.raw_stage = rs.stage_id
LEFT JOIN fact_candidate_stage f ON f.deal_id = rs.deal_id::text AND f.ts = rs.changed_at AT TIME ZONE 'UTC'
WHERE f.id IS NULL;
SQL);
    }
}



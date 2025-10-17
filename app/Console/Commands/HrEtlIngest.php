<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Jobs\BuildFactsJob;

class HrEtlIngest extends Command
{
    protected $signature = 'hr:etl:ingest {--dry-run : Only show what would run}';
    protected $description = 'Инкрементальная загрузка Bitrix24: deals, stagehistory, users, refs → facts → refresh MVs';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $steps = [
            'deals', 'stagehistory', 'users', 'refs', 'facts', 'refresh_mvs',
        ];

        if ($dry) {
            $this->info('Dry-run. Steps: ' . implode(', ', $steps));
            return self::SUCCESS;
        }

        // Минимальный рабочий: строим факты, затем обновляем витрины
        try {
            dispatch(new BuildFactsJob());
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_daily_metrics');
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_weekly_metrics');
            $this->info('Materialized views refreshed.');
        } catch (\Throwable $e) {
            $this->error('Refresh error: ' . $e->getMessage());
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}



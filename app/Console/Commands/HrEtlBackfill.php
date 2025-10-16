<?php

namespace App\Console\Commands;

use App\Services\Bitrix24Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrEtlBackfill extends Command
{
    protected $signature = 'hr:etl:backfill {--since=} {--limit=500}';
    protected $description = 'Backfill deals and stages from Bitrix24 into raw tables';

    public function handle(Bitrix24Client $client): int
    {
        $since = $this->option('since');

        $start = 0;
        do {
            $resp = $client->listDeals($since ? ['>DATE_MODIFY' => $since] : [], $start);
            $result = $resp['result'] ?? [];
            $next = $resp['next'] ?? null;

            foreach ($result as $deal) {
                DB::table('raw_b24_deal')->upsert([
                    'id' => (int) $deal['ID'],
                    'data' => json_encode($deal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ], ['id'], ['data', 'updated_at']);
            }

            $start = $next ?? null;
        } while ($start !== null);

        $this->info('Backfill completed');
        return self::SUCCESS;
    }
}



<?php

namespace App\Console\Commands;

use App\Services\Bitrix24Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrEtlBackfill extends Command
{
    protected $signature = 'hr:etl:backfill {--since=} {--limit=500}';
    protected $description = 'Backfill deals and stage history from Bitrix24 into raw tables';

    public function handle(Bitrix24Client $client): int
    {
        $since = $this->option('since');

        $start = 0;
        $dealIds = [];
        do {
            $resp = $client->listDeals($since ? ['>DATE_MODIFY' => $since] : [], $start);
            $result = $resp['result'] ?? [];
            $next = $resp['next'] ?? null;

            foreach ($result as $deal) {
                $dealId = (int) $deal['ID'];
                $dealIds[] = $dealId;
                DB::table('raw_b24_deal')->upsert([
                    'id' => $dealId,
                    'data' => json_encode($deal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ], ['id'], ['data', 'updated_at']);
            }

            $start = $next ?? null;
        } while ($start !== null);

        // Backfill stage history per deal (basic, rate-limited)
        foreach ($dealIds as $dealId) {
            $s = 0;
            do {
                $resp = $client->listStageHistory($dealId, $s);
                $items = $resp['result'] ?? [];
                $next = $resp['next'] ?? null;

                foreach ($items as $row) {
                    DB::table('raw_b24_stage')->insert([
                        'deal_id' => $dealId,
                        'stage_id' => (string)($row['STAGE_ID'] ?? ''),
                        'changed_at' => ($row['CREATED_TIME'] ?? null) ? $row['CREATED_TIME'] : now(),
                        'data' => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }

                $s = $next ?? null;
                usleep(100000); // 100ms
            } while ($s !== null);
        }

        $this->info('Backfill completed');
        return self::SUCCESS;
    }
}



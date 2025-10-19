<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;
use Illuminate\Console\Command;

class VerifySync extends Command
{
    protected $signature = 'app:verify-sync {--limit=100 : Number of recent records to verify}';
    protected $description = 'Verify sync integrity: compare local DB with Bitrix';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');
        $this->info("Verifying last {$limit} records from Bitrix...");

        try {
            $client = new Bitrix24Client();
            
            // Get recent records from Bitrix (last 24 hours)
            $filter = ['>=CREATED_TIME' => now()->subDay()->format('Y-m-d H:i:s')];
            $bitrixRecords = [];
            $count = 0;

            foreach ($client->listAllStageHistory($filter) as $page) {
                if (isset($page['error'])) {
                    $this->error("Bitrix API error: " . json_encode($page));
                    return 1;
                }

                $result = $page['result'] ?? [];
                foreach ($result as $item) {
                    $dealId = $item['__deal_id'] ?? ($item['OWNER_ID'] ?? null);
                    $stageId = $item['__stage_id'] ?? ($item['STAGE_ID'] ?? null);
                    $changedAt = $item['__ts'] ?? ($item['CREATED_TIME'] ?? null);

                    if ($dealId && $stageId && $changedAt) {
                        // Нормализуем дату к UTC формату для сравнения
                        $normalizedDate = \Carbon\Carbon::parse($changedAt)->timezone('UTC')->format('Y-m-d H:i:s');
                        $key = "{$dealId}|{$normalizedDate}|{$stageId}";
                        $bitrixRecords[$key] = [
                            'deal_id' => (int) $dealId,
                            'stage_id' => (string) $stageId,
                            'changed_at' => $normalizedDate,
                        ];
                        $count++;
                        if ($count >= $limit) break 2;
                    }
                }
            }

            $this->info("Fetched {$count} records from Bitrix");

            // Get same records from local DB
            $dbRecords = DealStageSnapshot::where('changed_at', '>=', now()->subDay())
                ->orderBy('changed_at', 'desc')
                ->limit($limit)
                ->get()
                ->mapWithKeys(function ($snap) {
                    // Нормализуем дату к UTC формату для сравнения
                    $normalizedDate = \Carbon\Carbon::parse($snap->changed_at)->timezone('UTC')->format('Y-m-d H:i:s');
                    $key = "{$snap->deal_id}|{$normalizedDate}|{$snap->stage_id}";
                    return [$key => $snap];
                })
                ->toArray();

            $this->info("Fetched " . count($dbRecords) . " records from local DB");

            // Compare
            $missing = array_diff_key($bitrixRecords, $dbRecords);
            $extra = array_diff_key($dbRecords, $bitrixRecords);
            $matched = count($bitrixRecords) - count($missing);

            $drift = count($bitrixRecords) > 0 ? (count($missing) / count($bitrixRecords)) * 100 : 0;

            $this->info("✓ Matched: {$matched} records");
            
            if (count($missing) > 0) {
                $this->warn("✗ Missing in DB: " . count($missing) . " records");
                foreach (array_slice($missing, 0, 5) as $key => $rec) {
                    $this->line("  - Deal #{$rec['deal_id']} at {$rec['changed_at']}");
                }
            }

            if (count($extra) > 0) {
                $this->warn("✗ Extra in DB (not in Bitrix last 24h): " . count($extra) . " records");
            }

            $this->info(sprintf("Drift: %.2f%% (acceptable < 1%%)", $drift));

            return $drift < 1.0 ? 0 : 1;

        } catch (\Throwable $e) {
            $this->error("Verification failed: " . $e->getMessage());
            return 1;
        }
    }
}


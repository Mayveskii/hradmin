<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;
use Illuminate\Console\Command;

class VerifySync extends Command
{
    protected $signature = 'app:verify-sync {--limit=100 : Number of recent records to verify} {--fix : Auto-fix gaps by syncing missing deals}';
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

            // Get same records from local DB - same time range as Bitrix
            $dbRecords = DealStageSnapshot::where('changed_at', '>=', now()->subDay())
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

            // Auto-fix gaps if --fix flag is provided
            if ($this->option('fix') && (count($missing) > 0 || count($extra) > 0)) {
                $this->info("🔧 Auto-fixing gaps...");
                $fixed = $this->fixGaps($missing, $extra);
                $this->info("✅ Fixed {$fixed} gaps");
                
                // Don't re-verify to avoid infinite loop
                $this->info("Gaps fixed. Run verify-sync again to check results.");
                return 0;
            }

            return $drift < 1.0 ? 0 : 1;

        } catch (\Throwable $e) {
            $this->error("Verification failed: " . $e->getMessage());
            return 1;
        }
    }

    /**
     * Fix gaps by syncing missing deals and removing extra records
     */
    private function fixGaps(array $missingRecords, array $extraRecords): int
    {
        $client = new Bitrix24Client();
        $fixed = 0;
        
        // 1. Удаляем лишние записи из БД (которых нет в Bitrix)
        if (count($extraRecords) > 0) {
            $this->info("Removing " . count($extraRecords) . " extra records from DB...");
            foreach ($extraRecords as $key => $record) {
                DealStageSnapshot::where('deal_id', $record['deal_id'])
                    ->where('stage_id', $record['stage_id'])
                    ->where('changed_at', $record['changed_at'])
                    ->delete();
                $fixed++;
            }
        }
        
        // 2. Докачиваем недостающие записи из Bitrix
        if (count($missingRecords) > 0) {
            // Group missing records by deal_id
            $missingDeals = [];
            foreach ($missingRecords as $key => $record) {
                $missingDeals[$record['deal_id']][] = $record;
            }
            
            $this->info("Found " . count($missingDeals) . " deals with missing records");
            
            foreach ($missingDeals as $dealId => $records) {
                $this->info("Fixing deal {$dealId}...");
                
                try {
                    // Get stage history for this deal
                    $processed = 0;
                    foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                        if (isset($page['error'])) {
                            $this->error("API error for deal {$dealId}: " . json_encode($page));
                            break;
                        }
                        
                        $result = $page['result'] ?? [];
                        if (empty($result)) {
                            break;
                        }
                        
                        $batch = [];
                        foreach ($result as $item) {
                            $stageId = $item['__stage_id'] ?? ($item['STAGE_ID'] ?? ($item['STATUS_ID'] ?? null));
                            $changedAt = $item['__ts'] ?? ($item['CREATED_TIME'] ?? ($item['CREATED_DATE'] ?? null));
                            
                            if (!$stageId || !$changedAt) {
                                continue;
                            }
                            
                            $batch[] = [
                                'deal_id' => $dealId,
                                'stage_id' => (string) $stageId,
                                'changed_at' => $changedAt,
                                'synced_at' => now(),
                            ];
                        }
                        
                        if (!empty($batch)) {
                            // Upsert with unique key
                            \App\Models\DealStageSnapshot::upsert(
                                $batch,
                                ['deal_id', 'changed_at', 'stage_id'],
                                ['synced_at']
                            );
                            $processed += count($batch);
                        }
                    }
                    
                    $fixed += $processed;
                    $this->info("Fixed {$processed} records for deal {$dealId}");
                    
                } catch (\Throwable $e) {
                    $this->error("Failed to fix deal {$dealId}: " . $e->getMessage());
                }
            }
        }
        
        return $fixed;
    }
}


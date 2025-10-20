<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;
use App\Services\StageSyncService;
use Illuminate\Console\Command;

class VerifySync extends Command
{
    protected $signature = 'app:verify-sync {--limit=100 : Number of recent records to verify} {--fix : Auto-fix gaps by syncing missing deals}';
    protected $description = 'Verify sync integrity: compare local DB with Bitrix';

    public function handle(): int
    {
        $this->info("Verifying deal IDs consistency...");

        try {
            $client = new Bitrix24Client();
            
            // Get all deal IDs from Bitrix (last 90 days)
            $this->info("Fetching all deal IDs from Bitrix...");
            $bitrixDealIds = [];
            $filter = ['>=DATE_CREATE' => now()->subDays(90)->format('Y-m-d H:i:s')];
            
            $pageCount = 0;
            foreach ($client->listAllDeals($filter) as $page) {
                $pageCount++;
                $this->info("Processing page {$pageCount}...");
                
                if (isset($page['error'])) {
                    $this->error("Bitrix API error: " . json_encode($page));
                    return 1;
                }

                $result = $page['result'] ?? [];
                $this->info("Found " . count($result) . " deals on page {$pageCount}");
                
                foreach ($result as $deal) {
                    $bitrixDealIds[] = (int) $deal['ID'];
                }
            }
            
            $this->info("Found " . count($bitrixDealIds) . " deals in Bitrix");
            
            // Get deal IDs from local DB
            $dbDealIds = DealStageSnapshot::distinct()->pluck('deal_id')->toArray();
            $this->info("Found " . count($dbDealIds) . " deals in local DB");
            
            // Find missing and extra deals
            $missingDealIds = array_diff($bitrixDealIds, $dbDealIds);
            $extraDealIds = array_diff($dbDealIds, $bitrixDealIds);
            
            $this->info("Missing " . count($missingDealIds) . " deals in local DB");
            $this->info("Extra " . count($extraDealIds) . " deals in local DB");
            
            $drift = count($bitrixDealIds) > 0 ? (count($missingDealIds) / count($bitrixDealIds)) * 100 : 0;
            $this->info(sprintf("Drift: %.2f%% (acceptable < 1%%)", $drift));
            
            // Cache drift data for dashboard
            $syncStatus = \App\Models\SyncStatus::where('sync_key', 'stage_history')->first();
            if ($syncStatus) {
                $cachedData = [
                    'drift' => $drift,
                    'bitrix_deals' => count($bitrixDealIds),
                    'db_deals' => count($dbDealIds),
                    'missing' => count($missingDealIds),
                    'extra' => count($extraDealIds),
                    'last_check' => now()->toISOString(),
                ];
                $syncStatus->update([
                    'errors' => json_encode($cachedData),
                    'status' => $drift < 1.0 ? 'success' : 'warning',
                    'last_sync_at' => now(),
                ]);
            }

            // Auto-fix gaps if --fix flag is provided
            if ($this->option('fix') && (count($missingDealIds) > 0 || count($extraDealIds) > 0)) {
                $this->info("🔧 Auto-fixing gaps...");
                $fixed = $this->fixGaps($missingDealIds, $extraDealIds);
                $this->info("✅ Fixed {$fixed} gaps");
                
                // After fixing gaps, sync incremental changes
                $this->info("🔄 Syncing incremental changes...");
                $synced = $this->syncIncrementalChanges($client);
                $this->info("✅ Synced {$synced} changed deals");
                
                // Re-calculate drift after sync
                $bitrixDealIds = [];
                foreach ($client->listAllDeals($filter) as $page) {
                    $result = $page['result'] ?? [];
                    foreach ($result as $deal) {
                        $bitrixDealIds[] = (int) $deal['ID'];
                    }
                }
                $dbDealIds = DealStageSnapshot::distinct()->pluck('deal_id')->toArray();
                $missingDealIds = array_diff($bitrixDealIds, $dbDealIds);
                $drift = count($bitrixDealIds) > 0 ? (count($missingDealIds) / count($bitrixDealIds)) * 100 : 0;
                $this->info(sprintf("Final Drift: %.2f%% (acceptable < 1%%)", $drift));
                
                // Проверяем названия стадий
                $this->info("Проверяем названия стадий...");
                $this->verifyStageNames();
                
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
    private function fixGaps(array $missingDealIds, array $extraDealIds): int
    {
        $client = new Bitrix24Client();
        $fixed = 0;
        
        // 1. Удаляем лишние записи из БД (которых нет в Bitrix)
        if (count($extraDealIds) > 0) {
            $this->info("Removing " . count($extraDealIds) . " extra deals from DB...");
            foreach ($extraDealIds as $dealId) {
                DealStageSnapshot::where('deal_id', $dealId)->delete();
                $fixed++;
            }
        }
        
        // 2. Докачиваем недостающие записи из Bitrix
        if (count($missingDealIds) > 0) {
            $this->info("Found " . count($missingDealIds) . " missing deals");
            
            foreach ($missingDealIds as $dealId) {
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

    /**
     * Sync incremental changes from Bitrix
     */
    private function syncIncrementalChanges(Bitrix24Client $client): int
    {
        // Get last sync time from sync_status
        $syncStatus = \App\Models\SyncStatus::where('sync_key', 'stage_history')->first();
        if (!$syncStatus || !$syncStatus->last_sync_at) {
            $this->info("No previous sync found, skipping incremental sync");
            return 0;
        }
        
        $lastSyncAt = $syncStatus->last_sync_at;
        $this->info("Last sync at: {$lastSyncAt}");
        
        // Get modified deals since last sync
        $filter = ['>=DATE_MODIFY' => $lastSyncAt->format('Y-m-d H:i:s')];
        $modifiedDealIds = [];
        
        foreach ($client->listAllDeals($filter) as $page) {
            if (isset($page['error'])) {
                $this->error("API error: " . json_encode($page));
                break;
            }
            
            $result = $page['result'] ?? [];
            foreach ($result as $deal) {
                $modifiedDealIds[] = (int) $deal['ID'];
            }
        }
        
        $this->info("Found " . count($modifiedDealIds) . " modified deals");
        
        // Sync each modified deal
        $synced = 0;
        foreach ($modifiedDealIds as $dealId) {
            try {
                $processed = 0;
                foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                    if (isset($page['error'])) {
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
                        \App\Models\DealStageSnapshot::upsert(
                            $batch,
                            ['deal_id', 'changed_at', 'stage_id'],
                            ['synced_at']
                        );
                        $processed += count($batch);
                    }
                }
                
                if ($processed > 0) {
                    $synced++;
                }
                
            } catch (\Throwable $e) {
                $this->error("Failed to sync deal {$dealId}: " . $e->getMessage());
            }
        }
        
        // Update sync status
        $syncStatus->update([
            'last_sync_at' => now(),
            'status' => 'success',
        ]);
        
        return $synced;
    }
    
    private function verifyStageNames(): void
    {
        $stageSync = new StageSyncService();
        
        // Получаем записи без названий стадий
        $recordsWithoutNames = DealStageSnapshot::whereNull('stage_name')
            ->where('synced_at', '>=', now()->subDays(7))
            ->count();
            
        if ($recordsWithoutNames > 0) {
            $this->warn("Найдено {$recordsWithoutNames} записей без названий стадий за последнюю неделю");
            
            // Получаем уникальные stage_id без названий
            $stageIds = DealStageSnapshot::whereNull('stage_name')
                ->where('synced_at', '>=', now()->subDays(7))
                ->distinct()
                ->pluck('stage_id')
                ->toArray();
                
            $this->info("Проверяем " . count($stageIds) . " уникальных стадий...");
            
            $foundStages = 0;
            foreach ($stageIds as $stageId) {
                $stageName = $stageSync->getStageName($stageId);
                if ($stageName) {
                    $foundStages++;
                } else {
                    $this->warn("Стадия {$stageId} не найдена в Bitrix24");
                }
            }
            
            $this->info("Найдено названий для {$foundStages} из " . count($stageIds) . " стадий");
        } else {
            $this->info("Все записи имеют названия стадий");
        }
    }
}


<?php

namespace App\Filament\Widgets;

use App\Models\DealStageSnapshot;
use App\Models\SyncStatus;
use App\Services\Bitrix24Client;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SyncStatusWidget extends BaseWidget
{
    protected static ?int $sort = 1;
    protected static ?string $pollingInterval = '30s';

    protected function getStats(): array
    {
        $syncStatus = SyncStatus::where('sync_key', 'stage_history')->first();
        
        // Calculate drift
        $drift = $this->calculateDrift();
        $driftColor = $drift < 1.0 ? 'success' : ($drift < 5.0 ? 'warning' : 'danger');
        
        // Get total records
        $totalRecords = DealStageSnapshot::count();
        
        // Get last sync time
        $lastSyncAt = $syncStatus?->last_sync_at?->diffForHumans() ?? 'Never';
        
        // Get sync status
        $status = $syncStatus?->status ?? 'idle';
        $statusColor = $status === 'success' ? 'success' : ($status === 'running' ? 'warning' : 'danger');
        
        return [
            Stat::make('Drift', sprintf('%.2f%%', $drift))
                ->description('Консистентность данных')
                ->descriptionIcon('heroicon-m-arrow-trending-down')
                ->color($driftColor),
            
            Stat::make('Всего записей', number_format($totalRecords))
                ->description('История стадий сделок')
                ->descriptionIcon('heroicon-m-chart-bar')
                ->color('primary'),
            
            Stat::make('Последняя синхронизация', $lastSyncAt)
                ->description('Статус: ' . ucfirst($status))
                ->descriptionIcon('heroicon-m-clock')
                ->color($statusColor),
        ];
    }
    
    /**
     * Calculate drift percentage
     */
    private function calculateDrift(): float
    {
        try {
            $client = new Bitrix24Client();
            
            // Get deal IDs from Bitrix
            $bitrixDealIds = [];
            $filter = ['>=DATE_CREATE' => now()->subDays(90)->format('Y-m-d H:i:s')];
            
            foreach ($client->listAllDeals($filter) as $page) {
                if (isset($page['error'])) {
                    return 0.0;
                }
                
                $result = $page['result'] ?? [];
                foreach ($result as $deal) {
                    $bitrixDealIds[] = (int) $deal['ID'];
                }
            }
            
            // Get deal IDs from DB
            $dbDealIds = DealStageSnapshot::distinct()->pluck('deal_id')->toArray();
            
            // Calculate drift
            $missingDealIds = array_diff($bitrixDealIds, $dbDealIds);
            $drift = count($bitrixDealIds) > 0 ? (count($missingDealIds) / count($bitrixDealIds)) * 100 : 0;
            
            return $drift;
            
        } catch (\Throwable $e) {
            return 0.0;
        }
    }
}


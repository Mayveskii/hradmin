<?php

namespace App\Filament\Widgets;

use App\Models\ApiUsageMetric;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class ApiUsageWidget extends BaseWidget
{
    protected function getStats(): array
    {
        $last24h = now()->subDay();
        
        $totalRequests = ApiUsageMetric::where('created_at', '>=', $last24h)->count();
        $errorRate = ApiUsageMetric::where('created_at', '>=', $last24h)
            ->where('is_error', true)
            ->count();
        $avgDuration = ApiUsageMetric::where('created_at', '>=', $last24h)
            ->avg('duration_ms');
        
        $errorPercentage = $totalRequests > 0 ? round(($errorRate / $totalRequests) * 100, 1) : 0;
        
        return [
            Stat::make('Запросов за 24ч', number_format($totalRequests))
                ->description('Всего API запросов')
                ->color('primary'),
                
            Stat::make('Ошибок', $errorRate)
                ->description("$errorPercentage% от общего числа")
                ->color($errorPercentage > 5 ? 'danger' : 'success'),
                
            Stat::make('Среднее время', round($avgDuration ?? 0) . 'ms')
                ->description('Время ответа API')
                ->color($avgDuration > 1000 ? 'warning' : 'success'),
        ];
    }
}

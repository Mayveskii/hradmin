<?php

namespace App\Filament\Widgets;

use App\Models\DealStageSnapshot;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HrKpiStatsWidget extends BaseWidget
{
    protected function getStats(): array
    {
        return Cache::remember('hr_kpi_stats', now()->addMinutes(5), function () {
            $today = now()->toDateString();
            $yesterday = now()->subDay()->toDateString();
            $weekStart = now()->startOfWeek()->toDateString();
            $lastWeekStart = now()->subWeek()->startOfWeek()->toDateString();
            $lastWeekEnd = now()->subWeek()->endOfWeek()->toDateString();

            // Сегодня трудоустроено
            $hiredToday = DealStageSnapshot::whereDate('changed_at', $today)
                ->whereIn('stage_id', ['C1:WON', 'C1:6', 'C3:WON', 'C5:WON'])
                ->distinct('deal_id')
                ->count('deal_id');

            $hiredYesterday = DealStageSnapshot::whereDate('changed_at', $yesterday)
                ->whereIn('stage_id', ['C1:WON', 'C1:6', 'C3:WON', 'C5:WON'])
                ->distinct('deal_id')
                ->count('deal_id');

            $hiredTrend = $hiredYesterday > 0 
                ? round((($hiredToday - $hiredYesterday) / $hiredYesterday) * 100, 1) 
                : ($hiredToday > 0 ? 100 : 0);

            // На этой неделе интервью
            $interviewsWeek = DealStageSnapshot::whereDate('changed_at', '>=', $weekStart)
                ->whereIn('stage_id', ['C1:3', 'C1:EXECUTING', 'C1:UC_1W3KZV'])
                ->distinct('deal_id')
                ->count('deal_id');

            $interviewsLastWeek = DealStageSnapshot::whereBetween('changed_at', [$lastWeekStart, $lastWeekEnd])
                ->whereIn('stage_id', ['C1:3', 'C1:EXECUTING', 'C1:UC_1W3KZV'])
                ->distinct('deal_id')
                ->count('deal_id');

            $interviewsTrend = $interviewsLastWeek > 0 
                ? round((($interviewsWeek - $interviewsLastWeek) / $interviewsLastWeek) * 100, 1) 
                : ($interviewsWeek > 0 ? 100 : 0);

            // Конверсия итоговая (просмотрено -> трудоустроено)
            $viewedTotal = DealStageSnapshot::whereDate('changed_at', '>=', $weekStart)
                ->where('stage_id', 'C1:NEW')
                ->distinct('deal_id')
                ->count('deal_id');

            $hiredTotal = DealStageSnapshot::whereDate('changed_at', '>=', $weekStart)
                ->whereIn('stage_id', ['C1:WON', 'C1:6'])
                ->distinct('deal_id')
                ->count('deal_id');

            $conversion = $viewedTotal > 0 ? round(($hiredTotal / $viewedTotal) * 100, 1) : 0;

            // Активных вакансий (mock - можно расширить)
            $activeVacancies = 12; // TODO: implement real count from Bitrix

            return [
                Stat::make('Сегодня трудоустроено', $hiredToday)
                    ->description($hiredTrend >= 0 ? "↑ +{$hiredTrend}%" : "↓ {$hiredTrend}%")
                    ->descriptionIcon($hiredTrend >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                    ->color($hiredTrend >= 0 ? 'success' : 'danger')
                    ->chart([3, 5, 4, 6, 8, 7, $hiredToday]),

                Stat::make('На этой неделе интервью', $interviewsWeek)
                    ->description($interviewsTrend >= 0 ? "↑ +{$interviewsTrend}%" : "↓ {$interviewsTrend}%")
                    ->descriptionIcon($interviewsTrend >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                    ->color($interviewsTrend >= 0 ? 'success' : 'warning')
                    ->chart([15, 20, 18, 25, 22, 30, $interviewsWeek]),

                Stat::make('Конверсия итоговая', $conversion . '%')
                    ->description('Просмотрено → Трудоустроено')
                    ->descriptionIcon('heroicon-m-chart-bar')
                    ->color('info')
                    ->chart([0.8, 0.9, 1.1, 1.0, 1.2, 1.1, $conversion]),

                Stat::make('Активных вакансий', $activeVacancies)
                    ->description('Открытых позиций')
                    ->descriptionIcon('heroicon-m-briefcase')
                    ->color('gray')
                    ->chart([10, 11, 12, 11, 13, 12, $activeVacancies]),
            ];
        });
    }
}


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
            $currentMonthStart = now()->startOfMonth()->toDateString();
            $currentMonthEnd = now()->endOfMonth()->toDateString();
            $lastMonthStart = now()->subMonth()->startOfMonth()->toDateString();
            $lastMonthEnd = now()->subMonth()->endOfMonth()->toDateString();
            $quarterStart = now()->subDays(90)->toDateString();

            // 1. Трудоустроено за месяц (только C1:WON)
            $hiredThisMonth = DealStageSnapshot::whereDate('changed_at', '>=', $currentMonthStart)
                ->whereDate('changed_at', '<=', now()->toDateString())
                ->where('stage_id', 'C1:WON')
                ->distinct('deal_id')
                ->count('deal_id');

            $hiredLastMonth = DealStageSnapshot::whereDate('changed_at', '>=', $lastMonthStart)
                ->whereDate('changed_at', '<=', $lastMonthEnd)
                ->where('stage_id', 'C1:WON')
                ->distinct('deal_id')
                ->count('deal_id');

            $hiredTrend = $hiredLastMonth > 0 
                ? round((($hiredThisMonth - $hiredLastMonth) / $hiredLastMonth) * 100, 1) 
                : ($hiredThisMonth > 0 ? 100 : 0);

            // График за последние 30 дней (трудоустроено по дням)
            $hiredChartData = [];
            for ($i = 29; $i >= 0; $i--) {
                $date = now()->subDays($i)->toDateString();
                $count = DealStageSnapshot::whereDate('changed_at', $date)
                    ->where('stage_id', 'C1:WON')
                    ->distinct('deal_id')
                    ->count('deal_id');
                $hiredChartData[] = $count;
            }

            // 2. Интервью завершено за месяц (interview_completed = true)
            $interviewsThisMonth = DealStageSnapshot::whereDate('changed_at', '>=', $currentMonthStart)
                ->whereDate('changed_at', '<=', now()->toDateString())
                ->where('interview_completed', true)
                ->distinct('deal_id')
                ->count('deal_id');

            $interviewsLastMonth = DealStageSnapshot::whereDate('changed_at', '>=', $lastMonthStart)
                ->whereDate('changed_at', '<=', $lastMonthEnd)
                ->where('interview_completed', true)
                ->distinct('deal_id')
                ->count('deal_id');

            $interviewsTrend = $interviewsLastMonth > 0 
                ? round((($interviewsThisMonth - $interviewsLastMonth) / $interviewsLastMonth) * 100, 1) 
                : ($interviewsThisMonth > 0 ? 100 : 0);

            // График интервью за последние 30 дней
            $interviewsChartData = [];
            for ($i = 29; $i >= 0; $i--) {
                $date = now()->subDays($i)->toDateString();
                $count = DealStageSnapshot::whereDate('changed_at', $date)
                    ->where('interview_completed', true)
                    ->distinct('deal_id')
                    ->count('deal_id');
                $interviewsChartData[] = $count;
            }

            // 3. Конверсия за квартал (90 дней): Просмотрено → Трудоустроено
            $viewedQuarter = DealStageSnapshot::whereDate('changed_at', '>=', $quarterStart)
                ->where('stage_id', 'C1:NEW')
                ->distinct('deal_id')
                ->count('deal_id');

            $hiredQuarter = DealStageSnapshot::whereDate('changed_at', '>=', $quarterStart)
                ->where('stage_id', 'C1:WON')
                ->distinct('deal_id')
                ->count('deal_id');

            $conversion = $viewedQuarter > 0 ? round(($hiredQuarter / $viewedQuarter) * 100, 1) : 0;

            // График конверсии за последние 30 дней (скользящая конверсия)
            $conversionChartData = [];
            for ($i = 29; $i >= 0; $i--) {
                $date = now()->subDays($i)->toDateString();
                $viewed = DealStageSnapshot::whereDate('changed_at', '>=', now()->subDays($i + 90)->toDateString())
                    ->whereDate('changed_at', '<=', $date)
                    ->where('stage_id', 'C1:NEW')
                    ->distinct('deal_id')
                    ->count('deal_id');
                $hired = DealStageSnapshot::whereDate('changed_at', '>=', now()->subDays($i + 90)->toDateString())
                    ->whereDate('changed_at', '<=', $date)
                    ->where('stage_id', 'C1:WON')
                    ->distinct('deal_id')
                    ->count('deal_id');
                $conversionChartData[] = $viewed > 0 ? round(($hired / $viewed) * 100, 1) : 0;
            }

            // 4. Активных кандидатов (в работе, не в финальных стадиях)
            $finalStages = ['C1:WON', 'C1:LOSE', 'C1:UC_549LAB', 'C1:14', 'C1:13', 'C1:9'];
            
            // Получаем последнюю стадию для каждой сделки
            $latestDealsSub = DB::table('deal_stage_snapshots')
                ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id')
                ->orderBy('deal_id')
                ->orderBy('changed_at', 'desc');
            
            $activeCandidates = DB::query()->fromSub($latestDealsSub, 'latest')
                ->whereNotIn('stage_id', $finalStages)
                ->count();

            // График активных кандидатов за последние 30 дней
            $activeCandidatesChartData = [];
            for ($i = 29; $i >= 0; $i--) {
                $date = now()->subDays($i)->toDateString();
                $latestDealsSubForDate = DB::table('deal_stage_snapshots')
                    ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id')
                    ->whereDate('changed_at', '<=', $date)
                    ->orderBy('deal_id')
                    ->orderBy('changed_at', 'desc');
                
                $count = DB::query()->fromSub($latestDealsSubForDate, 'latest')
                    ->whereNotIn('stage_id', $finalStages)
                    ->count();
                $activeCandidatesChartData[] = $count;
            }

            return [
                Stat::make('Трудоустроено (месяц)', $hiredThisMonth)
                    ->description($hiredTrend >= 0 ? "↑ +{$hiredTrend}% к прошлому месяцу" : "↓ {$hiredTrend}% к прошлому месяцу")
                    ->descriptionIcon($hiredTrend >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                    ->color($hiredTrend >= 0 ? 'success' : 'danger')
                    ->chart($hiredChartData),

                Stat::make('Интервью завершено (месяц)', $interviewsThisMonth)
                    ->description($interviewsTrend >= 0 ? "↑ +{$interviewsTrend}% к прошлому месяцу" : "↓ {$interviewsTrend}% к прошлому месяцу")
                    ->descriptionIcon($interviewsTrend >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                    ->color($interviewsTrend >= 0 ? 'success' : 'warning')
                    ->chart($interviewsChartData),

                Stat::make('Конверсия (квартал)', $conversion . '%')
                    ->description("Просмотрено → Трудоустроено (90 дней - {$viewedQuarter} кандидатов)")
                    ->descriptionIcon('heroicon-m-chart-bar')
                    ->color('info')
                    ->chart($conversionChartData),

                Stat::make('Активных кандидатов', $activeCandidates)
                    ->description('В работе на данный момент (всего)')
                    ->descriptionIcon('heroicon-m-user-group')
                    ->color('gray')
                    ->chart($activeCandidatesChartData),
            ];
        });
    }
}


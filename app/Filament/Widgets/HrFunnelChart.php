<?php

namespace App\Filament\Widgets;

use App\Models\DealStageSnapshot;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HrFunnelChart extends ChartWidget
{
    protected static ?string $heading = 'Воронка конверсии HR (месяц)';
    protected static ?int $contentHeight = 350;
    protected static ?int $sort = 1;

    protected function getData(): array
    {
        return Cache::remember('hr_funnel_month', now()->addMinutes(5), function () {
            $monthStart = now()->startOfMonth()->toDateString();

            // Этапы воронки с правильными стадиями
            $funnelStages = [
                ['ids' => ['C1:NEW'], 'label' => 'Просмотрено'],
                ['ids' => ['C1:1', 'C1:UC_C6GKX5'], 'label' => 'Отобрано в работу'],
                ['type' => 'interview_completed', 'label' => 'Интервью завершено'],
                ['ids' => ['C1:2', 'C1:5'], 'label' => 'Передано заказчику'],
                ['ids' => ['C1:WON'], 'label' => 'Трудоустроено'],
            ];

            $data = [];
            $labels = [];
            $conversions = [];
            $prevCount = 0;

            foreach ($funnelStages as $index => $stage) {
                // Интервью завершено - проверяем по полю interview_completed
                if (isset($stage['type']) && $stage['type'] === 'interview_completed') {
                    $count = DealStageSnapshot::whereDate('changed_at', '>=', $monthStart)
                        ->where('interview_completed', true)
                        ->distinct('deal_id')
                        ->count('deal_id');
                } else {
                    $count = DealStageSnapshot::whereDate('changed_at', '>=', $monthStart)
                        ->whereIn('stage_id', $stage['ids'])
                        ->distinct('deal_id')
                        ->count('deal_id');
                }

                $data[] = $count;
                $labels[] = $stage['label'];

                if ($index > 0 && $prevCount > 0) {
                    $conversion = round(($count / $prevCount) * 100, 1);
                    $conversions[] = "{$conversion}%";
                } else {
                    $conversions[] = '';
                }

                $prevCount = $count;
            }

            return [
                'labels' => $labels,
                'datasets' => [
                    [
                        'label' => 'Кандидаты',
                        'data' => $data,
                        'backgroundColor' => [
                            'rgba(59, 130, 246, 0.8)',  // blue
                            'rgba(16, 185, 129, 0.8)',  // green
                            'rgba(251, 191, 36, 0.8)',  // yellow
                            'rgba(139, 92, 246, 0.8)',  // purple
                            'rgba(34, 197, 94, 0.8)',   // green
                        ],
                        'borderWidth' => 0,
                    ],
                ],
                'conversions' => $conversions,
            ];
        });
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'indexAxis' => 'y',
            'maintainAspectRatio' => false,
            'scales' => [
                'x' => [
                    'ticks' => [
                        'color' => 'rgb(156, 163, 175)',
                    ],
                    'grid' => [
                        'color' => 'rgba(156, 163, 175, 0.1)',
                    ],
                ],
                'y' => [
                    'ticks' => [
                        'color' => 'rgb(156, 163, 175)',
                    ],
                    'grid' => [
                        'display' => false,
                    ],
                ],
            ],
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
                'tooltip' => [
                    'backgroundColor' => 'rgba(0, 0, 0, 0.8)',
                    'titleColor' => 'rgb(255, 255, 255)',
                    'bodyColor' => 'rgb(255, 255, 255)',
                    'borderColor' => 'rgba(255, 255, 255, 0.1)',
                    'borderWidth' => 1,
                ],
            ],
        ];
    }
}


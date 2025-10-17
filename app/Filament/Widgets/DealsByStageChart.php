<?php

namespace App\Filament\Widgets;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DealsByStageChart extends ChartWidget
{
    protected static ?string $heading = 'Сделки по этапам (сегодня)';
    protected static ?int $contentHeight = 300;

    protected function getData(): array
    {
        $data = Cache::remember('dash:by_stage:today', now()->addMinutes(5), function () {
            $statusesCache = Cache::get('b24:statuses:v1', []);
            $hrFunnel = config('hr_funnel', []);
            $date = now()->toDateString();

            $results = DealStageSnapshot::select('stage_id', DB::raw('COUNT(DISTINCT deal_id) as cnt'))
                ->whereDate('changed_at', $date)
                ->groupBy('stage_id')
                ->orderByDesc('cnt')
                ->limit(15)
                ->get();

            $labels = [];
            $values = [];
            foreach ($results as $row) {
                $label = $hrFunnel[$row->stage_id] ?? ($statusesCache[$row->stage_id] ?? $row->stage_id);
                // сократим длинные названия
                if (mb_strlen($label) > 25) {
                    $label = mb_substr($label, 0, 22) . '...';
                }
                $labels[] = $label;
                $values[] = $row->cnt;
            }

            return [
                'labels' => $labels,
                'values' => $values,
            ];
        });

        return [
            'labels' => $data['labels'],
            'datasets' => [[
                'label' => 'Кол-во',
                'data' => $data['values'],
                'backgroundColor' => '#f59e0b',
            ]],
        ];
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
                        'color' => '#9ca3af',
                    ],
                    'grid' => [
                        'color' => 'rgba(255, 255, 255, 0.1)',
                    ],
                ],
                'y' => [
                    'ticks' => [
                        'color' => '#9ca3af',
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
            ],
        ];
    }
}



<?php

namespace App\Filament\Widgets;

use App\Services\Bitrix24Client;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;

class DealsByStageChart extends ChartWidget
{
    protected static ?string $heading = 'Сделки по этапам (сегодня)';
    protected static ?int $contentHeight = 300;

    protected function getData(): array
    {
        $data = Cache::remember('dash:by_stage:today', now()->addMinutes(5), function () {
            $client = new Bitrix24Client();
            $statuses = Cache::get('b24:statuses:v1', []);
            $date = now()->toDateString();
            $filter = [
                '>=DATE_CREATE' => $date . ' 00:00:00',
                '<=DATE_CREATE' => $date . ' 23:59:59',
            ];
            $counts = [];
            foreach ($client->listAllDeals($filter) as $page) {
                if (isset($page['error'])) break;
                $result = $page['result'] ?? [];
                if (is_array($result) && isset($result['items'])) $result = $result['items'];
                foreach ($result as $deal) {
                    $stage = (string) ($deal['STAGE_ID'] ?? '');
                    if ($stage === '') continue;
                    $counts[$stage] = ($counts[$stage] ?? 0) + 1;
                }
            }
            // map to labels
            $labels = [];
            $values = [];
            foreach ($counts as $stage => $cnt) {
                $label = (string) ($statuses[$stage] ?? $stage);
                // сократим длинные названия
                if (mb_strlen($label) > 25) {
                    $label = mb_substr($label, 0, 22) . '...';
                }
                $labels[] = $label;
                $values[] = $cnt;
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



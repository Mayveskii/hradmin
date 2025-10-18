<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Filament\Pages\Page;

class WeeklyReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationLabel = 'Еженедельный отчёт';
    protected static ?string $title = 'Еженедельный отчёт';
    protected static string $view = 'filament.pages.weekly';

    public ?string $weekStart = null;

    public function mount(): void
    {
        $this->weekStart = request()->query('weekStart', now()->startOfWeek()->toDateString());
    }

    public function getRows(): array
    {
        $weekStart = $this->weekStart ?? now()->startOfWeek()->toDateString();
        $cacheKey = "weekly_report:{$weekStart}";
        
        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($weekStart) {
            $statusesCache = Cache::get('b24:statuses:v1', []);
            $hrFunnel = config('hr_funnel', []);
            
            return $this->fetchWeekly($weekStart, $statusesCache, $hrFunnel);
        });
    }

    protected function fetchWeekly(string $weekStart, array $statusesCache, array $hrFunnel): array
    {
        $start = \Illuminate\Support\Carbon::parse($weekStart)->startOfWeek();
        $end = (clone $start)->endOfWeek();

        // Читаем из deal_stage_snapshots (локальная БД)
        $query = DealStageSnapshot::select('stage_id', DB::raw('COUNT(DISTINCT deal_id) as cnt'))
            ->whereBetween('changed_at', [$start, $end])
            ->groupBy('stage_id');

        $results = $query->get();

        if ($results->isEmpty()) {
            return [];
        }

        $rows = [];
        foreach ($results as $row) {
            $stageId = $row->stage_id;
            $label = $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId);
            
            $rows[] = [
                'week_start' => $start->toDateString(),
                'unified_stage' => $stageId,
                'stage_label' => $label,
                'category_id' => null,
                'cnt' => $row->cnt,
                'row_key' => $start->toDateString() . '|' . $stageId,
            ];
        }

        usort($rows, function ($a, $b) {
            return strcmp($a['stage_label'], $b['stage_label']);
        });

        return $rows;
    }

    public function openStage(string $stageId): array
    {
        $start = \Illuminate\Support\Carbon::parse($this->weekStart ?? now())->startOfWeek();
        $end = (clone $start)->endOfWeek();
        $hrFunnel = config('hr_funnel', []);
        $statusesCache = Cache::get('b24:statuses:v1', []);
        $stageColors = config('stage_colors', []);
        
        // Читаем deal_id из snapshots
        $dealIds = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
            ->where('stage_id', $stageId)
            ->limit(200)
            ->pluck('deal_id')
            ->toArray();

        if (empty($dealIds)) {
            return [
                'deals' => [],
                'stageName' => $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId),
            ];
        }

        // Кешируем запрос к Bitrix24 на 5 минут
        $cacheKey = "deals_details:" . md5(implode(',', $dealIds));
        $deals = Cache::remember($cacheKey, now()->addMinutes(5), function() use ($dealIds, $hrFunnel, $statusesCache, $stageColors) {
            $client = new Bitrix24Client();
            $deals = [];
            $baseUrl = rtrim(config('services.bitrix24.base_url', env('B24_BASE_URL', '')), '/');
            
            foreach (array_chunk($dealIds, 50) as $chunk) {
                $filter = ['ID' => $chunk];
                foreach ($client->listAllDeals($filter) as $page) {
                    if (isset($page['error'])) break;
                    $result = $page['result'] ?? [];
                    if (is_array($result) && isset($result['items'])) {
                        $result = $result['items'];
                    }
                    foreach ($result as $deal) {
                        $dealId = $deal['ID'] ?? '';
                        
                        // Timeline: читаем все переходы для этой сделки
                        $timeline = $this->getDealTimeline((int) $dealId, $hrFunnel, $statusesCache, $stageColors);
                        
                        $deals[] = [
                            'id' => (string) $dealId,
                            'title' => (string) ($deal['TITLE'] ?? ''),
                            'assigned' => (string) ($deal['ASSIGNED_BY_ID'] ?? ''),
                            'responsible' => (string) ($deal['ASSIGNED_BY_NAME'] ?? ''),
                            'created' => (string) ($deal['DATE_CREATE'] ?? ''),
                            'phone' => (string) ($deal['PHONE'][0]['VALUE'] ?? $deal['UF_CRM_PHONE'] ?? ''),
                            'email' => (string) ($deal['EMAIL'][0]['VALUE'] ?? $deal['UF_CRM_EMAIL'] ?? ''),
                            'source' => (string) ($deal['SOURCE_DESCRIPTION'] ?? 'Не указан'),
                            'bitrix_url' => $baseUrl . '/crm/deal/details/' . $dealId . '/',
                            'progress' => $this->calculateProgress(count($timeline)),
                            'timeline' => $timeline,
                        ];
                    }
                }
            }
            return $deals;
        });
        
        return [
            'deals' => $deals,
            'stageName' => $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId),
        ];
    }

    private function calculateProgress(int $stageCount): int
    {
        $totalStages = 10; // Общее количество этапов в воронке
        return min(100, (int)(($stageCount / $totalStages) * 100));
    }

    protected function getDealTimeline(int $dealId, array $hrFunnel, array $statusesCache, array $stageColors): array
    {
        $snapshots = DealStageSnapshot::where('deal_id', $dealId)
            ->orderBy('changed_at', 'ASC')
            ->get();

        $timeline = [];
        foreach ($snapshots as $snap) {
            $stageId = $snap->stage_id;
            $label = $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId);
            
            // Определяем цвет
            $color = 'info';
            foreach ($stageColors as $colorName => $stages) {
                if (in_array($stageId, $stages)) {
                    $color = $colorName;
                    break;
                }
            }
            
            $timeline[] = [
                'stage_id' => $stageId,
                'label' => $label,
                'changed_at' => $snap->changed_at->format('Y-m-d H:i'),
                'color' => $color, // success, danger, warning, info
            ];
        }

        return $timeline;
    }
}

<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Filament\Pages\Page;
use Filament\Actions\Action;
use App\Exports\WeeklyReportExport;
use App\Exports\DetailedWeeklyReportExport;
use Maatwebsite\Excel\Facades\Excel;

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
    
    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('📥 Сводный отчёт')
                ->action('exportExcel')
                ->color('success')
                ->icon('heroicon-o-arrow-down-tray'),
            Action::make('exportDetailed')
                ->label('📊 Детальный отчёт')
                ->action('exportDetailedExcel')
                ->color('info')
                ->icon('heroicon-o-table-cells'),
        ];
    }
    
    public function exportExcel()
    {
        $weekStart = $this->weekStart ?? now()->startOfWeek()->toDateString();
        $data = $this->getRows();
        
        $filename = 'HR_Report_Weekly_Summary_' . $weekStart . '.xlsx';
        
        return Excel::download(new WeeklyReportExport($data, $weekStart), $filename);
    }
    
    public function exportDetailedExcel()
    {
        $weekStart = $this->weekStart ?? now()->startOfWeek()->toDateString();
        
        $filename = 'HR_Report_Weekly_Detailed_' . $weekStart . '.xlsx';
        
        return Excel::download(new DetailedWeeklyReportExport($weekStart), $filename);
    }
    

    public function getUserOptions(): array
    {
        return DealStageSnapshot::select('assigned_by_id', 'assigned_by_name')
            ->whereNotNull('assigned_by_id')
            ->whereNotNull('assigned_by_name')
            ->where('assigned_by_name', '!=', '')
            ->distinct()
            ->pluck('assigned_by_name', 'assigned_by_id')
            ->toArray();
    }
    
    public function getCategoryOptions(): array
    {
        $categories = DealStageSnapshot::select('category_id')
            ->whereNotNull('category_id')
            ->distinct()
            ->pluck('category_id')
            ->toArray();
            
        $options = ['Все' => ''];
        
        // Получаем названия категорий из Bitrix24
        $categoriesCache = $this->getCategoriesFromBitrix24();
        
        foreach ($categories as $categoryId) {
            $categoryName = $categoriesCache[$categoryId] ?? "Категория #{$categoryId}";
            $options[$categoryName] = $categoryId;
        }
        
        return $options;
    }
    
    private function getCategoriesFromBitrix24(): array
    {
        $categoriesCache = Cache::get('b24:categories:v1', []);
        
        if (empty($categoriesCache)) {
            try {
                $client = new Bitrix24Client();
                $response = $client->get('crm.dealcategory.list');
                
                if (isset($response['result'])) {
                    $categories = [];
                    foreach ($response['result'] as $category) {
                        $categories[$category['ID']] = $category['NAME'];
                    }
                    Cache::put('b24:categories:v1', $categories, now()->addMinutes(15));
                    $categoriesCache = $categories;
                }
            } catch (\Exception $e) {
                // Если API недоступен, возвращаем пустой массив
                $categoriesCache = [];
            }
        }
        
        return $categoriesCache;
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

        // Подсчитываем холодный поиск (сделки без ФИО)
        $coldSearchCount = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
            ->where(function($q) {
                $q->whereNull('deal_title')
                  ->orWhere('deal_title', 'LIKE', 'Сделка #%');
            })
            ->distinct('deal_id')
            ->count('deal_id');

        if ($coldSearchCount > 0) {
            $rows[] = [
                'week_start' => $start->toDateString(),
                'unified_stage' => 'COLD_SEARCH',
                'stage_label' => '🧊 Холодный поиск',
                'category_id' => null,
                'cnt' => $coldSearchCount,
                'row_key' => $start->toDateString() . '|COLD_SEARCH',
            ];
        }

        // Подсчитываем холодный поиск (сделки без ФИО)
        $coldSearchCount = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
            ->where(function($q) {
                $q->whereNull('deal_title')
                  ->orWhere('deal_title', 'LIKE', 'Сделка #%');
            })
            ->distinct('deal_id')
            ->count('deal_id');

        if ($coldSearchCount > 0) {
            $rows[] = [
                'week_start' => $start->toDateString(),
                'unified_stage' => 'COLD_SEARCH',
                'stage_label' => '🧊 Холодный поиск',
                'category_id' => null,
                'cnt' => $coldSearchCount,
                'row_key' => $start->toDateString() . '|COLD_SEARCH',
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
        
        // Обработка холодного поиска
        if ($stageId === 'COLD_SEARCH') {
            $dealIds = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
                ->where(function($q) {
                    $q->whereNull('deal_title')
                      ->orWhere('deal_title', 'LIKE', 'Сделка #%');
                })
                ->limit(200)
                ->pluck('deal_id')
                ->toArray();
        } else {
            // Читаем deal_id из snapshots
            $dealIds = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
                ->where('stage_id', $stageId)
                ->limit(200)
                ->pluck('deal_id')
                ->toArray();
        }

        if (empty($dealIds)) {
            return [
                'deals' => [],
                'stageName' => $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId),
            ];
        }

        // Читаем данные из локальной БД (архитектура "всё из кеша")
        $deals = [];
        $baseUrl = rtrim(config('services.bitrix24.base_url', env('B24_BASE_URL', '')), '/');
        
        foreach ($dealIds as $dealId) {
            // Получаем детали сделки из БД
            $dealData = DealStageSnapshot::where('deal_id', $dealId)
                ->whereNotNull('deal_title')
                ->first();
            
            // Timeline: читаем все переходы для этой сделки из БД
            $timeline = $this->getDealTimeline((int) $dealId, $hrFunnel, $statusesCache, $stageColors);
            
            $deals[] = [
                'id' => (string) $dealId,
                'title' => $dealData->deal_title ?? 'Сделка #' . $dealId,
                'assigned' => (string) ($dealData->assigned_by_id ?? ''),
                'responsible' => $dealData->assigned_by_name ?? '',
                'responsible_url' => $dealData->assigned_by_id ? rtrim(config('services.bitrix24.profile_base_url', config('services.bitrix24.base_url')), '/') . '/company/personal/user/' . $dealData->assigned_by_id . '/' : '',
                'created' => '',
                'phone' => $dealData->deal_phone ?? '',
                'email' => $dealData->deal_email ?? '',
                'source' => $dealData->source_description ?? 'Не указан',
                'bitrix_url' => $baseUrl . '/crm/deal/details/' . $dealId . '/',
                'progress' => $this->calculateProgress(count($timeline)),
                'timeline' => $timeline,
            ];
        }
        
        return [
            'deals' => $deals,
            'stageName' => $stageId === 'COLD_SEARCH' ? '🧊 Холодный поиск' : ($hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId)),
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

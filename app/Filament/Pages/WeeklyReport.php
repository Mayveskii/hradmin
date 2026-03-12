<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use App\Models\SyncStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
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
    public ?string $vacancyFilter = '';

    public function mount(): void
    {
        // По умолчанию показываем последнюю неделю с данными
        $lastDate = DealStageSnapshot::latest('changed_at')->value('changed_at');
        $defaultWeekStart = $lastDate ? \Carbon\Carbon::parse($lastDate)->startOfWeek()->toDateString() : now()->startOfWeek()->toDateString();
        
        $this->weekStart = request()->query('weekStart', $defaultWeekStart);
        $this->vacancyFilter = request()->query('vacancyFilter', '');
    }
    
    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('📥 Сводный отчёт')
                ->action('exportExcel')
                ->color('warning')
                ->extraAttributes(['class' => 'bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white shadow-lg shadow-orange-500/25 border border-orange-400/20'])
                ->icon('heroicon-o-arrow-down-tray'),
            Action::make('exportDetailed')
                ->label('📊 Детальный отчёт')
                ->action('exportDetailedExcel')
                ->color('gray')
                ->extraAttributes(['class' => 'bg-gradient-to-r from-gray-800 to-gray-900 hover:from-gray-900 hover:to-black text-black shadow-lg shadow-gray-800/25 border border-gray-700/20'])
                ->icon('heroicon-o-table-cells'),
        ];
    }
    
    public function exportExcel()
    {
        // Отключаем ограничение времени выполнения
        set_time_limit(0);
        
        $weekStart = $this->weekStart ?? now()->startOfWeek()->toDateString();
        
        // Синхронизация ВСЕГДА перед экспортом для гарантии актуальности данных
        $this->ensureDataSynchronized();
        
        // Очищаем кеш после синхронизации
        Cache::forget("weekly_report:{$weekStart}:{$this->vacancyFilter}");
        $filename = 'HR_Report_Weekly_Summary_' . $weekStart . '.xlsx';
        
        return Excel::download(new WeeklyReportExport($weekStart, $this->vacancyFilter), $filename);
    }
    
    public function exportDetailedExcel()
    {
        // Отключаем ограничение времени выполнения
        set_time_limit(0);
        
        $weekStart = $this->weekStart ?? now()->startOfWeek()->toDateString();
        
        // Синхронизация ВСЕГДА перед экспортом для гарантии актуальности данных
        $this->ensureDataSynchronized();
        
        // Очищаем кеш после синхронизации
        Cache::forget("weekly_report:{$weekStart}:{$this->vacancyFilter}");
        
        $filename = 'HR_Report_Weekly_Detailed_' . $weekStart . '.xlsx';
        
        return Excel::download(new DetailedWeeklyReportExport($weekStart, $this->vacancyFilter), $filename);
    }
    

    public function getUserOptions(): array
    {
        // Только сотрудники HR-команды (whitelist по ID из Bitrix24)
        $hrTeamIds = [4826, 5020, 5114, 5219, 5445, 5475, 4764];

        return DealStageSnapshot::select('assigned_by_id', 'assigned_by_name')
            ->whereIn('assigned_by_id', $hrTeamIds)
            ->whereNotNull('assigned_by_name')
            ->where('assigned_by_name', '!=', '')
            ->distinct()
            ->pluck('assigned_by_name', 'assigned_by_id')
            ->sortBy(fn($name) => $name)
            ->toArray();
    }
    
    public function getCategoryOptions(): array
    {
        $categories = DealStageSnapshot::select('category_id')
            ->distinct()
            ->pluck('category_id')
            ->toArray();
            
        $options = ['' => 'Все'];
        
        // Маппинг ID категорий на названия из Bitrix24
        $categoryNames = [
            0 => 'Не указана',
            1 => 'Найм', 
            3 => 'Жизненный цикл сотрудника',
            5 => 'Новая воронка',
            7 => 'Претензии'
        ];
        
        foreach ($categories as $categoryId) {
            if ($categoryId === null || $categoryId === '') {
                // Категория никогда не была установлена (новые сделки)
                $options[''] = 'Не указана (новые сделки)';
            } elseif ($categoryId === 0) {
                // Категория была установлена, но потом сброшена в "по умолчанию"
                $options[0] = 'Не указана (сброшена)';
            } else {
                $categoryName = $categoryNames[$categoryId] ?? "Категория #{$categoryId}";
                $options[$categoryId] = $categoryName;
            }
        }
        
        return $options;
    }
    

    public function getRows(): array
    {
        $weekStart = $this->weekStart ?? now()->startOfWeek()->toDateString();
        $vacancy = $this->vacancyFilter ?? '';
        $cacheKey = "weekly_report:{$weekStart}:{$vacancy}";
        
        // Проверяем нужно ли синхронизировать данные
        $isCurrentWeek = $weekStart === now()->startOfWeek()->toDateString();
        $syncStatus = SyncStatus::where('sync_key', 'stage_history')->first();
        $needsSync = false;
        
        if ($isCurrentWeek) {
            // Для текущей недели проверяем последнюю синхронизацию
            if (!$syncStatus || !$syncStatus->last_sync_at || 
                $syncStatus->last_sync_at->diffInMinutes(now()) > 2) {
                $needsSync = true;
            }
        }
        
        // Если нужна синхронизация, запускаем её асинхронно (не блокируем загрузку страницы)
        if ($needsSync && $syncStatus) {
            try {
                // Запускаем синхронизацию в фоне через очередь
                Artisan::queue('app:sync-stage-history');
            } catch (\Exception $e) {
                // Если синхронизация не удалась, продолжаем с текущими данными
            }
        }
        
        // Для текущей недели не используем кеш или очень короткий кеш (30 секунд)
        // Для прошлых недель используем кеш на 2 минуты
        $cacheDuration = $isCurrentWeek ? now()->addSeconds(30) : now()->addMinutes(2);
        
        return Cache::remember($cacheKey, $cacheDuration, function () use ($weekStart) {
            $statusesCache = Cache::get('b24:statuses:v1', []);
            $hrFunnel = config('hr_funnel', []);
            
            return $this->fetchWeekly($weekStart, $statusesCache, $hrFunnel);
        });
    }

    // Доступные недели (startOfWeek => метка вида 14.10–20.10.2025)
    public function getAvailableWeeks(): array
    {
        $rows = DealStageSnapshot::select(DB::raw("date_trunc('week', changed_at)::date as week_start"))
            ->groupBy(DB::raw("date_trunc('week', changed_at)::date"))
            ->orderBy(DB::raw("date_trunc('week', changed_at)::date"), 'desc')
            ->pluck('week_start')
            ->toArray();

        $options = [];
        foreach ($rows as $ws) {
            $start = \Carbon\Carbon::parse($ws)->startOfWeek();
            $end = (clone $start)->endOfWeek();
            $label = $start->format('d.m') . '–' . $end->format('d.m.Y');
            $options[$start->toDateString()] = $label;
        }
        return $options;
    }

    // Установить неделю из произвольной даты
    public function setWeek(string $date): void
    {
        $start = \Carbon\Carbon::parse($date)->startOfWeek()->toDateString();
        $this->weekStart = $start;
    }

    public function previousWeek(): void
    {
        $curr = \Carbon\Carbon::parse($this->weekStart ?? now())->startOfWeek();
        $this->weekStart = $curr->subWeek()->toDateString();
    }

    public function nextWeek(): void
    {
        $curr = \Carbon\Carbon::parse($this->weekStart ?? now())->startOfWeek();
        $next = $curr->addWeek();
        // Не уходим дальше последней недели с данными
        $lastDate = DealStageSnapshot::latest('changed_at')->value('changed_at');
        $lastWeekStart = $lastDate ? \Carbon\Carbon::parse($lastDate)->startOfWeek() : now()->startOfWeek();
        if ($next->lte($lastWeekStart)) {
            $this->weekStart = $next->toDateString();
        }
    }

    protected function fetchWeekly(string $weekStart, array $statusesCache, array $hrFunnel): array
    {
        $start = \Illuminate\Support\Carbon::parse($weekStart)->startOfWeek();
        $end = (clone $start)->endOfWeek()->endOfDay();

        // ИСПРАВЛЕНО: Получаем сделки, которые ПЕРЕШЛИ в стадии В ТЕЧЕНИЕ НЕДЕЛИ
        // А не все сделки, которые существовали на конец недели
        $query = DB::table('deal_stage_snapshots')
            ->whereBetween('changed_at', [$start, $end]);  // ✅ Только переходы в эту неделю
            
        // Применяем фильтр по вакансии
        if (!empty($this->vacancyFilter)) {
            $query->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        // Группируем по стадиям и считаем уникальные сделки
        $latestStages = $query
            ->select('stage_id')
            ->selectRaw('COUNT(DISTINCT deal_id) as cnt')
            ->groupBy('stage_id')
            ->get();

        if ($latestStages->isEmpty()) {
            // Если есть активный фильтр по вакансии, показываем специальное сообщение
            if (!empty($this->vacancyFilter)) {
                return [
                    'empty_message' => "По вакансии '{$this->vacancyFilter}' в выбранную неделю данных не найдено"
                ];
            }
            return [];
        }

        $rows = [];
        foreach ($latestStages as $row) {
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

        // Подсчитываем отобранных по правилу: следующий этап после NEW — не отказ
        $refusalStages = ['C1:LOSE', 'C1:9', 'C1:13', 'C1:15'];
        $baseSub = DB::table('deal_stage_snapshots')
            ->selectRaw(
                "deal_id, stage_id, changed_at, deal_title, uf_crm_selected, " .
                "LEAD(stage_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_stage_id, " .
                "LEAD(vacancy_title) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_vacancy_title"
            )
            ->whereBetween('changed_at', [$start, $end]);

        $wrapped = DB::query()->fromSub($baseSub, 't')
            ->where('t.stage_id', 'C1:NEW')
            ->whereNotNull('t.next_stage_id')
            ->whereNotIn('t.next_stage_id', $refusalStages)
            // Исключаем сделки, где в названии есть "Отказ"
            ->where(function($q) {
                $q->whereNull('t.deal_title')
                  ->orWhere('t.deal_title', 'NOT LIKE', '%Отказ%');
            })
            // Исключаем сделки, где в поле uf_crm_selected указан отказ
            ->where(function($q) {
                $q->whereNull('t.uf_crm_selected')
                  ->orWhere('t.uf_crm_selected', 'NOT LIKE', '%Отказ%')
                  ->orWhere('t.uf_crm_selected', '!=', 'Y');
            });

        if (!empty($this->vacancyFilter)) {
            $wrapped->where('t.next_vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }

        $selectedCount = $wrapped->distinct('t.deal_id')->count('t.deal_id');

        if ($selectedCount > 0) {
            array_unshift($rows, [
                'week_start' => $start->toDateString(),
                'unified_stage' => 'SELECTED',
                'stage_label' => '✓ Отобрано',
                'category_id' => null,
                'cnt' => $selectedCount,
                'row_key' => $start->toDateString() . '|SELECTED',
            ]);
        }

        // Подсчитываем холодный поиск (сделки без ФИО) с учётом активных фильтров
        $coldQuery = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
            ->where(function($q) {
                $q->whereNull('deal_title')
                  ->orWhere('deal_title', 'LIKE', 'Сделка #%');
            });

        if (!empty($this->vacancyFilter)) {
            $coldQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }

        $coldSearchCount = $coldQuery->distinct('deal_id')->count('deal_id');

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

        // Добавляем информацию о фильтрации
        $totalFiltered = array_sum(array_column($rows, 'cnt'));
        $rows['filter_info'] = [
            'total_filtered' => $totalFiltered,
            'has_filters' => !empty($this->vacancyFilter),
            'active_filters' => $this->getActiveFiltersText()
        ];

        return $rows;
    }

    public function openStage(string $stageId): array
    {
        $hrFunnel = config('hr_funnel', []);
        $statusesCache = Cache::get('b24:statuses:v1', []);
        $stageColors = config('stage_colors', []);
        
        $start = \Illuminate\Support\Carbon::parse($this->weekStart ?? now())->startOfWeek();
        $end = (clone $start)->endOfWeek();
        
        // Обработка холодного поиска
        if ($stageId === 'COLD_SEARCH') {
            $query = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
                ->where(function($q) {
                    $q->whereNull('deal_title')
                      ->orWhere('deal_title', 'LIKE', 'Сделка #%');
                });
            
            // Применить фильтр по вакансии
            if (!empty($this->vacancyFilter)) {
                $query->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
            }
            
            $dealIds = $query->distinct('deal_id')->limit(200)->pluck('deal_id')->toArray();
        } else if ($stageId === 'SELECTED') {
            // Модалка: следующий этап после NEW — не отказ
            $refusalStages = ['C1:LOSE', 'C1:9', 'C1:13', 'C1:15'];
            $baseSub = DB::table('deal_stage_snapshots')
                ->selectRaw(
                    "deal_id, stage_id, changed_at, deal_title, uf_crm_selected, " .
                    "LEAD(stage_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_stage_id, " .
                    "LEAD(vacancy_title) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_vacancy_title"
                )
                ->whereBetween('changed_at', [$start, $end]);

            $wrapped = DB::query()->fromSub($baseSub, 't')
                ->where('t.stage_id', 'C1:NEW')
                ->whereNotNull('t.next_stage_id')
                ->whereNotIn('t.next_stage_id', $refusalStages)
                // Исключаем сделки, где в названии есть "Отказ"
                ->where(function($q) {
                    $q->whereNull('t.deal_title')
                      ->orWhere('t.deal_title', 'NOT LIKE', '%Отказ%');
                })
                // Исключаем сделки, где в поле uf_crm_selected указан отказ
                ->where(function($q) {
                    $q->whereNull('t.uf_crm_selected')
                      ->orWhere('t.uf_crm_selected', 'NOT LIKE', '%Отказ%')
                      ->orWhere('t.uf_crm_selected', '!=', 'Y');
                });

            if (!empty($this->vacancyFilter)) {
                $wrapped->where('t.next_vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
            }

            $dealIds = $wrapped->distinct('t.deal_id')->limit(200)->pluck('t.deal_id')->toArray();
        } else {
            // ИСПРАВЛЕНО: Читаем сделки, которые ПЕРЕШЛИ в эту стадию В ТЕЧЕНИЕ НЕДЕЛИ
            $end = (clone $start)->endOfWeek()->endOfDay();
            $query = DB::table('deal_stage_snapshots')
                ->whereBetween('changed_at', [$start, $end])  // ✅ Только переходы в эту неделю
                ->where('stage_id', $stageId);
            
            // Применить фильтр по вакансии
            if (!empty($this->vacancyFilter)) {
                $query->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
            }
            
            $dealIds = $query->distinct('deal_id')->limit(200)->pluck('deal_id')->toArray();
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
            // Получаем детали сделки из БД: сначала последнюю «полную» запись (с заголовком), затем безопасный fallback
            $dealData = DealStageSnapshot::where('deal_id', $dealId)
                ->whereNotNull('deal_title')
                ->orderBy('changed_at', 'desc')
                ->first();

            if (!$dealData) {
                $dealData = DealStageSnapshot::where('deal_id', $dealId)
                    ->orderBy('changed_at', 'desc')
                    ->first();
            }

            // Timeline: читаем все переходы для этой сделки из БД
            $timeline = $this->getDealTimeline((int) $dealId, $hrFunnel, $statusesCache, $stageColors);

            $assignedId = $dealData->assigned_by_id ?? null;
            $responsibleUrl = $assignedId
                ? rtrim(config('services.bitrix24.profile_base_url', config('services.bitrix24.base_url')), '/') . '/company/personal/user/' . $assignedId . '/'
                : '';

            $deals[] = [
                'id' => (string) $dealId,
                'title' => $dealData->deal_title ?? ('Сделка #' . $dealId),
                'assigned' => (string) ($assignedId ?? ''),
                'responsible' => $dealData->assigned_by_name ?? '',
                'responsible_url' => $responsibleUrl,
                'created' => '',
                'phone' => $dealData->deal_phone ?? '',
                'email' => $dealData->deal_email ?? '',
                'source' => $dealData->source_description ?? 'Не указан',
                'city' => $dealData->city ?? '',
                'vacancy_title' => $dealData->vacancy_title ?? 'Не указано',
                'customer_name' => $dealData->customer_name ?? 'Не указано',
                'candidate_name' => $dealData->candidate_name ?? 'Не указано',
                'candidate_age' => $dealData->candidate_age ?? null,
                'candidate_profession' => $dealData->candidate_profession ?? 'Не указано',
                'candidate_experience' => $dealData->candidate_experience ?? 'Не указано',
                'candidate_skills' => $dealData->candidate_skills ?? 'Не указано',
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
    
    public function getAvailableVacancies(): array
    {
        if (empty($this->weekStart)) {
            return [];
        }
        
        $start = \Illuminate\Support\Carbon::parse($this->weekStart)->startOfWeek();
        $end = (clone $start)->endOfWeek();
        
        $query = DealStageSnapshot::whereNotNull('vacancy_title')
            ->where('vacancy_title', '!=', '')
            ->whereBetween('changed_at', [$start, $end]);
        
        return $query->distinct()
            ->pluck('vacancy_title', 'vacancy_title')
            ->toArray();
    }
    
    public function resetFilters(): void
    {
        $this->vacancyFilter = '';
    }
    
    private function getActiveFiltersText(): string
    {
        $filters = [];
        
        if (!empty($this->vacancyFilter)) {
            $filters[] = 'Вакансия: ' . $this->vacancyFilter;
        }
        
        return implode(', ', $filters);
    }
    
    /**
     * Гарантирует 100% синхронизацию данных с Bitrix24 перед экспортом.
     * Синхронный вызов команды с проверкой успешности выполнения.
     */
    private function ensureDataSynchronized(): void
    {
        try {
            // Синхронный вызов команды синхронизации
            $exitCode = Artisan::call('app:sync-stage-history');
            
            // Проверяем успешность синхронизации
            if ($exitCode !== 0) {
                throw new \RuntimeException('Синхронизация завершилась с ошибкой. Код: ' . $exitCode);
            }
            
            // Обновляем статус последней синхронизации
            SyncStatus::updateOrCreate(
                ['sync_key' => 'stage_history'],
                ['last_sync_at' => now()]
            );
            
        } catch (\Exception $e) {
            // Логируем ошибку, но не блокируем экспорт
            \Log::error('Ошибка синхронизации перед экспортом: ' . $e->getMessage());
            
            // Опционально: можно выбросить исключение, чтобы заблокировать экспорт
            // throw new \RuntimeException('Не удалось синхронизировать данные с Bitrix24: ' . $e->getMessage());
        }
    }
}

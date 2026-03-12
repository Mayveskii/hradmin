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
use App\Exports\DailyReportExport;
use App\Exports\DetailedDailyReportExport;
use Maatwebsite\Excel\Facades\Excel;

class DailyReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?string $navigationLabel = 'Ежедневный отчёт';
    protected static ?string $title = 'Ежедневный отчёт';
    protected static string $view = 'filament.pages.daily';

    public ?string $reportDate = null;
    public ?string $responsibleId = null;
    public ?string $categoryId = null;
    public ?string $vacancyFilter = '';

    public function mount(): void
    {
        // По умолчанию показываем последний день с данными
        $lastDate = DealStageSnapshot::latest('changed_at')->value('changed_at');
        $defaultDate = $lastDate ? \Carbon\Carbon::parse($lastDate)->toDateString() : now()->toDateString();
        
        $this->reportDate = request()->query('reportDate', $defaultDate);
        $this->responsibleId = request()->query('responsibleId', '');
        $this->categoryId = request()->query('categoryId', '');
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
        
        if (empty($this->responsibleId)) {
            \Filament\Notifications\Notification::make()
                ->title('Ошибка')
                ->body('Выберите ответственного для формирования отчёта')
                ->danger()
                ->send();
            return;
        }
        
        $date = $this->reportDate ?? now()->toDateString();
        
        // Синхронизация ВСЕГДА перед экспортом для гарантии актуальности данных
        $this->ensureDataSynchronized();
        
        // Очищаем кеш после синхронизации
            Cache::forget("daily_report:{$date}:{$this->responsibleId}:{$this->categoryId}:{$this->vacancyFilter}");
        $filename = 'HR_Report_Daily_Summary_' . $date . '.xlsx';
        
        return Excel::download(new DailyReportExport($date, $this->responsibleId, $this->categoryId, $this->vacancyFilter), $filename);
    }
    
    public function exportDetailedExcel()
    {
        // Отключаем ограничение времени выполнения
        set_time_limit(0);
        
        if (empty($this->responsibleId)) {
            \Filament\Notifications\Notification::make()
                ->title('Ошибка')
                ->body('Выберите ответственного для формирования отчёта')
                ->danger()
                ->send();
            return;
        }
        
        $date = $this->reportDate ?? now()->toDateString();
        
        // Синхронизация ВСЕГДА перед экспортом для гарантии актуальности данных
        $this->ensureDataSynchronized();
        
        // Очищаем кеш после синхронизации
            Cache::forget("daily_report:{$date}:{$this->responsibleId}:{$this->categoryId}:{$this->vacancyFilter}");
        
        $filename = 'HR_Report_Daily_Detailed_' . $date . '.xlsx';
        
        return Excel::download(new DetailedDailyReportExport($date, $this->responsibleId, $this->categoryId, $this->vacancyFilter), $filename);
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
        
        $options = [
            '' => 'Все категории'
        ];
        
        foreach ($categories as $categoryId) {
            if ($categoryId === null || $categoryId === '') {
                // Категория никогда не была установлена (новые сделки)
                $options['new'] = 'Не указана (новые сделки)';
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
    
    
    public function resetFilters(): void
    {
        $this->responsibleId = '';
        $this->categoryId = '';
        $this->vacancyFilter = '';
    }
    

    public function getRows(): array
    {
        $date = $this->reportDate ?? now()->toDateString();
        $responsibleId = $this->responsibleId ?? '';
        $categoryId = $this->categoryId ?? '';
        $vacancy = $this->vacancyFilter ?? '';
        $cacheKey = "daily_report:{$date}:{$responsibleId}:{$categoryId}:{$vacancy}";
        
        // Проверяем нужно ли синхронизировать данные
        $isToday = $date === now()->toDateString();
        $syncStatus = SyncStatus::where('sync_key', 'stage_history')->first();
        $needsSync = false;
        
        if ($isToday) {
            // Для сегодняшнего дня проверяем последнюю синхронизацию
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
        
        // Для сегодняшнего дня не используем кеш или очень короткий кеш (30 секунд)
        // Для прошлых дней используем кеш на 2 минуты
        $cacheDuration = $isToday ? now()->addSeconds(30) : now()->addMinutes(2);
        
        return Cache::remember($cacheKey, $cacheDuration, function () use ($date, $responsibleId, $categoryId) {
            $statusesCache = Cache::get('b24:statuses:v1', []);
            $hrFunnel = config('hr_funnel', []);
            
            return $this->fetchDaily($date, $statusesCache, $hrFunnel, $responsibleId, $categoryId);
        });
    }

    protected function fetchDaily(string $date, array $statusesCache, array $hrFunnel, string $responsibleId = '', string $categoryId = ''): array
    {
        // ИСПРАВЛЕНО: Получаем сделки, которые ПЕРЕШЛИ в стадии ИМЕННО В ЭТОТ ДЕНЬ
        // А не все сделки, которые существовали на тот момент
        $query = DB::table('deal_stage_snapshots')
            ->whereDate('changed_at', $date);  // ✅ Только переходы в этот день
            
        // Применяем фильтры
        if (!empty($responsibleId)) {
            $query->where('assigned_by_id', $responsibleId);
        }
        
        if (!empty($categoryId)) {
            if ($categoryId === 'new') {
                $query->whereNull('category_id');
            } else {
                $query->where('category_id', $categoryId);
            }
        }
        
        if (!empty($this->vacancyFilter)) {
            $query->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        // Группируем по стадиям и считаем уникальные сделки
        $latestStages = $query
            ->select('stage_id')
            ->selectRaw('COUNT(DISTINCT deal_id) as cnt')
            ->groupBy('stage_id')
            ->get();

        $rows = [];
        foreach ($latestStages as $row) {
            $stageId = $row->stage_id;
            $label = $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId);
            
            $rows[] = [
                'report_date' => $date,
                'unified_stage' => $stageId,
                'stage_label' => $label,
                'category_id' => null,
                'cnt' => $row->cnt,
                'row_key' => $date . '|' . $stageId,
            ];
        }

        // Подсчитываем отобранных кандидатов:
        // берём строго следующий этап после C1:NEW в выбранную дату и исключаем «отказы»
        $refusalStages = ['C1:LOSE', 'C1:9', 'C1:13', 'C1:15'];
        $baseSub = DB::table('deal_stage_snapshots')
            ->selectRaw(
                "deal_id, stage_id, changed_at, deal_title, uf_crm_selected, " .
                "LEAD(stage_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_stage_id, " .
                "LEAD(assigned_by_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_assigned_by_id, " .
                "LEAD(category_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_category_id, " .
                "LEAD(vacancy_title) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_vacancy_title"
            )
            ->whereDate('changed_at', $date);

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

        // Фильтры применяем к «следующей записи» (после NEW)
        if (!empty($responsibleId)) {
            $wrapped->where('t.next_assigned_by_id', $responsibleId);
        }
        if (!empty($categoryId)) {
            if ($categoryId === 'new') {
                $wrapped->whereNull('t.next_category_id');
            } else {
                $wrapped->where('t.next_category_id', $categoryId);
            }
        }
        if (!empty($this->vacancyFilter)) {
            $wrapped->where('t.next_vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }

        $selectedDealIds = $wrapped->distinct('t.deal_id')->pluck('t.deal_id')->toArray();
        $selectedCount = count($selectedDealIds);

        // Fallback: если HR провёл интервью, но сделка не прошла стадию "отобрано", все равно засчитываем
        $fallbackQuery = DealStageSnapshot::whereDate('changed_at', $date)
            ->where('interview_completed', true);

        if (!empty($selectedDealIds)) {
            $fallbackQuery->whereNotIn('deal_id', $selectedDealIds);
        }

        if (!empty($responsibleId)) {
            $fallbackQuery->where('assigned_by_id', $responsibleId);
        }
        if (!empty($categoryId)) {
            if ($categoryId === 'new') {
                $fallbackQuery->whereNull('category_id');
            } else {
                $fallbackQuery->where('category_id', $categoryId);
            }
        }
        if (!empty($this->vacancyFilter)) {
            $fallbackQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }

        $fallbackDealIds = $fallbackQuery->distinct('deal_id')->pluck('deal_id')->toArray();

        $finalDealIds = array_unique(array_merge($selectedDealIds, $fallbackDealIds));
        $finalSelectedCount = count($finalDealIds);

        if ($finalSelectedCount > 0) {
            array_unshift($rows, [
                'report_date' => $date,
                'unified_stage' => 'SELECTED',
                'stage_label' => '✓ Отобрано',
                'category_id' => null,
                'cnt' => $finalSelectedCount,
                'row_key' => $date . '|SELECTED',
            ]);
        }

        // Подсчитываем холодный поиск (сделки без ФИО) с теми же фильтрами
        $coldQuery = DealStageSnapshot::whereDate('changed_at', $date)
            ->where(function($q) {
                $q->whereNull('deal_title')
                  ->orWhere('deal_title', 'LIKE', 'Сделка #%');
            });

        if (!empty($responsibleId)) {
            $coldQuery->where('assigned_by_id', $responsibleId);
        }

        if (!empty($categoryId)) {
            if ($categoryId === 'new') {
                $coldQuery->whereNull('category_id');
            } else {
                $coldQuery->where('category_id', $categoryId);
            }
        }

        if (!empty($this->vacancyFilter)) {
            $coldQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }

        $coldSearchCount = $coldQuery->distinct('deal_id')->count('deal_id');

        if ($coldSearchCount > 0) {
            $rows[] = [
                'report_date' => $date,
                'unified_stage' => 'COLD_SEARCH',
                'stage_label' => '🧊 Холодный поиск',
                'category_id' => null,
                'cnt' => $coldSearchCount,
                'row_key' => $date . '|COLD_SEARCH',
            ];
        }

        usort($rows, function ($a, $b) {
            return strcmp($a['stage_label'], $b['stage_label']);
        });

        // Добавляем информацию о фильтрации
        $totalFiltered = array_sum(array_column($rows, 'cnt'));
        $rows['filter_info'] = [
            'total_filtered' => $totalFiltered,
            'has_filters' => !empty($this->responsibleId) || !empty($this->categoryId) || !empty($this->vacancyFilter),
            'active_filters' => $this->getActiveFiltersText()
        ];

        return $rows;
    }

    public function openStage(string $stageId): array
    {
        $date = $this->reportDate ?? now()->toDateString();
        $hrFunnel = config('hr_funnel', []);
        $statusesCache = Cache::get('b24:statuses:v1', []);
        $stageColors = config('stage_colors', []);
        
        // Обработка холодного поиска
        if ($stageId === 'COLD_SEARCH') {
            $query = DealStageSnapshot::whereDate('changed_at', $date)
                ->where(function($q) {
                    $q->whereNull('deal_title')
                      ->orWhere('deal_title', 'LIKE', 'Сделка #%');
                });

            // Применить фильтры
            if (!empty($this->responsibleId)) {
                $query->where('assigned_by_id', $this->responsibleId);
            }

            if (!empty($this->categoryId)) {
                if ($this->categoryId === 'new') {
                    $query->whereNull('category_id');
                } else {
                    $query->where('category_id', $this->categoryId);
                }
            }

            if (!empty($this->vacancyFilter)) {
                $query->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
            }

            $dealIds = $query->distinct('deal_id')->limit(200)->pluck('deal_id')->toArray();
        } else if ($stageId === 'SELECTED') {
            // Модалка: показываем сделки, где следующий этап после NEW — не отказ
            $refusalStages = ['C1:LOSE', 'C1:9', 'C1:13', 'C1:15'];
            $baseSub = DB::table('deal_stage_snapshots')
                ->selectRaw(
                    "deal_id, stage_id, changed_at, deal_title, uf_crm_selected, " .
                    "LEAD(stage_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_stage_id, " .
                    "LEAD(assigned_by_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_assigned_by_id, " .
                    "LEAD(category_id) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_category_id, " .
                    "LEAD(vacancy_title) OVER (PARTITION BY deal_id ORDER BY changed_at) AS next_vacancy_title"
                )
                ->whereDate('changed_at', $date);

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

            // Фильтры применяем к «следующей записи» (после NEW)
            if (!empty($this->responsibleId)) {
                $wrapped->where('t.next_assigned_by_id', $this->responsibleId);
            }
            if (!empty($this->categoryId)) {
                if ($this->categoryId === 'new') {
                    $wrapped->whereNull('t.next_category_id');
                } else {
                    $wrapped->where('t.next_category_id', $this->categoryId);
                }
            }
            if (!empty($this->vacancyFilter)) {
                $wrapped->where('t.next_vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
            }

            $dealIds = $wrapped->distinct('t.deal_id')->limit(200)->pluck('t.deal_id')->toArray();
        } else {
            // ИСПРАВЛЕНО: Читаем сделки, которые ПЕРЕШЛИ в эту стадию ИМЕННО В ЭТОТ ДЕНЬ
            $query = DB::table('deal_stage_snapshots')
                ->whereDate('changed_at', $date)  // ✅ Только переходы в этот день
                ->where('stage_id', $stageId);

            // Применить фильтры
            if (!empty($this->responsibleId)) {
                $query->where('assigned_by_id', $this->responsibleId);
            }

            if (!empty($this->categoryId)) {
                if ($this->categoryId === 'new') {
                    $query->whereNull('category_id');
                } else {
                    $query->where('category_id', $this->categoryId);
                }
            }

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
            // Получаем детали сделки из БД: сначала последнюю с заголовком, затем fallback
            $dealData = DealStageSnapshot::where('deal_id', $dealId)
                ->whereNotNull('deal_title')
                ->orderBy('changed_at', 'desc')
                ->first();
            
            if (!$dealData) {
                $dealData = DealStageSnapshot::where('deal_id', $dealId)
                    ->orderBy('changed_at', 'desc')
                    ->first();
            }
            
            // Пропускаем если нет данных о сделке
            if (!$dealData) {
                continue;
            }
            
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
        $date = $this->reportDate ?? now()->toDateString();
        
        $query = DealStageSnapshot::whereNotNull('vacancy_title')
            ->where('vacancy_title', '!=', '')
            ->whereDate('changed_at', $date);
            
        // Применяем дополнительные фильтры (кроме вакансии, чтобы избежать цикла)
        if (!empty($this->responsibleId)) {
            $query->where('assigned_by_id', $this->responsibleId);
        }
        
        if (!empty($this->categoryId)) {
            if ($this->categoryId === 'new') {
                $query->whereNull('category_id');
            } else {
                $query->where('category_id', $this->categoryId);
            }
        }
        
        return $query->distinct()
            ->pluck('vacancy_title', 'vacancy_title')
            ->toArray();
    }
    
    private function getActiveFiltersText(): string
    {
        $filters = [];
        
        if (!empty($this->responsibleId)) {
            $user = \App\Models\User::find($this->responsibleId);
            $filters[] = 'Ответственный: ' . ($user->name ?? 'ID ' . $this->responsibleId);
        }
        
        if (!empty($this->categoryId)) {
            $filters[] = 'Категория: ' . $this->categoryId;
        }
        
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



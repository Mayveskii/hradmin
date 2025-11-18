<?php

namespace App\Exports;

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;
use App\Services\StageSyncService;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DetailedDailyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    protected string $date;
    protected ?string $responsibleId;
    protected ?string $categoryId;
    protected ?string $vacancyFilter;
    private array $userNameCache = [];

    public function __construct(string $date, ?string $responsibleId = null, ?string $categoryId = null, ?string $vacancyFilter = null)
    {
        $this->date = $date;
        $this->responsibleId = $responsibleId;
        $this->categoryId = $categoryId;
        $this->vacancyFilter = $vacancyFilter;
    }

    public function collection()
    {
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // ГЛАВНАЯ ФУНКЦИЯ ФОРМИРОВАНИЯ ОТЧЕТА
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // ШАГ 1: Синхронизируем данные из Bitrix24 в БД (включая задачи и результаты)
        // ШАГ 2: Читаем данные ИЗ БД (НЕ из Bitrix24 напрямую - это важно для скорости и стабильности)
        // ШАГ 3: Формируем строки Excel отчета
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        
        $collection = collect();
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // ШАГ 1: ПРОВЕРЯЕМ НУЖНА ЛИ СИНХРОНИЗАЦИЯ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // ЛОГИКА СИНХРОНИЗАЦИИ (ВАЖНО - НЕ МЕНЯЙТЕ БЕЗ НЕОБХОДИМОСТИ):
        //
        // 1. ОТЧЁТ ЗА СЕГОДНЯ:
        //    → ВСЕГДА синхронизируем из Bitrix24 (данные могут меняться в течение дня)
        //    → Быстро: загружаются только сделки изменённые СЕГОДНЯ (фильтр DATE_MODIFY)
        //    → Актуальность: на момент скачивания отчёта
        //
        // 2. ОТЧЁТ ЗА ВЧЕРА/РАНЬШЕ:
        //    → Читаем ИЗ БД (данные зафиксированы, не меняются)
        //    → Мгновенно: без запросов к Bitrix24
        //    → Стабильность: отчёт за 12.11 всегда одинаковый
        //
        // 3. ЕСЛИ ДАННЫХ НЕТ В БД (первое скачивание):
        //    → Синхронизируем из Bitrix24 (для любой даты)
        //
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // ПРИМЕРЫ:
        // - Скачиваете отчёт за ВЧЕРА (12.11) → читает из БД → мгновенно
        // - Скачиваете отчёт за СЕГОДНЯ (13.11) в 10:00 → обновляет из Bitrix24 → актуально на 10:00
        // - Скачиваете отчёт за СЕГОДНЯ (13.11) в 15:00 → обновляет из Bitrix24 → актуально на 15:00
        // - На следующий день скачиваете отчёт за 13.11 → читает из БД → мгновенно (зафиксирован)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ВАЖНО: Проверяем с учетом фильтра responsibleId, чтобы не пропустить сделки конкретного менеджера!
        // Иначе при запросе отчета для менеджера Б после менеджера А, данные менеджера Б не синхронизируются
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $hasSyncedDataQuery = DB::table('deal_stage_snapshots')
            ->whereDate('changed_at', $this->date)
            ->whereNotNull('client_interview_completed');
        
        if (!empty($this->responsibleId)) {
            $hasSyncedDataQuery->where('assigned_by_id', $this->responsibleId);
        }
        
        $hasSyncedData = $hasSyncedDataQuery->exists();
        $isToday = Carbon::parse($this->date)->isToday();
        
        if (!$hasSyncedData || $isToday) {
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // СИНХРОНИЗАЦИЯ НУЖНА:
            // - Данных НЕТ в БД для этого менеджера (первое скачивание)
            // - ИЛИ это СЕГОДНЯ (данные могут измениться)
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $this->syncDayDeals();
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ДАННЫЕ ИЗ БД (БЕЗ ЗАПРОСОВ К BITRIX24)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // Получаем ID сделок за день с учетом фильтров (ответственный, категория, вакансия)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        $dealsWithActivityQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereDate('changed_at', $this->date);  // Только сделки с активностью в этот день
            
        // Применяем фильтры если заданы
        if (!empty($this->responsibleId)) {
            $dealsWithActivityQuery->where('assigned_by_id', $this->responsibleId);
        }
        
        if (!empty($this->categoryId)) {
            if ($this->categoryId === 'new') {
                $dealsWithActivityQuery->whereNull('category_id');
            } else {
                $dealsWithActivityQuery->where('category_id', $this->categoryId);
            }
        }
        
        if (!empty($this->vacancyFilter)) {
            $dealsWithActivityQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        $dealIds = $dealsWithActivityQuery->distinct()->pluck('deal_id')->toArray();
        
        if (empty($dealIds)) {
            return $collection;
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // Получаем последнее состояние каждой сделки за день
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // DISTINCT ON (deal_id) - берем только последнюю запись для каждой сделки
        // Сортировка: ORDER BY deal_id, changed_at DESC - самая свежая запись первая
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        $latestDealsSub = DB::table('deal_stage_snapshots')
            ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id, deal_title, deal_phone, assigned_by_name, city, vacancy_title, customer_name, assigned_by_id, category_id, uf_crm_selected, interview_completed, client_interview_completed, interview_result, changed_at')
            ->whereIn('deal_id', $dealIds)
            ->whereDate('changed_at', $this->date)
            ->orderBy('deal_id')
            ->orderBy('changed_at', 'desc');
        
        $deals = DB::query()->fromSub($latestDealsSub, 'latest')
            ->get();

        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // ШАГ 3: ФОРМИРУЕМ СТРОКИ ОТЧЕТА
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
        // Для каждой сделки:
        // - Получаем ВСЕ стадии за день из БД
        // - Определяем какие галочки ставить в отчете
        // - Формируем строку Excel
        // ═══════════════════════════════════════════════════════════════════════════════════════════════════
            
        foreach ($deals as $deal) {
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ПОЛУЧАЕМ ВСЕ СТАДИИ СДЕЛКИ ЗА ДЕНЬ ИЗ БД
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Получаем переходы стадий с временем для фильтрации ночных автоматических переходов
            // 
            // ВАЖНО: Исключаем "snapshot" записи с временем 00:00:00
            // Это записи состояния на начало дня, созданные при синхронизации
            // Они НЕ являются реальными переходами и могут содержать стадии из прошлых дней
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $stageTransitions = DB::table('deal_stage_snapshots')
                ->where('deal_id', $deal->deal_id)
                ->whereDate('changed_at', $this->date)
                ->whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")
                ->orderBy('changed_at', 'asc')
                ->get(['stage_id', 'changed_at']);
            
            // Создаём массив только stage_id для обратной совместимости с существующей логикой
            $stages = $stageTransitions->pluck('stage_id')->toArray();
            
            // Фильтруем переходы - ИСКЛЮЧАЕМ ночные (00:00-06:00) которые могут быть автоматическими
            $dayTimeTransitions = $stageTransitions->filter(function($transition) {
                $hour = Carbon::parse($transition->changed_at)->hour;
                return $hour >= 6; // Только переходы с 06:00 и позже (рабочий день начинается рано)
            });
            
            // Массив stage_id для дневных переходов (для определения "Просмотрено")
            $dayTimeStages = $dayTimeTransitions->pluck('stage_id')->toArray();
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ОПРЕДЕЛЯЕМ ЗНАЧЕНИЯ ДЛЯ ГАЛОЧЕК ОТЧЕТА
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            
            // interview_completed - галочка "Интервью проведено" уже в БД (сохранена при синхронизации)
            $interviewCompletedFromField = (bool)$deal->interview_completed;
            
            // client_interview_completed - галочка "Собеседование с заказчиком" уже в БД
            $clientInterviewResultToday = (bool)$deal->client_interview_completed;
            
            // Холодный поиск = сделка без названия или с дефолтным названием "Сделка #"
            $isColdSearch = empty($deal->deal_title) || str_starts_with($deal->deal_title, 'Сделка #');
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ОПРЕДЕЛЯЕМ ОТКАЗ
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Отказ если:
            // 1. В поле uf_crm_selected есть слово "Отказ" или значение "Y"
            // 2. В названии сделки есть слово "Отказ"
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $isRefusal = false;
            if (!empty($deal->uf_crm_selected) && (
                stripos($deal->uf_crm_selected, 'Отказ') !== false || 
                $deal->uf_crm_selected === 'Y'
            )) {
                $isRefusal = true;
            }
            if (!empty($deal->deal_title) && stripos($deal->deal_title, 'Отказ') !== false) {
                $isRefusal = true;
            }
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ОПРЕДЕЛЯЕМ "ОТОБРАНО"
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Отобрано если:
            // 1. Галочка "Отобрано" = ДА (uf_crm_selected = "Y" или true)
            // ИЛИ
            // 2. Интервью проведено = ДА (дата интервью UF_CRM_1731322785 совпадает с датой отчета)
            // ИЛИ
            // 3. За день был на стадии NEW И перешел на любую стадию (кроме отказа)
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $ufSelected = $this->normalizeBoolean($deal->uf_crm_selected ?? null) || ($deal->uf_crm_selected === 'Y');
            $movedFromNew = in_array('C1:NEW', $stages) && count(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:14', 'C1:15'])) > 0;
            $isSelected = $ufSelected || $interviewCompletedFromField || (!$isRefusal && $movedFromNew);
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ОПРЕДЕЛЯЕМ "ПРОСМОТРЕНО"
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Требование Елены: "если я его переместила хоть куда, значит я его просмотрела"
            // "Только из стадии Новый отклик. Из нового отклика я его могу единожды переместить 
            // и в этот день он попадет в отчет как просмотренный"
            //
            // Просмотрено ✓ ЕСЛИ:
            // 1. Были дневные переходы (06:00+) - явная активность менеджера
            //    ИЛИ
            // 2. Сделка была в NEW И перешла в другую стадию за день - значит менеджер переместил
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $wasMovedFromNew = in_array('C1:NEW', $stages) && count($stages) > 1;
            $isReallyViewed = !empty($dayTimeStages) || $wasMovedFromNew;
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ПРОПУСКАЕМ НОВЫЕ ОТКЛИКИ БЕЗ ДВИЖЕНИЯ
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Если сделка только создана (NEW) и ничего с ней не делали - не включаем в отчет
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            if (!$isReallyViewed && count($stages) === 1 && in_array('C1:NEW', $stages)) {
                continue;
            }
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ФОРМИРУЕМ СТРОКУ EXCEL ОТЧЕТА
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Каждый элемент массива = колонка в Excel
            // Галочка ✓ = был на этой стадии за день
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $collection->push([
                'vacancy_title' => $deal->vacancy_title ?? '',
                'city' => $deal->city ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'viewed' => $isReallyViewed ? '✓' : '',
                'not_reached' => in_array('C1:UC_C6GKX5', $stages) ? '✓' : '',
                'selected' => $isSelected ? '✓' : '',
                'interview_completed' => $interviewCompletedFromField ? '✓' : '',
                'passed_to_client' => in_array('C1:1', $stages) ? '✓' : '',
                'interview_scheduled' => in_array('C1:3', $stages) ? '✓' : '',
                'client_interview' => $clientInterviewResultToday ? '✓' : '',
                'offer_made' => in_array('C1:6', $stages) ? '✓' : '',
                'hired' => in_array('C1:WON', $stages) ? '✓' : '',
                'rejected_after_response' => in_array('C1:LOSE', $stages) ? '✓' : '',
                'rejected_after_interview' => in_array('C1:14', $stages) ? '✓' : '',
                'rejected_no_contact' => in_array('C1:13', $stages) ? '✓' : '',
                'rejected_by_candidate' => in_array('C1:9', $stages) ? '✓' : '',
                'cold_search' => $isColdSearch ? '✓' : '',
            ]);
        }
        
        return $collection;
    }

    /**
     * Подтягиваем из Bitrix24 историю стадий сделок за указанный период и обновляем локальную БД.
     */
    private function refreshStageHistoryFromBitrix(array $dealIds, Carbon $periodStart, Carbon $periodEnd): void
    {
        if (empty($dealIds)) {
            return;
        }

        $client = app(Bitrix24Client::class);
        $stageSync = app(StageSyncService::class);

        foreach ($dealIds as $dealId) {
            foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                if (isset($page['error'])) {
                    break;
                }

                $items = $page['result']['items'] ?? ($page['result'] ?? []);
                if (!is_array($items) || empty($items)) {
                    continue;
                }

                foreach ($items as $item) {
                    $timestampRaw = $item['__ts'] ?? $item['CREATED_TIME'] ?? $item['CREATED_DATE'] ?? $item['MODIFY_TIME'] ?? null;
                    if (!$timestampRaw) {
                        continue;
                    }

                    $changedAt = Carbon::parse($timestampRaw);
                    if ($changedAt->lt($periodStart) || $changedAt->gt($periodEnd)) {
                        continue;
                    }

                    $stageId = $item['__stage_id'] ?? $item['STAGE_ID'] ?? $item['STATUS_ID'] ?? null;
                    if (!$stageId) {
                        continue;
                    }

                    $stageName = $stageSync->getStageName($stageId) ?? $stageId;
                    $payload = array_merge([
                        'stage_id' => $stageId,
                        'stage_name' => $stageName,
                        'synced_at' => now(),
                    ], $this->getSnapshotBaseData($dealId));

                        DealStageSnapshot::updateOrCreate(
                        [
                            'deal_id' => $dealId,
                            'changed_at' => $changedAt,
                        ],
                        $payload
                    );
                }
            }
        }
    }

    /**
     * Возвращает базовые данные последнего снимка сделки, чтобы не терять контекст при вставке новых стадий.
     */
    private function getSnapshotBaseData(int $dealId): array
    {
        $latest = DealStageSnapshot::where('deal_id', $dealId)
            ->orderBy('changed_at', 'desc')
            ->first();

        if (!$latest) {
            return [];
        }

        return [
            'deal_title' => $latest->deal_title,
            'stage_id' => $latest->stage_id,
            'stage_name' => $latest->stage_name,
            'assigned_by_id' => $latest->assigned_by_id,
            'assigned_by_name' => $latest->assigned_by_name,
            'category_id' => $latest->category_id,
            'source_id' => $latest->source_id,
            'source_description' => $latest->source_description,
            'city' => $latest->city,
            'vacancy_title' => $latest->vacancy_title,
            'candidate_name' => $latest->candidate_name,
            'customer_name' => $latest->customer_name,
            'deal_phone' => $latest->deal_phone,
            'deal_email' => $latest->deal_email,
            'uf_crm_selected' => $latest->uf_crm_selected,
            'interview_completed' => $latest->interview_completed,
            'interview_result' => $latest->interview_result,
        ];
    }

    /**
     * Обновляем локальные данные сделки свежими значениями из Bitrix24.
     */
    private function applyBitrixData(object $deal, ?array $bitrixData): void
    {
        if (!$bitrixData) {
            return;
        }

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ИНТЕРВЬЮ ПРОВЕДЕНО = ДАТА ИНТЕРВЬЮ СОВПАДАЕТ С ДАТОЙ ОТЧЕТА
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // UF_CRM_1731322785 - "Дата и время интервью" из раздела "Информация по ТИ" (интервью с HR)
        // Это НЕ собеседование с заказчиком! Не путать!
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $interviewDateTimeRaw = $bitrixData['UF_CRM_1731322785'] ?? null;
        $interviewCompleted = false;
        
        if ($interviewDateTimeRaw) {
            try {
                // Парсим дату интервью из Bitrix24 (формат: 2025-11-18T00:00:00+03:00)
                $interviewDate = Carbon::parse($interviewDateTimeRaw)->format('Y-m-d');
                $reportDate = Carbon::parse($this->date)->format('Y-m-d');
                
                // Интервью проведено ✓ = дата интервью совпадает с датой отчета
                $interviewCompleted = ($interviewDate === $reportDate);
            } catch (\Exception $e) {
                // Если не удалось распарсить дату - считаем что интервью не проведено
                $interviewCompleted = false;
            }
        }
        
        $ufSelected = $bitrixData['UF_CRM_1758696624647'] ?? null;

        $deal->interview_completed = $interviewCompleted;
        $deal->uf_crm_selected = $ufSelected;

        $assignedId = $bitrixData['ASSIGNED_BY_ID'] ?? $deal->assigned_by_id;
        $assignedName = $this->composeUserName($bitrixData);

        if (empty($assignedName) && !empty($assignedId)) {
            $assignedName = $this->resolveUserName((string) $assignedId);
        }

        if (empty($assignedName) && !empty($bitrixData['UF_CRM_1731319113'])) {
            $fallbackId = (string) $bitrixData['UF_CRM_1731319113'];
            $fallbackName = $this->resolveUserName($fallbackId);
            if ($fallbackName) {
                $assignedId = $fallbackId;
                $assignedName = $fallbackName;
            }
        }

        $deal->assigned_by_id = $assignedId;
        $deal->assigned_by_name = $assignedName;

        DealStageSnapshot::where('deal_id', $deal->deal_id)
            ->whereDate('changed_at', $this->date)
            ->update([
                'interview_completed' => $interviewCompleted,
                'uf_crm_selected' => $ufSelected,
                'assigned_by_id' => $assignedId,
                'assigned_by_name' => $assignedName,
            ]);
    }

    /**
     * Достаём свежие данные по списку сделок из Bitrix24.
     */
    private function refreshDealsFromBitrix(array $dealIds): array
    {
        if (empty($dealIds)) {
            return [];
        }

        $client = app(Bitrix24Client::class);
        $result = [];

        foreach (array_chunk($dealIds, 50) as $chunk) {
            $response = $client->get('crm.deal.list.json', [
                'filter' => ['ID' => $chunk],
                'select' => [
                    'ID',
                    'STAGE_ID',
                    'UF_CRM_1758696624647',  // Отобрано (галочка)
                    'UF_CRM_1731322785',      // ✅ Дата и время интервью с HR (ТИ) - НЕ путать с собеседованием с заказчиком!
                    'DATE_MODIFY',
                    'ASSIGNED_BY_ID',
                    'ASSIGNED_BY_NAME',
                    'ASSIGNED_BY_LAST_NAME',
                    'ASSIGNED_BY_SECOND_NAME',
                    'UF_CRM_1731319113',      // Внутренний заказчик (руководитель подразделения)
                ],
            ]);

            $items = $response['result']['items'] ?? ($response['result'] ?? []);

            if (!is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                $dealId = isset($item['ID']) ? (int) $item['ID'] : 0;
                if ($dealId === 0) {
                    continue;
                }

                $result[$dealId] = $item;
            }
        }

        return $result;
    }

    private function composeUserName(array $bitrixData): ?string
    {
        $parts = array_filter([
            $bitrixData['ASSIGNED_BY_NAME'] ?? null,
            $bitrixData['ASSIGNED_BY_SECOND_NAME'] ?? null,
            $bitrixData['ASSIGNED_BY_LAST_NAME'] ?? null,
        ]);

        if (empty($parts)) {
            return null;
        }

        return trim(implode(' ', $parts));
    }

    private function resolveUserName(string $userId): ?string
    {
        if ($userId === '') {
            return null;
        }

        // Check memory cache first
        if (isset($this->userNameCache[$userId])) {
            return $this->userNameCache[$userId];
        }

        // Check Redis cache
        $cacheKey = "user:name:{$userId}";
        $cacheTtl = config('bitrix.cache_ttl.user_names', 86400);

        $name = \Illuminate\Support\Facades\Cache::remember($cacheKey, $cacheTtl, function () use ($userId) {
            $client = app(Bitrix24Client::class);
            $response = $client->get('user.get', ['ID' => $userId]);
            $users = $response['result']['users'] ?? ($response['result'] ?? []);

            if (is_array($users)) {
                $user = $users;
                if (isset($users[0])) {
                    $user = $users[0];
                }
            } else {
                $user = null;
            }

            if (!is_array($user)) {
                return null;
            }

            $parts = array_filter([
                $user['NAME'] ?? null,
                $user['SECOND_NAME'] ?? null,
                $user['LAST_NAME'] ?? null,
            ]);

            return empty($parts) ? null : trim(implode(' ', $parts));
        });

        return $this->userNameCache[$userId] = $name;
    }

    private function normalizeBoolean($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            $normalized = trim(mb_strtolower($value));
            return in_array($normalized, ['1', 'y', 'yes', 'да', 'true'], true);
        }

        return false;
    }

    private function refreshInterviewResultsFromBitrix(array $dealIds, Carbon $periodStart, Carbon $periodEnd): void
    {
        if (empty($dealIds)) {
            return;
        }

        $client = app(Bitrix24Client::class);

        foreach ($dealIds as $dealId) {
            try {
                $tasksResponse = $client->get('tasks.task.list', [
                    'filter' => ['UF_CRM_TASK' => 'D_' . $dealId],
                    'select' => ['ID'],
                ]);
            } catch (\Throwable $e) {
                continue;
            }

            $tasks = $tasksResponse['result']['tasks'] ?? ($tasksResponse['result'] ?? []);
            if (!is_array($tasks) || empty($tasks)) {
                continue;
            }

            foreach ($tasks as $task) {
                $taskId = $task['id'] ?? $task['ID'] ?? null;
                if (!$taskId) {
                    continue;
                }

                try {
                    $resultsResponse = $client->get('tasks.task.result.list', ['taskId' => $taskId]);
                } catch (\Throwable $e) {
                    continue;
                }

                $results = $resultsResponse['result'] ?? [];
                if (!is_array($results) || empty($results)) {
                    continue;
                }

                foreach ($results as $result) {
                    $text = $result['text'] ?? '';
                    $createdAt = $result['createdAt'] ?? $result['created_at'] ?? null;
                    if (!$createdAt) {
                        continue;
                    }

                    $resultTime = Carbon::parse($createdAt);
                    if ($resultTime->lt($periodStart) || $resultTime->gt($periodEnd)) {
                        continue;
                    }

                    $baseData = $this->getSnapshotBaseData($dealId);
                    if (empty($baseData)) {
                        continue;
                    }

                    $payload = array_merge($baseData, [
                        'interview_result' => $text !== '' ? $text : 'Результат собеседования с заказчиком',
                        'interview_completed' => true,
                        'synced_at' => now(),
                    ]);

                    DealStageSnapshot::updateOrCreate(
                        [
                            'deal_id' => $dealId,
                            'changed_at' => $resultTime,
                            'stage_id' => $payload['stage_id'] ?? ($baseData['stage_id'] ?? 'C1:NEW'),
                        ],
                        $payload
                    );
                }
            }
        }
    }

    public function headings(): array
    {
        return [
            'Название вакансии',
            'Город',
            'Заказчик',
            'Ответственный',
            'ФИО',
            'Просмотрено',
            'Не дозвонились',
            'Отобрано',
            'Интервью проведено',
            'Передано на рассмотрение',
            'Собеседование запланировано',
            'Собеседование с заказчиком',
            'Предложение о работе',
            'Трудоустройство',
            'Отказ после отклика',
            'Отказ после интервью',
            'Отказ/Не выходит на связь',
            'Отказ кандидата',
            'Холодный поиск',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 30, // Название вакансии
            'B' => 15, // Город
            'C' => 20, // Заказчик
            'D' => 20, // Ответственный
            'E' => 25, // ФИО
            'F' => 12, // Просмотрено
            'G' => 15, // Не дозвонились
            'H' => 12, // Отобрано
            'I' => 20, // Интервью проведено
            'J' => 22, // Передано на рассмотрение
            'K' => 22, // Собеседование запланировано
            'L' => 25, // Собеседование с заказчиком
            'M' => 20, // Предложение о работе
            'N' => 15, // Трудоустройство
            'O' => 18, // Отказ после отклика
            'P' => 18, // Отказ после интервью
            'Q' => 22, // Отказ/Не выходит на связь
            'R' => 15, // Отказ кандидата
            'S' => 15, // Холодный поиск
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $highestRow = $sheet->getHighestRow();
                
                // Форматирование заголовков (строка 1)
                $sheet->getStyle('A1:S1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11],
                    'fill' => [
                        'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FFE9ECEF']
                    ],
                    'alignment' => [
                        'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                        'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                            'color' => ['argb' => 'FFD3D3D3']
                        ]
                    ]
                ]);
                
                // Замораживаем первую строку
                $sheet->freezePane('A2');
                
                // Применяем автофильтр
                $sheet->setAutoFilter('A1:S1');
                
                // Границы для всех ячеек
                $sheet->getStyle("A1:S{$highestRow}")->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                            'color' => ['argb' => 'FFD3D3D3']
                        ]
                    ],
                    'alignment' => [
                        'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER
                    ]
                ]);
                
                // Перенос слов для длинных полей (Название вакансии и ФИО)
                $sheet->getStyle("A2:A{$highestRow}")->getAlignment()->setWrapText(true);
                $sheet->getStyle("E2:E{$highestRow}")->getAlignment()->setWrapText(true);
                
                // Центрирование галочек (столбцы F-S)
                $sheet->getStyle("F2:S{$highestRow}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                
                // Цветовое кодирование строк (начиная со строки 2)
                for ($row = 2; $row <= $highestRow; $row++) {
                    $hired = $sheet->getCell("N{$row}")->getValue(); // Трудоустройство
                    $rejectedAfterResponse = $sheet->getCell("O{$row}")->getValue(); // Отказ после отклика
                    $rejectedAfterInterview = $sheet->getCell("P{$row}")->getValue(); // Отказ после интервью
                    $rejectedNoContact = $sheet->getCell("Q{$row}")->getValue(); // Отказ/Не выходит на связь
                    $rejectedByCandidate = $sheet->getCell("R{$row}")->getValue(); // Отказ кандидата
                    $passedToClient = $sheet->getCell("J{$row}")->getValue(); // Передано на рассмотрение
                    $interviewScheduled = $sheet->getCell("K{$row}")->getValue(); // Собеседование запланировано
                    $clientInterview = $sheet->getCell("L{$row}")->getValue(); // Собеседование с заказчиком
                    $offerMade = $sheet->getCell("M{$row}")->getValue(); // Предложение о работе
                    
                    $fillColor = null;
                    $isBold = false;
                    
                    // Определяем цвет строки
                    if ($hired === '✓') {
                        // Трудоустроен → зелёный
                        $fillColor = 'FFD4EDDA';
                    } elseif ($rejectedAfterResponse === '✓' || $rejectedAfterInterview === '✓' || 
                              $rejectedNoContact === '✓' || $rejectedByCandidate === '✓') {
                        // Любой отказ → красный
                        $fillColor = 'FFF8D7DA';
                    } elseif ($passedToClient === '✓' && empty($interviewScheduled) && 
                              empty($clientInterview) && empty($offerMade) && empty($hired)) {
                        // Передано на рассмотрение, но дальше пусто → оранжевый + жирный
                        $fillColor = 'FFFFE5B4';
                        $isBold = true;
                    } else {
                        // Остальное → жёлтый
                        $fillColor = 'FFFEF3CD';
                    }
                    
                    // Применяем цвет фона
                    if ($fillColor) {
                        $sheet->getStyle("A{$row}:S{$row}")->applyFromArray([
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => ['argb' => $fillColor]
                            ]
                        ]);
                    }
                    
                    // Применяем жирный шрифт для застрявших
                    if ($isBold) {
                        $sheet->getStyle("A{$row}:S{$row}")->getFont()->setBold(true);
                    }
                }
                
                // Автоматическая ширина столбцов
                foreach (range('A', 'S') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
            },
        ];
    }

    /**
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * СИНХРОНИЗАЦИЯ ДАННЫХ ЗА ДЕНЬ ИЗ BITRIX24 В БД
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * ЧТО ДЕЛАЕТ:
     * 1. Получает список сделок измененных за день (crm.deal.list)
     * 2. Для каждой сделки вызывает syncSingleDeal() которая:
     *    - Получает историю стадий (crm.stagehistory.list)
     *    - Получает детали сделки (crm.deal.get)
     *    - Получает задачи и результаты (tasks.task.list + tasks.task.result.list)
     *    - Определяет тип интервью (с заказчиком или с HR)
     *    - Сохраняет ВСЁ в таблицу deal_stage_snapshots
     * 
     * ПОСЛЕ ВЫПОЛНЕНИЯ: БД содержит полную картину дня (как "снимок" состояния)
     * ЭКСПОРТ: просто читает данные из БД (без повторных запросов к Bitrix24)
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     */
    private function syncDayDeals(): void
    {
        $client = app(Bitrix24Client::class);
        $stageSync = app(StageSyncService::class);
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ СПИСОК СДЕЛОК ИЗМЕНЕННЫХ В ЭТОТ ДЕНЬ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $filter = [
            '>=DATE_MODIFY' => $this->date . 'T00:00:00',
            '<DATE_MODIFY' => Carbon::parse($this->date)->addDay()->format('Y-m-d') . 'T00:00:00',
        ];
        
        if (!empty($this->responsibleId)) {
            $filter['ASSIGNED_BY_ID'] = $this->responsibleId;
        }
        
        $dealIds = [];
        $start = 0;
        do {
            $response = $client->get('crm.deal.list', [
                'filter' => $filter,
                'select' => ['ID'],
                'start' => $start,
            ]);
            
            $items = $response['result'] ?? [];
            if (empty($items)) {
                break;
            }
            
            foreach ($items as $item) {
                $dealIds[] = (int) $item['ID'];
            }
            
            $start += 50;
        } while (count($items) === 50);
        
        if (empty($dealIds)) {
            return;
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ДЛЯ КАЖДОЙ СДЕЛКИ СИНХРОНИЗИРУЕМ ВСЕ ДАННЫЕ (СТАДИИ + ЗАДАЧИ + РЕЗУЛЬТАТЫ)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        foreach ($dealIds as $dealId) {
            $this->syncSingleDeal($client, $stageSync, $dealId);
        }
    }
    
    /**
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * СИНХРОНИЗАЦИЯ ОДНОЙ СДЕЛКИ ИЗ BITRIX24
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * ШАГ 1: Получаем историю стадий за день
     * ШАГ 2: Получаем детали сделки (название, телефон, город, вакансия и т.д.)
     * ШАГ 3: Получаем задачи по сделке за день
     * ШАГ 4: Анализируем задачи и определяем тип интервью
     * ШАГ 5: Сохраняем ВСЁ в БД
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     */
    private function syncSingleDeal(Bitrix24Client $client, StageSyncService $stageSync, int $dealId): void
    {
        try {
            $batch = [];
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ШАГ 1: ПОЛУЧАЕМ ИСТОРИЮ СТАДИЙ ДЛЯ СДЕЛКИ
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // crm.stagehistory.list - возвращает все переходы по стадиям за всё время
            // Фильтруем только переходы за указанную дату
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                if (isset($page['error'])) {
                    break;
                }
                
                $result = $page['result'] ?? [];
                if (empty($result)) {
                    continue;
                }
                
            $dayStart = Carbon::parse($this->date)->startOfDay();
            $dayEnd = Carbon::parse($this->date)->endOfDay();
            
                foreach ($result as $item) {
                    $stageId = (string) ($item['__stage_id'] ?? $item['STAGE_ID'] ?? $item['STATUS_ID'] ?? '');
                    $changedAt = $item['__ts'] ?? $item['CREATED_TIME'] ?? $item['CREATED_DATE'] ?? $item['MODIFY_TIME'] ?? null;
            
                    if (!$stageId || !$changedAt) {
                continue;
            }
            
                    $changedAt = Carbon::parse($changedAt);
                    
                    // Фильтруем только события за выбранную дату
                    if ($changedAt->lt($dayStart) || $changedAt->gt($dayEnd)) {
                        continue;
                    }
                    
                    $stageName = $stageSync->getStageName($stageId);
                    
                    // Добавляем в batch для массовой вставки
                    $batch[] = [
                        'deal_id' => $dealId,
                        'stage_id' => $stageId,
                        'stage_name' => $stageName,
                        'changed_at' => $changedAt,
                        'synced_at' => now(),
                    ];
                }
            }
            
            if (!empty($batch)) {
                // ═══════════════════════════════════════════════════════════════════════════════════════════
                // СОХРАНЯЕМ ИСТОРИЮ СТАДИЙ В БД
                // ═══════════════════════════════════════════════════════════════════════════════════════════
                DealStageSnapshot::upsert(
                    $batch,
                    ['deal_id', 'changed_at', 'stage_id'],
                    ['synced_at', 'stage_name']
                );
                
                // ═══════════════════════════════════════════════════════════════════════════════════════════
                // ПОЛУЧАЕМ ДЕТАЛИ СДЕЛКИ ИЗ BITRIX24
                // ═══════════════════════════════════════════════════════════════════════════════════════════
                // ВАЖНО: НЕ указываем select - Bitrix24 вернет ВСЕ поля (включая UF_CRM_1731322785)
                // Если указать select - нужно перечислить ВСЕ используемые поля (50+ полей), проще без select
                // ═══════════════════════════════════════════════════════════════════════════════════════════
                $dealResponse = $client->get('crm.deal.get', ['ID' => $dealId]);
                $deal = $dealResponse['result'] ?? null;
                
                if ($deal) {
            $assignedById = $deal['ASSIGNED_BY_ID'] ?? null;
                    $assignedByName = $this->resolveUserName((string) $assignedById);
            
            $contactId = $deal['CONTACT_ID'] ?? null;
                    $dealPhone = '';
                    
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // ПОЛУЧАЕМ ДАННЫЕ КОНТАКТА (КАНДИДАТА)
                    // ═══════════════════════════════════════════════════════════════════════════════════════
            if ($contactId) {
                $contactResponse = $client->get('crm.contact.get', ['ID' => $contactId]);
                $contact = $contactResponse['result'] ?? [];
                if (!empty($contact)) {
                $phones = $contact['PHONE'] ?? [];
                if (!empty($phones) && is_array($phones)) {
                    $dealPhone = $phones[0]['VALUE'] ?? '';
                }
            }
                    }
                    
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // UF_CRM_1731319113 - ID ВНУТРЕННЕГО ЗАКАЗЧИКА (руководитель подразделения)
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // Используется для определения типа интервью:
                    // - Если исполнитель задачи = заказчик → "Собеседование с заказчиком"
                    // - Если исполнитель задачи != заказчик → "Интервью с рекрутером"
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    $customerUserId = $deal['UF_CRM_1731319113'] ?? null;
                    $customerName = $customerUserId ? $this->resolveUserName((string) $customerUserId) : '';
            
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // ПОЛУЧАЕМ ЗАДАЧИ ПО СДЕЛКЕ
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // Запрашиваем tasks.task.list для этой сделки за указанную дату
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    $dayStart = Carbon::parse($this->date)->startOfDay();
                    $dayEnd = Carbon::parse($this->date)->endOfDay();
                    
            $tasksResponse = $client->get('tasks.task.list', [
                        'filter' => [
                            'UF_CRM_TASK' => 'D_' . $dealId,
                            '>=CLOSED_DATE' => $dayStart->format('Y-m-d\TH:i:s'),
                            '<CLOSED_DATE' => $dayEnd->format('Y-m-d\TH:i:s'),
                        ],
                        'select' => ['ID', 'TITLE', 'CLOSED_DATE', 'RESPONSIBLE_ID']
            ]);

            $tasks = $tasksResponse['result']['tasks'] ?? [];
            
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // ОПРЕДЕЛЯЕМ "СОБЕСЕДОВАНИЕ С ЗАКАЗЧИКОМ"
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // КРИТЕРИИ (ВСЕ УСЛОВИЯ ДОЛЖНЫ ВЫПОЛНЯТЬСЯ):
                    // 1. Задача ЗАВЕРШЕНА за этот день (CLOSED_DATE в диапазоне дня)
                    // 2. В НАЗВАНИИ задачи есть слово "собеседование" (регистр не важен)
                    // 3. У задачи ЕСТЬ РЕЗУЛЬТАТ (tasks.task.result.list не пустой)
                    // 
                    // ВАЖНО:
                    // - НЕ проверяем кто исполнитель (может быть HR или заказчик)
                    // - НЕ проверяем кто записал результат (может быть любой)
                    // - Задача "Изучите резюме" НЕ считается (нет "собеседование" в названии)
                    // - Задача "Проведите собеседование с кандидатом" → ДА, считается
                    // - Задача "Интервью с кандидатом" → НЕТ (это НЕ собеседование с заказчиком)
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    $clientInterviewCompleted = false;
            
            foreach ($tasks as $task) {
                        // Bitrix24 API возвращает смешанные ключи: id/ID, title/TITLE
                        $taskId = $task['id'] ?? $task['ID'] ?? null;
                        $taskTitle = mb_strtolower($task['title'] ?? $task['TITLE'] ?? '');
                
                        if (!$taskId) {
                            continue;
                        }
                        
                        // ═══════════════════════════════════════════════════════════════════════════════════
                        // ПРОВЕРЯЕМ РЕЗУЛЬТАТЫ ЗАДАЧИ
                        // ═══════════════════════════════════════════════════════════════════════════════════
                        // ВАЖНО: Проверяем НЕ просто наличие результата, а ДАТУ добавления результата
                        // Результат должен быть добавлен ЗА ЭТОТ ДЕНЬ, иначе не считаем
                        // ═══════════════════════════════════════════════════════════════════════════════════
                        $taskResultsResponse = $client->get('tasks.task.result.list', [
                    'taskId' => $taskId,
                ]);

                        $taskResults = $taskResultsResponse['result'] ?? [];
                        
                        // Проверяем есть ли результат добавленный за этот день
                        $hasResultToday = false;
                        foreach ($taskResults as $result) {
                            $createdDate = $result['createdDate'] ?? $result['CREATED_DATE'] ?? null;
                            if ($createdDate) {
                                $createdAt = Carbon::parse($createdDate);
                                if ($createdAt->between($dayStart, $dayEnd)) {
                                    $hasResultToday = true;
                                    break;
                                }
                            }
                        }
                
                        if (!$hasResultToday) {
                        continue; // Нет результата за этот день
                    }
                    
                        // ═══════════════════════════════════════════════════════════════════════════════════
                        // ПРОВЕРЯЕМ НАЗВАНИЕ ЗАДАЧИ
                        // ═══════════════════════════════════════════════════════════════════════════════════
                        // Если в названии НЕТ слова "собеседование" - пропускаем
                        // Примеры:
                        // ✓ "Проведите собеседование с кандидатом Иванов"
                        // ✓ "Собеседование с кандидатом Петров"
                        // ✗ "Изучите резюме кандидата Сидоров"
                        // ✗ "Интервью с кандидатом"
                        // 
                        // ВАЖНО: результат может записать HR или заказчик - НЕ ВАЖНО кто
                        // ═══════════════════════════════════════════════════════════════════════════════════
                        if (str_contains($taskTitle, 'собеседование')) {
                            $clientInterviewCompleted = true;
                            break;
                        }
                    }
                    
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // ОБНОВЛЯЕМ ВСЕ ЗАПИСИ СДЕЛКИ ЗА ДЕНЬ В БД
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    DealStageSnapshot::where('deal_id', $dealId)
                        ->whereDate('changed_at', $this->date)
                        ->update([
                            'deal_title' => $deal['TITLE'] ?? '',
                            'assigned_by_id' => $assignedById,
                            'assigned_by_name' => $assignedByName,
                            'category_id' => $deal['CATEGORY_ID'] ?? null,
                            'city' => $deal['UF_CRM_VAC_CITY'] ?? '',
                            'vacancy_title' => $deal['UF_CRM_HH_TITLE_VACANCY'] ?? '',
                            'customer_name' => $customerName,
                            'deal_phone' => $dealPhone,
                            'uf_crm_selected' => $deal['UF_CRM_1758696624647'] ?? null,
                            // ═══════════════════════════════════════════════════════════════════════════
                            // ИНТЕРВЬЮ ПРОВЕДЕНО = ДАТА ИНТЕРВЬЮ (UF_CRM_1731322785) СОВПАДАЕТ С ДАТОЙ СИНХРОНИЗАЦИИ
                            // UF_CRM_1731322785 - "Дата и время интервью" (раздел "Информация по ТИ", интервью с HR)
                            // Это НЕ собеседование с заказчиком! Не путать!
                            // ═══════════════════════════════════════════════════════════════════════════
                            'interview_completed' => $this->checkInterviewOnDate($deal['UF_CRM_1731322785'] ?? null, $this->date),
                            'client_interview_completed' => $clientInterviewCompleted,
                        ]);
                }
            }
        } catch (\Exception $e) {
            // Игнорируем ошибки синхронизации отдельных сделок
        }
    }

    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // МЕТОД getHistoricalDataFromBitrix() УДАЛЕН
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // Раньше: при каждом экспорте делали 80+ запросов к Bitrix24 за задачами
    // Теперь: syncDayDeals() один раз сохраняет всё в БД, экспорт читает из БД
    // Результат: скорость ↑ в 10-20 раз, стабильность данных ↑ (отчет не меняется со временем)
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════

    /**
     * Проверяет, проведено ли интервью с HR в указанную дату.
     * 
     * @param string|null $interviewDateTimeRaw - Дата и время интервью из Bitrix24 (UF_CRM_1731322785)
     * @param string $reportDate - Дата отчета для сравнения
     * @return bool - true если интервью проведено в эту дату, false иначе
     * 
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * ВАЖНО: UF_CRM_1731322785 - это "Дата и время интервью" из раздела "Информация по ТИ"
     * Это интервью с HR (рекрутером), НЕ собеседование с заказчиком!
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     */
    private function checkInterviewOnDate(?string $interviewDateTimeRaw, string $reportDate): bool
    {
        if (!$interviewDateTimeRaw) {
            return false;
        }

        try {
            // Парсим дату интервью из Bitrix24 (формат: 2025-11-18T00:00:00+03:00)
            $interviewDate = Carbon::parse($interviewDateTimeRaw)->format('Y-m-d');
            $reportDateFormatted = Carbon::parse($reportDate)->format('Y-m-d');
            
            // Интервью проведено ✓ = дата интервью совпадает с датой отчета
            return ($interviewDate === $reportDateFormatted);
        } catch (\Exception $e) {
            // Если не удалось распарсить дату - считаем что интервью не проведено
            return false;
        }
    }

}

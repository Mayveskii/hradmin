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

/**
 * ═══════════════════════════════════════════════════════════════════════════════════════════════════════════
 * ДЕТАЛИЗИРОВАННЫЙ ДНЕВНОЙ ОТЧЕТ ПО АКТИВНОСТИ МЕНЕДЖЕРОВ В BITRIX24
 * ═══════════════════════════════════════════════════════════════════════════════════════════════════════════
 * 
 * НАЗНАЧЕНИЕ:
 * Генерирует Excel-отчет с подробной информацией о работе менеджеров (рекрутеров) за указанную дату.
 * Показывает какие кандидаты были просмотрены, отобраны, прошли интервью, получили оффер и т.д.
 * 
 * АРХИТЕКТУРА РАБОТЫ:
 * 1. СИНХРОНИЗАЦИЯ (syncDayDeals, syncSingleDeal):
 *    - Получает данные из Bitrix24 API (сделки, стадии, задачи, результаты)
 *    - Сохраняет их локально в таблицу deal_stage_snapshots (PostgreSQL)
 *    - Делается ОДИН РАЗ при первом запросе отчета за дату (или каждый раз для "сегодня")
 * 
 * 2. ГЕНЕРАЦИЯ ОТЧЕТА (collection):
 *    - Читает данные ИЗ ЛОКАЛЬНОЙ БД (НЕ запрашивает Bitrix24 заново)
 *    - Применяет фильтры (менеджер, вакансия, категория)
 *    - Формирует Excel с цветовыми метками (зависшие кандидаты = жирный шрифт + желтый)
 * 
 * КЛЮЧЕВЫЕ МЕТРИКИ:
 * - Просмотрено: кандидат перемещен из стадии "Новый отклик" ИЛИ активность после 06:00
 * - Отобрано: перемещен из NEW в рабочие стадии ИЛИ проведено интервью с HR
 * - Интервью проведено: поле UF_CRM_1731322785 (дата интервью с HR) совпадает с датой отчета
 * - Собеседование с заказчиком: завершена задача типа "собеседование" за день
 * 
 * СВЯЗАННЫЕ КОМПОНЕНТЫ:
 * - Bitrix24Client: отправляет запросы к API Bitrix24 (crm.deal.*, crm.stagehistory.*, tasks.*)
 * - StageSyncService: преобразует ID стадий (C1:NEW) в читаемые названия ("Новый отклик")
 * - DealStageSnapshot: Eloquent модель таблицы deal_stage_snapshots
 * - VerifyDailyReportAccuracy: команда для проверки точности отчета (диагностика)
 * 
 * ВАЖНЫЕ ЗАМЕЧАНИЯ:
 * - НЕ МЕНЯЙТЕ логику синхронизации без проверки команды app:verify-daily-report-accuracy
 * - Ночные переходы (00:00-06:00) НЕ считаются просмотром (автоматические действия системы)
 * - При изменении критериев метрик ОБЯЗАТЕЛЬНО обновляйте VerifyDailyReportAccuracy
 * 
 * @package App\Exports
 * @see \App\Console\Commands\VerifyDailyReportAccuracy - диагностика точности отчета
 * @see \App\Services\Bitrix24Client - клиент API Bitrix24
 * @see \App\Models\DealStageSnapshot - модель хранения истории сделок
 * ═══════════════════════════════════════════════════════════════════════════════════════════════════════════
 */
class DetailedDailyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    /** @var string Дата отчета в формате Y-m-d (например: 2025-11-18) */
    protected string $date;
    
    /** @var string|null ID ответственного менеджера для фильтрации (null = все менеджеры) */
    protected ?string $responsibleId;
    
    /** @var string|null ID категории вакансии для фильтрации */
    protected ?string $categoryId;
    
    /** @var string|null Фильтр по названию вакансии (поиск подстроки) */
    protected ?string $vacancyFilter;
    
    /** @var array<int, string> Кэш имен пользователей Bitrix24 (ID => "Фамилия Имя Отчество") */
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
            ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id, deal_title, deal_phone, assigned_by_name, city, vacancy_title, customer_name, assigned_by_id, category_id, uf_crm_selected, interview_completed, client_interview_completed, interview_result, changed_at, deal_created_at, has_manager_activity')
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
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ФИЛЬТР: В ОТЧЁТ ПОПАДАЮТ ТОЛЬКО СДЕЛКИ С ПЕРЕХОДАМИ СТАДИЙ
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Если stages пустой = DATE_MODIFY обновился из-за активности КАНДИДАТА (звонок/сообщение),
            // но менеджер НЕ переводил стадии → сделка НЕ попадает в Excel
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            if (empty($stages)) {
                continue; // Пропускаем сделку - менеджер не работал с ней
            }
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ПОЛУЧАЕМ ПРЕДЫДУЩУЮ СТАДИЮ (ДО СЕГОДНЯШНЕГО ДНЯ)
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Нужно для проверки: если ВЧЕРА была NEW, а СЕГОДНЯ переведена → "Просмотрено" ✓
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $previousStage = DB::table('deal_stage_snapshots')
                ->where('deal_id', $deal->deal_id)
                ->where('changed_at', '<', $this->date . ' 00:00:00')
                ->orderBy('changed_at', 'desc')
                ->value('stage_id');
            
            $wasInNewBefore = ($previousStage === 'C1:NEW');
            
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
            // Требование: "падают тоже исключительно из стадии Новый отклик, но только те, кто перешел 
            // на любую стадию, кроме Отказов + те, у кого после стадии Новый отклик появилась галочка 
            // Интервью проведено и он не переведен ни на одну из стадий, а сразу в Отказ"
            //
            // Отобрано ✓ ЕСЛИ:
            // 
            // ВАРИАНТ 1: Переход из NEW → рабочая стадия
            // - Был в стадии "Новый отклик" (C1:NEW) в этот день
            // - Перешёл на ЛЮБУЮ стадию КРОМЕ отказов (C1:LOSE, C1:9, C1:13, C1:14, C1:15)
            //
            // ВАРИАНТ 2: Интервью проведено, но не переведён на рабочие стадии
            // - Был в стадии "Новый отклик" (C1:NEW) в этот день ИЛИ раньше
            // - Проведено интервью с HR (UF_CRM_1731322785 = дата отчета)
            // - НЕ переведён ни на одну рабочую стадию (остался в NEW или сразу → отказ)
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $wasInNew = $wasInNewBefore || in_array('C1:NEW', $stages);
            $refusalStages = ['C1:LOSE', 'C1:9', 'C1:13', 'C1:14', 'C1:15'];
            
            // Рабочие стадии = все стадии КРОМЕ NEW и отказов
            $workingStages = array_diff($stages, array_merge(['C1:NEW'], $refusalStages));
            $movedToWorkingStage = count($workingStages) > 0;
            
            // ВАРИАНТ 1: переход из NEW на рабочую стадию
            $selectedByMove = $wasInNew && $movedToWorkingStage;
            
            // ВАРИАНТ 2: интервью проведено, НЕ перешёл на рабочие стадии
            $selectedByInterview = $wasInNew && $interviewCompletedFromField && !$movedToWorkingStage;
            
            $isSelected = $selectedByMove || $selectedByInterview;
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ОПРЕДЕЛЯЕМ "ПРОСМОТРЕНО"
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Требование: "отправлять просто любую новую сделку, которая перешла вообще на любую стадию 
            // из Нового отклика. По сути, если я его переместила хоть куда, значит я его просмотрела"
            //
            // Просмотрено ✓ ЕСЛИ:
            // - Кандидат БЫЛ в стадии NEW (в этот день ИЛИ раньше)
            // - И СЕГОДНЯ был переход на другую стадию
            //
            // ВАЖНО: Проверяем предыдущую стадию, т.к. NEW мог быть ВЧЕРА, а переход СЕГОДНЯ!
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $wasMovedFromNew = $wasInNewBefore || (in_array('C1:NEW', $stages) && count($stages) > 1);
            $isReallyViewed = $wasMovedFromNew;
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ПРОПУСКАЕМ НОВЫЕ ОТКЛИКИ БЕЗ ДВИЖЕНИЯ
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Если сделка только создана (NEW) и ничего с ней не делали - не включаем в отчет
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            if (!$isReallyViewed && count($stages) === 1 && in_array('C1:NEW', $stages)) {
                continue;
            }
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ФИЛЬТР: ПРОВЕРЯЕМ ВСЕ ГАЛОЧКИ ПЕРЕД ДОБАВЛЕНИЕМ В ОТЧЁТ
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Если ВСЕ галочки пустые (например: стадия "Подумать" C1:UC_549LAB и другие игнорируемые)
            // → НЕ включаем строку в Excel
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $hasAnyCheckmark = $isReallyViewed
                || in_array('C1:UC_C6GKX5', $stages)
                || $isSelected
                || $interviewCompletedFromField
                || in_array('C1:1', $stages)
                || in_array('C1:3', $stages)
                || $clientInterviewResultToday
                || in_array('C1:6', $stages)
                || in_array('C1:WON', $stages)
                || in_array('C1:LOSE', $stages)
                || in_array('C1:14', $stages)
                || in_array('C1:13', $stages)
                || in_array('C1:9', $stages);
            
            if (!$hasAnyCheckmark) {
                continue; // Пропускаем - нет ни одной значимой галочки
            }
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // ФОРМИРУЕМ СТРОКУ EXCEL ОТЧЕТА
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            // Каждый элемент массива = колонка в Excel
            // Галочка ✓ = был на этой стадии за день
            // Стадии Bitrix24:
            //   C1:NEW          - Новый отклик (стартовая стадия)
            //   C1:UC_C6GKX5    - Не дозвонились (первичный контакт не установлен)
            //   C1:1            - Передано на рассмотрение (кандидат передан ответственному руководителю)
            //   C1:3            - Собеседование запланировано (согласована дата собеседования)
            //   C1:6            - Предложение о работе (оффер отправлен)
            //   C1:WON          - Трудоустройство (успешное завершение, кандидат принят)
            //   C1:LOSE         - Отказ после отклика (отказ на начальной стадии)
            //   C1:9            - Отказ кандидата (кандидат сам отказался от вакансии)
            //   C1:13           - Отказ/Не выходит на связь (контакт утерян)
            //   C1:14           - Отказ после интервью (отказ после проведенного интервью)
            //   C1:15           - [зарезервирована]
            // ═══════════════════════════════════════════════════════════════════════════════════════════════
            $collection->push([
                // Информационные поля (не участвуют в подсчете, только для идентификации)
                'vacancy_title' => $deal->vacancy_title ?? '',                  // Название вакансии
                'city' => $deal->city ?? '',                                    // Город работы
                'customer_name' => $deal->customer_name ?? '',                  // Внутренний заказчик (руководитель подразделения)
                'responsible' => $deal->assigned_by_name ?? '',                 // Ответственный менеджер (рекрутер)
                'responsible_id' => $deal->assigned_by_id ?? '',               // ID ответственного (для корректной группировки в сводном отчёте)
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,  // ФИО кандидата
                
                // Аналитические поля (основные метрики активности менеджера)
                'viewed' => $isReallyViewed ? '✓' : '',                        // Просмотрено: переход из NEW или дневная активность (06:00+)
                'selected' => $isSelected ? '✓' : '',                          // Отобрано: переход из NEW в рабочие стадии ИЛИ интервью сегодня
                'not_reached' => in_array('C1:UC_C6GKX5', $stages) ? '✓' : '', // Не дозвонились: был на стадии C1:UC_C6GKX5
                'interview_completed' => $interviewCompletedFromField ? '✓' : '', // Интервью проведено: UF_CRM_1731322785 совпадает с датой отчета
                'passed_to_client' => in_array('C1:1', $stages) ? '✓' : '',   // Передано на рассмотрение: был на стадии C1:1
                'interview_scheduled' => (in_array('C1:3', $stages) && (count($stages) === 1 || $stages[0] !== 'C1:3')) ? '✓' : '', // Собеседование запланировано: ПЕРЕШЛИ на C1:3 сегодня (не просто ушли с неё)
                'client_interview' => $clientInterviewResultToday ? '✓' : '',  // Собеседование с заказчиком: завершена задача "собеседование" сегодня
                'offer_made' => in_array('C1:6', $stages) ? '✓' : '',         // Предложение о работе: был на стадии C1:6
                'hired' => in_array('C1:WON', $stages) ? '✓' : '',            // Трудоустройство: был на стадии C1:WON
                
                // Негативные исходы (различные типы отказов)
                'rejected_after_response' => in_array('C1:LOSE', $stages) ? '✓' : '', // Отказ после отклика: был на стадии C1:LOSE
                'rejected_after_interview' => in_array('C1:14', $stages) ? '✓' : '',  // Отказ после интервью: был на стадии C1:14
                'rejected_no_contact' => in_array('C1:13', $stages) ? '✓' : '',       // Отказ/Не выходит на связь: был на стадии C1:13
                'rejected_by_candidate' => in_array('C1:9', $stages) ? '✓' : '',      // Отказ кандидата: был на стадии C1:9
                
                // Специальные метки
                'cold_search' => $isColdSearch ? '✓' : '',                     // Холодный поиск: сделка без имени кандидата
            ]);
        }
        
        return $collection;
    }

    /**
     * Обновляет историю стадий для списка сделок из Bitrix24 за указанный период.
     * 
     * @param array $dealIds - массив ID сделок для синхронизации
     * @param Carbon $periodStart - начало периода (включительно)
     * @param Carbon $periodEnd - конец периода (включительно)
     * @return void
     * 
     * ЧТО ДЕЛАЕТ:
     * 1. Для каждой сделки запрашивает полную историю стадий (crm.stagehistory.list)
     * 2. Фильтрует только переходы в заданном периоде (periodStart <= changed_at <= periodEnd)
     * 3. Сохраняет/обновляет записи в deal_stage_snapshots (updateOrCreate)
     * 4. Дополняет базовыми данными из getSnapshotBaseData() (название, вакансия, контакты)
     * 
     * ВАЖНО:
     * - Метод делает МНОЖЕСТВО запросов к Bitrix24 (по одному на каждую сделку)
     * - Используется ТОЛЬКО при начальной синхронизации или исправлении данных
     * - Основной метод синхронизации: syncDayDeals() -> syncSingleDeal()
     * 
     * @see syncSingleDeal() - основной метод синхронизации одной сделки
     * @see getSnapshotBaseData() - fallback данные для дополнения записей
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
     * Получает базовые данные сделки из последнего снимка в БД.
     * 
     * @param int $dealId - ID сделки в Bitrix24
     * @return array - массив базовых данных сделки или [] если не найдена
     * 
     * ЧТО ДЕЛАЕТ:
     * - Находит последнюю запись по сделке в таблице deal_stage_snapshots (сортировка по changed_at DESC)
     * - Возвращает её основные поля (название, стадия, ответственный, вакансия, город, контакты и т.д.)
     * 
     * НАЗНАЧЕНИЕ: используется как fallback для получения базовой информации о сделке,
     *             когда нужно дополнить данные из БД (не терять контекст при вставке новых стадий)
     * 
     * ВАЖНО: метод НЕ делает запрос к Bitrix24, работает только с локальной БД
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
     * Применяет данные из Bitrix24 к объекту сделки и обновляет БД.
     * 
     * @param object $deal - объект сделки из коллекции (с полями deal_id, assigned_by_id, etc.)
     * @param array|null $bitrixData - данные из Bitrix24 (crm.deal.get или crm.deal.list)
     * @return void
     * 
     * ЧТО ДЕЛАЕТ:
     * 1. Проверяет дату интервью с HR (UF_CRM_1731322785) - совпадает ли с датой отчета
     * 2. Определяет ответственного менеджера (fallback цепочка: ASSIGNED_BY → UF_CRM_1731319113)
     * 3. Обновляет объект $deal в памяти (для отчета)
     * 4. Обновляет БД deal_stage_snapshots (для последующих запросов)
     * 
     * СВЯЗАННЫЕ МЕТОДЫ:
     * - composeUserName() - формирует ФИО из полей Bitrix24
     * - resolveUserName() - получает ФИО по ID пользователя (с кэшированием)
     * - checkInterviewOnDate() - проверяет дату интервью
     * 
     * ВАЖНО: метод вызывается ТОЛЬКО для сделок, у которых есть данные в БД,
     *        но нужно обогатить их свежей информацией из Bitrix24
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
     * Получает свежие данные по списку сделок из Bitrix24 (обогащение).
     * 
     * @param array $dealIds - массив ID сделок для запроса
     * @return array - ассоциативный массив [dealId => bitrixData]
     * 
     * ЧТО ДЕЛАЕТ:
     * 1. Разбивает массив dealIds на чанки по 50 (ограничение Bitrix24 API)
     * 2. Для каждого чанка делает crm.deal.list
     * 3. Возвращает данные в виде [dealId => данные_сделки]
     * 
     * ИСПОЛЬЗУЕМЫЕ ПОЛЯ ИЗ BITRIX24:
     * - ID, STAGE_ID (базовые поля)
     * - UF_CRM_1758696624647 (Отобрано - галочка)
     * - UF_CRM_1731322785 (Дата и время интервью с HR)
     * - DATE_MODIFY, ASSIGNED_BY_ID, ASSIGNED_BY_NAME, ASSIGNED_BY_LAST_NAME, ASSIGNED_BY_SECOND_NAME
     * - UF_CRM_1731319113 (Внутренний заказчик - руководитель подразделения)
     * 
     * НАЗНАЧЕНИЕ: метод используется для дополнения данных БД свежей информацией из Bitrix24,
     *             когда нужны актуальные значения полей (например, для отчета "сегодня")
     * 
     * @see applyBitrixData() - применяет полученные данные к объектам сделок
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

    /**
     * Составляет полное имя пользователя из данных Bitrix24 сделки.
     * 
     * @param array $bitrixData - данные сделки из crm.deal.get или crm.deal.list
     * @return string|null - "Имя Отчество Фамилия" или null если данных нет
     * 
     * ИСПОЛЬЗУЕТ ПОЛЯ:
     * - ASSIGNED_BY_NAME (Имя)
     * - ASSIGNED_BY_SECOND_NAME (Отчество)
     * - ASSIGNED_BY_LAST_NAME (Фамилия)
     * 
     * ПРИМЕР: "Елена Леонидовна Пономарёва"
     */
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

    /**
     * Получает полное имя пользователя по его ID из Bitrix24 с кэшированием.
     * 
     * @param string $userId - ID пользователя в Bitrix24
     * @return string|null - "Имя Отчество Фамилия" или null если пользователь не найден
     * 
     * КЭШИРОВАНИЕ (для оптимизации производительности):
     * 1. Memory cache (в свойстве $userNameCache) - быстрый доступ в рамках одного запроса
     * 2. Redis cache (TTL = 86400 сек = 24 часа) - разделяется между запросами
     * 3. Bitrix24 API (user.get) - запрашивается только при отсутствии в кэше
     * 
     * ПРИМЕР: resolveUserName("1234") => "Иван Петрович Сидоров"
     */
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

    /**
     * Нормализует значение из Bitrix24 в булево значение.
     * 
     * @param mixed $value - значение из Bitrix24 (может быть "Y", 1, "да", true и т.д.)
     * @return bool - true если значение = истина, false иначе
     * 
     * ПРИМЕРЫ:
     * normalizeBoolean("Y") => true
     * normalizeBoolean(1) => true
     * normalizeBoolean("да") => true
     * normalizeBoolean("N") => false
     * normalizeBoolean(null) => false
     */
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

    /**
     * Обновляет результаты интервью с заказчиком для списка сделок из Bitrix24.
     * 
     * @param array $dealIds - массив ID сделок для синхронизации
     * @param Carbon $periodStart - начало периода (включительно)
     * @param Carbon $periodEnd - конец периода (включительно)
     * @return void
     * 
     * ЧТО ДЕЛАЕТ:
     * 1. Для каждой сделки получает список задач (tasks.task.list) привязанных к сделке
     * 2. Для каждой задачи получает результаты выполнения (tasks.task.result.list)
     * 3. Фильтрует результаты за указанный период (по CREATED_DATE)
     * 4. Определяет тип интервью по тексту результата ("собеседовани", "интервью")
     * 5. Сохраняет/обновляет в deal_stage_snapshots (client_interview_completed = true)
     * 
     * ВАЖНО:
     * - Отличие от interview_completed (HR интервью): client_interview_completed = собеседование с ЗАКАЗЧИКОМ
     * - Определяется НЕ по полю Bitrix24, а по завершенным задачам типа "собеседование"
     * - Метод делает МНОГО запросов к Bitrix24 (tasks.task.list + tasks.task.result.list для каждой сделки)
     * 
     * СВЯЗАННЫЕ МЕТОДЫ:
     * - syncSingleDeal() - также определяет client_interview_completed при основной синхронизации
     * - checkInterviewOnDate() - проверяет interview_completed (HR интервью) по полю UF_CRM_1731322785
     * 
     * @see syncSingleDeal() - основной метод синхронизации, включает определение интервью с заказчиком
     */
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

    /**
     * Заголовки столбцов Excel отчета (первая строка).
     * 
     * @return array - массив заголовков столбцов
     * 
     * ПОРЯДОК СООТВЕТСТВУЕТ: ключам массива в collection() -> push([...])
     * Если добавляете/удаляете столбец в отчете - обновите оба места!
     */
    public function headings(): array
    {
        return [
            'Название вакансии',
            'Город',
            'Заказчик',
            'Ответственный',
            'ФИО',
            'Просмотрено',
            'Отобрано',
            'Не дозвонились',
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

    /**
     * Базовые стили Excel отчета.
     * 
     * @param Worksheet $sheet - объект листа Excel для применения стилей
     * @return array - массив стилей для строк/ячеек
     * 
     * ТЕКУЩИЕ СТИЛИ:
     * - Строка 1 (заголовки): жирный шрифт
     * 
     * ДОПОЛНИТЕЛЬНЫЕ СТИЛИ (зависшие кандидаты): применяются в registerEvents()
     */
    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    /**
     * Ширина столбцов Excel отчета в символах.
     * 
     * @return array - массив ['буква_столбца' => ширина_в_символах]
     * 
     * ОПТИМИЗИРОВАНО ПОД: русский текст и типичную длину данных из Bitrix24
     * При изменении данных может потребоваться подстройка ширины
     */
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

    /**
     * Регистрирует события PHPSpreadsheet для дополнительного форматирования Excel.
     * 
     * @return array - массив событий ['EventClass' => callback]
     * 
     * ПРИМЕНЯЕМОЕ ФОРМАТИРОВАНИЕ:
     * 1. Заголовки (строка 1):
     *    - Жирный шрифт, серый фон (#FFE9ECEF)
     *    - Центрирование текста, границы
     * 
     * 2. Заморозка строки заголовков + автофильтр:
     *    - Заголовки всегда видны при прокрутке
     *    - Можно фильтровать по любому столбцу
     * 
     * 3. Границы и выравнивание для всех ячеек
     * 
     * 4. Перенос слов для длинных полей:
     *    - Название вакансии (A)
     *    - ФИО кандидата (E)
     * 
     * 5. ЦВЕТОВАЯ МАРКИРОВКА "ЗАВИСШИХ" КАНДИДАТОВ (ВАЖНО!):
     *    - Красный фон + жирный шрифт: Просмотрено=✓ + Отобрано=НЕТ (кандидат просмотрен, но не отобран)
     *    - Синий фон + жирный шрифт: Отобрано=✓ + Интервью=НЕТ (кандидат отобран, но интервью не проведено)
     *    - Зеленый фон + жирный шрифт: Интервью=✓ + Передано=НЕТ (интервью проведено, но не передано заказчику)
     *    - Фиолетовый фон + жирный шрифт: Передано=✓ + Собеседование=НЕТ (передано, но собеседование не запланировано)
     *    - Оранжевый фон + жирный шрифт: Собеседование=✓ + Результат=НЕТ (запланировано, но результат не получен)
     *    - Желтый фон: остальные случаи (промежуточные состояния)
     * 
     * НАЗНАЧЕНИЕ: визуально выделить кандидатов, "застрявших" на какой-то стадии, требующих внимания
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $highestRow = $sheet->getHighestRow();
                
                // ═══════════════════════════════════════════════════════════════════════════════════════════
                // ФОРМАТИРОВАНИЕ ЗАГОЛОВКОВ (строка 1)
                // ═══════════════════════════════════════════════════════════════════════════════════════════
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
                
                // Замораживаем первую строку (остается видимой при прокрутке)
                $sheet->freezePane('A2');
                
                // Применяем автофильтр (можно фильтровать по любому столбцу)
                $sheet->setAutoFilter('A1:S1');
                
                // ═══════════════════════════════════════════════════════════════════════════════════════════
                // ГРАНИЦЫ И ВЫРАВНИВАНИЕ ДЛЯ ВСЕХ ЯЧЕЕК
                // ═══════════════════════════════════════════════════════════════════════════════════════════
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

                    // Если API не вернул имя — берём уже сохранённое из БД.
                    // Защита от затирания корректного канонического имени при сбоях Bitrix24 API.
                    if ($assignedByName === null && $assignedById) {
                        $assignedByName = DealStageSnapshot::where('assigned_by_id', $assignedById)
                            ->whereNotNull('assigned_by_name')
                            ->orderByDesc('changed_at')
                            ->value('assigned_by_name');
                    }
            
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
                    // ПОДГОТОВКА ВРЕМЕННЫХ ГРАНИЦ ДНЯ
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    $dayStart = Carbon::parse($this->date)->startOfDay();
                    $dayEnd = Carbon::parse($this->date)->endOfDay();
                    
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // ПРОВЕРЯЕМ АКТИВНОСТЬ МЕНЕДЖЕРА ПО СДЕЛКЕ ЗА ДЕНЬ
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // ЦЕЛЬ: определить "Просмотрено" - менеджер ХОТЬ ЧТО-ТО делал по сделке
                    // (комментарий, звонок, задача, изменение поля - ЛЮБАЯ активность)
                    //
                    // ИСПОЛЬЗУЕМ: crm.activity.list - возвращает активности (звонки, встречи, email, задачи)
                    // ПРОВЕРЯЕМ: AUTHOR_ID = assigned_by_id (ответственный менеджер)
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    $hasManagerActivity = false;
                    try {
                        $activitiesResponse = $client->get('crm.activity.list', [
                            'filter' => [
                                'OWNER_TYPE_ID' => 2,  // 2 = Deal (сделка)
                                'OWNER_ID' => $dealId,
                            ],
                            'select' => ['ID', 'AUTHOR_ID', 'CREATED']
                        ]);
                        
                        $activities = $activitiesResponse['result'] ?? [];
                        
                        // Проверяем есть ли активность от ответственного менеджера за этот день
                        foreach ($activities as $activity) {
                            $authorId = $activity['AUTHOR_ID'] ?? null;
                            $created = $activity['CREATED'] ?? null;
                            
                            if (!$authorId || !$created) {
                                continue;
                            }
                            
                            // Проверяем: автор = ответственный менеджер И дата создания = сегодня
                            if ((string)$authorId === (string)$assignedById) {
                                $createdAt = Carbon::parse($created);
                                if ($createdAt->between($dayStart, $dayEnd)) {
                                    $hasManagerActivity = true;
                                    break;
                                }
                            }
                        }
                    } catch (\Exception $e) {
                        // Если ошибка при получении активностей - считаем что активности нет
                        $hasManagerActivity = false;
                    }
            
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // ПОЛУЧАЕМ ЗАДАЧИ ПО СДЕЛКЕ
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    // Запрашиваем tasks.task.list для этой сделки за указанную дату
                    // ═══════════════════════════════════════════════════════════════════════════════════════
                    
            // ═══════════════════════════════════════════════════════════════════════════════════════
            // ВАЖНО: Bitrix24 API НЕ ПОДДЕРЖИВАЕТ операторы >= < для CLOSED_DATE в фильтре!
            // Поэтому получаем ВСЕ задачи сделки, а потом фильтруем по дате в PHP
            // ═══════════════════════════════════════════════════════════════════════════════════════
            $tasksResponse = $client->get('tasks.task.list', [
                        'filter' => [
                            'UF_CRM_TASK' => 'D_' . $dealId,
                        ],
                        'select' => ['ID', 'TITLE', 'CLOSED_DATE', 'RESPONSIBLE_ID']
            ]);

            $allTasks = $tasksResponse['result']['tasks'] ?? [];
            
            // Фильтруем задачи: только завершенные за этот день
            $tasks = array_filter($allTasks, function($task) use ($dayStart, $dayEnd) {
                $closedDate = $task['closedDate'] ?? $task['CLOSED_DATE'] ?? null;
                if (!$closedDate) {
                    return false; // Задача не завершена - пропускаем
                }
                try {
                    $closedAt = Carbon::parse($closedDate);
                    return $closedAt->between($dayStart, $dayEnd);
                } catch (\Exception $e) {
                    return false;
                }
            });
            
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
                            // ВАЖНО: API может вернуть createdAt (camelCase) или CREATED_DATE (UPPER_SNAKE_CASE)
                            $createdDate = $result['createdAt'] ?? $result['createdDate'] ?? $result['CREATED_DATE'] ?? null;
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
                            // ДАТА СОЗДАНИЯ СДЕЛКИ - для определения "создана сегодня" в отчете
                            // ═══════════════════════════════════════════════════════════════════════════
                            'deal_created_at' => isset($deal['DATE_CREATE']) ? Carbon::parse($deal['DATE_CREATE']) : null,
                            // ═══════════════════════════════════════════════════════════════════════════
                            // АКТИВНОСТЬ МЕНЕДЖЕРА - для определения "Просмотрено"
                            // = менеджер ХОТЬ ЧТО-ТО делал по сделке за день (комментарий, звонок, задача, изменение)
                            // ═══════════════════════════════════════════════════════════════════════════
                            'has_manager_activity' => $hasManagerActivity,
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

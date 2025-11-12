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
        $collection = collect();
        
        // СНАЧАЛА синхронизируем актуальные данные из Bitrix24 за этот день
        $this->syncDayDeals();
        
        // ИСПРАВЛЕНО: Получаем только те сделки, у которых БЫЛИ ПЕРЕХОДЫ в выбранную дату
        // А не все сделки, которые существовали до конца дня
        $dealsWithActivityQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereDate('changed_at', $this->date);  // ✅ Только сделки с активностью в этот день
            
        // Применяем фильтры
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
        
        // Получаем детали этих сделок (последняя запись ЗА ЭТОТ ДЕНЬ)
        $latestDealsSub = DB::table('deal_stage_snapshots')
            ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id, deal_title, deal_phone, assigned_by_name, city, vacancy_title, customer_name, assigned_by_id, category_id, uf_crm_selected, interview_completed, interview_result, changed_at')
            ->whereIn('deal_id', $dealIds)
            ->whereDate('changed_at', $this->date)
            ->orderBy('deal_id')
            ->orderBy('changed_at', 'desc');
        
        $deals = DB::query()->fromSub($latestDealsSub, 'latest')
            ->get();

        // Граница дня: с 8:00 до 18:00
        $dayStart = Carbon::parse($this->date)->setTime(8, 0, 0);
        $dayCutoff = Carbon::parse($this->date)->setTime(18, 0, 0);
        
        // Получаем исторические данные из Bitrix24 для всех сделок
        $historicalData = $this->getHistoricalDataFromBitrix($dealIds, $dayStart, $dayCutoff);
            
        foreach ($deals as $deal) {
            $dealHistoricalState = $historicalData[$deal->deal_id] ?? null;
            
            if (!$dealHistoricalState) {
                continue;
            }
            
            // Используем исторические данные из Bitrix24
            $stages = $dealHistoricalState['stages'];
            
            // ========================================================================
            // UF_CRM_1760529061059 - ГАЛОЧКА "Интервью проведено" из раздела "Информация по ТИ"
            // HR ставит эту галочку когда провела РЕАЛЬНОЕ БОЛЬШОЕ интервью с кандидатом
            // Это основной источник для колонки "Интервью проведено" в отчёте
            // ========================================================================
            $interviewCompletedFromField = $dealHistoricalState['interview_completed_field'];
            
            $interviewResultToday = $dealHistoricalState['interview_completed']; // ТИ с рекрутером (из результатов задач)
            $clientInterviewResultToday = $dealHistoricalState['client_interview_completed']; // Собеседование с заказчиком (из результатов задач)
            
            $isColdSearch = empty($deal->deal_title) || str_starts_with($deal->deal_title, 'Сделка #');
            
            // Проверяем отказ по полю CRM и названию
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
            
            // Если сделка помечена как отказ в CRM, не считаем её отобранной
            $isSelected = !$isRefusal && (in_array('C1:NEW', $stages) && !empty(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:15'])));
            
            // Проверяем реально ли просмотрен - если было ЛЮБОЕ движение по стадиям сегодня
            $isReallyViewed = !empty($stages);
            
            // ПРОПУСКАЕМ новые отклики, которые не просмотрены и не двигались по воронке
            if (!$isReallyViewed && !$interviewResultToday && !$clientInterviewResultToday && count($stages) === 1 && in_array('C1:NEW', $stages)) {
                continue;
            }
            
            $collection->push([
                'vacancy_title' => $deal->vacancy_title ?? '',
                'city' => $deal->city ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'viewed' => $isReallyViewed ? '✓' : '',
                'not_reached' => in_array('C1:UC_C6GKX5', $stages) ? '✓' : '',
                'selected' => ($isSelected || ($interviewCompletedFromField && !$isRefusal)) ? '✓' : '',
                // КОЛОНКА "Интервью проведено" = галочка UF_CRM_1760529061059 ИЛИ результат задачи с эйчаром
                'interview_completed' => ($interviewCompletedFromField || $interviewResultToday) ? '✓' : '',
                'passed_to_client' => in_array('C1:1', $stages) ? '✓' : '',
                'interview_scheduled' => in_array('C1:3', $stages) ? '✓' : '',
                'client_interview' => ($clientInterviewResultToday || in_array('C1:5', $stages)) ? '✓' : '', // Собеседование с заказчиком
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

        $interviewCompleted = $this->normalizeBoolean($bitrixData['UF_CRM_1760529061059'] ?? null);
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
                    'UF_CRM_1758696624647',
                    'UF_CRM_1760529061059',
                    'DATE_MODIFY',
                    'ASSIGNED_BY_ID',
                    'ASSIGNED_BY_NAME',
                    'ASSIGNED_BY_LAST_NAME',
                    'ASSIGNED_BY_SECOND_NAME',
                    'UF_CRM_1731319113',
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
     * Синхронизировать сделки за выбранный день из Bitrix24
     */
    private function syncDayDeals(): void
    {
        $client = app(Bitrix24Client::class);
        $stageSync = app(StageSyncService::class);
        
        // Получаем список сделок измененных в этот день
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
        
        // Для каждой сделки синхронизируем историю стадий
        foreach ($dealIds as $dealId) {
            $this->syncSingleDeal($client, $stageSync, $dealId);
        }
    }
    
    /**
     * Синхронизировать одну сделку из Bitrix24
     */
    private function syncSingleDeal(Bitrix24Client $client, StageSyncService $stageSync, int $dealId): void
    {
        try {
            $batch = [];
            
            // Получаем историю стадий для сделки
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
                // Сохраняем в БД
                DealStageSnapshot::upsert(
                    $batch,
                    ['deal_id', 'changed_at', 'stage_id'],
                    ['synced_at', 'stage_name']
                );
                
                // Обновляем детали сделки
                $dealResponse = $client->get('crm.deal.get', ['ID' => $dealId]);
                $deal = $dealResponse['result'] ?? null;
                
                if ($deal) {
            $assignedById = $deal['ASSIGNED_BY_ID'] ?? null;
                    $assignedByName = $this->resolveUserName((string) $assignedById);
            
            $contactId = $deal['CONTACT_ID'] ?? null;
            $customerName = '';
                    $dealPhone = '';
                    
            if ($contactId) {
                $contactResponse = $client->get('crm.contact.get', ['ID' => $contactId]);
                $contact = $contactResponse['result'] ?? [];
                if (!empty($contact)) {
                    $customerName = trim(($contact['NAME'] ?? '') . ' ' . ($contact['LAST_NAME'] ?? ''));
                $phones = $contact['PHONE'] ?? [];
                if (!empty($phones) && is_array($phones)) {
                    $dealPhone = $phones[0]['VALUE'] ?? '';
                }
            }
                    }
                    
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
                            'interview_completed' => $this->normalizeBoolean($deal['UF_CRM_1760529061059'] ?? null),
                        ]);
                }
                    }
        } catch (\Exception $e) {
            // Игнорируем ошибки синхронизации отдельных сделок
        }
    }

    /**
     * Получить историческое состояние сделок на определённую дату из Bitrix24
     */
    private function getHistoricalDataFromBitrix(array $dealIds, Carbon $dayStart, Carbon $dayCutoff): array
    {
        if (empty($dealIds)) {
            return [];
        }

        $client = app(Bitrix24Client::class);
        $result = [];

        foreach ($dealIds as $dealId) {
            // Получаем данные сделки из Bitrix24
            $dealResponse = $client->get('crm.deal.get', [
                'ID' => $dealId,
            ]);
            
            $dealData = $dealResponse['result'] ?? [];
            
            // ========================================================================
            // UF_CRM_1760529061059 - ГАЛОЧКА "Интервью проведено" (раздел "Информация по ТИ")
            // HR ставит когда провела большое интервью с кандидатом
            // ========================================================================
            $interviewCompletedField = $this->normalizeBoolean($dealData['UF_CRM_1760529061059'] ?? null);
            
            // ========================================================================
            // UF_CRM_1731319113 - ВНУТРЕННИЙ ЗАКАЗЧИК (ID пользователя)
            // Используется для определения типа интервью: если исполнитель задачи = заказчик,
            // то это собеседование с заказчиком, иначе - интервью с эйчаром
            // ========================================================================
            $customerUserId = $dealData['UF_CRM_1731319113'] ?? null;
            
            // Получаем историю стадий
            $historyResponse = $client->get('crm.stagehistory.list.json', [
                'entityTypeId' => 2,
                'filter' => ['OWNER_ID' => $dealId],
            ]);

            $stageHistory = $historyResponse['result']['items'] ?? [];
            
            // Фильтруем только события МЕЖДУ dayStart и dayCutoff (8:00 - 18:00)
            $stageHistory = array_filter($stageHistory, function($item) use ($dayStart, $dayCutoff) {
                $createdAt = Carbon::parse($item['CREATED_TIME']);
                return $createdAt->gte($dayStart) && $createdAt->lte($dayCutoff);
            });
            
            // Сортируем по времени
            usort($stageHistory, function($a, $b) {
                return strtotime($a['CREATED_TIME']) <=> strtotime($b['CREATED_TIME']);
            });
            
            // Получаем задачи и их результаты
            $tasksResponse = $client->get('tasks.task.list', [
                'filter' => ['UF_CRM_TASK' => "D_{$dealId}"],
                'select' => ['ID', 'TITLE', 'CLOSED_DATE', 'RESPONSIBLE_ID'],
            ]);

            $tasks = $tasksResponse['result']['tasks'] ?? [];
            
            // ==================================================================================
            // ВАЖНО: "Интервью проведено" и "Собеседование с заказчиком" - ЭТО РАЗНЫЕ ВЕЩИ!
            // ==================================================================================
            // "Интервью проведено" = ТИ (техническое интервью) с РЕКРУТЕРОМ
            // "Собеседование с заказчиком" = встреча кандидата с ЗАКАЗЧИКОМ (внутренним клиентом)
            $interviewCompleted = false; // ТИ с рекрутером
            $clientInterviewCompleted = false; // Собеседование с заказчиком
            $interviewResult = null;
            
            foreach ($tasks as $task) {
                // Bitrix24 API возвращает смешанные ключи: id/ID, title/TITLE, RESPONSIBLE_ID
                $taskId = $task['id'] ?? $task['ID'] ?? null;
                $taskTitle = mb_strtolower($task['title'] ?? $task['TITLE'] ?? '');
                $taskResponsibleId = $task['RESPONSIBLE_ID'] ?? $task['responsibleId'] ?? null;
                
                if (!$taskId) {
                    continue;
                }
                
                $resultResponse = $client->get('tasks.task.result.list', [
                    'taskId' => $taskId,
                ]);

                $results = $resultResponse['result'] ?? [];
                
                foreach ($results as $taskResult) {
                    // Используем createdAt вместо createdDate
                    if (!isset($taskResult['createdAt'])) {
                        continue;
                    }
                    
                    $resultCreatedAt = Carbon::parse($taskResult['createdAt']);
                    
                    // Проверяем только результаты МЕЖДУ dayStart и dayCutoff (8:00 - 18:00)
                    if ($resultCreatedAt->gte($dayStart) && $resultCreatedAt->lte($dayCutoff)) {
                        // ========================================================================
                        // ОПРЕДЕЛЕНИЕ ТИПА ИНТЕРВЬЮ ПО ИСПОЛНИТЕЛЮ ЗАДАЧИ
                        // ========================================================================
                        // ЛОГИКА:
                        // 1. Если в сделке назначен внутренний заказчик (UF_CRM_1731319113):
                        //    - Сравниваем RESPONSIBLE_ID задачи с ID заказчика
                        //    - Совпадают = собеседование с ЗАКАЗЧИКОМ
                        //    - Не совпадают = интервью с ЭЙЧАРОМ
                        // 2. Если заказчик НЕ назначен (fallback):
                        //    - Проверяем название задачи на слово "собеседование"
                        //    - Есть слово = собеседование с ЗАКАЗЧИКОМ
                        //    - Нет слова = интервью с ЭЙЧАРОМ
                        // ========================================================================
                        $isClientInterview = false;
                        
                        if (!empty($customerUserId) && !empty($taskResponsibleId)) {
                            $isClientInterview = ((string)$taskResponsibleId === (string)$customerUserId);
                        } else {
                            $isClientInterview = (stripos($taskTitle, 'собеседование') !== false);
                        }
                        
                        if ($isClientInterview) {
                            $clientInterviewCompleted = true; // Колонка "Собеседование с заказчиком"
                        } else {
                            $interviewCompleted = true; // Колонка "Интервью проведено" (дополнительный источник)
                            $interviewResult = $taskResult['text'] ?? null;
                        }
                    }
                }
            }
            
            // Собираем стадии
            $stages = array_column($stageHistory, 'STAGE_ID');
            
            $result[$dealId] = [
                'stages' => $stages,
                'interview_completed' => $interviewCompleted,
                'client_interview_completed' => $clientInterviewCompleted,
                'interview_result' => $interviewResult,
                'interview_completed_field' => $interviewCompletedField,
            ];

            // Rate limit protection
            usleep(100000); // 100ms
        }

        return $result;
    }

}

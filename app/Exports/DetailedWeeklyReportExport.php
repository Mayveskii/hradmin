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

class DetailedWeeklyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    protected string $weekStart;
    protected ?string $vacancyFilter;
    private array $userNameCache = [];

    public function __construct(string $weekStart, ?string $vacancyFilter = null)
    {
        $this->weekStart = $weekStart;
        $this->vacancyFilter = $vacancyFilter;
    }

    public function collection()
    {
        $collection = collect();
        
        $start = \Illuminate\Support\Carbon::parse($this->weekStart)->startOfWeek();
        $end = (clone $start)->endOfWeek()->endOfDay();
        
        // ИСПРАВЛЕНО: Получаем только те сделки, у которых БЫЛИ ПЕРЕХОДЫ в выбранную неделю
        // А не все сделки, которые существовали до конца недели
        $dealsWithActivityQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereBetween('changed_at', [$start, $end]);  // ✅ Только сделки с активностью в эту неделю
            
        // Применяем фильтр по вакансии
        if (!empty($this->vacancyFilter)) {
            $dealsWithActivityQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        $dealIds = $dealsWithActivityQuery->distinct()->pluck('deal_id')->toArray();
        
        if (empty($dealIds)) {
            return $collection;
        }
        
        // Получаем детали этих сделок (последняя запись ЗА ЭТУ НЕДЕЛЮ)
        $latestDealsSub = DB::table('deal_stage_snapshots')
            ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id, deal_title, deal_phone, assigned_by_name, city, vacancy_title, customer_name, uf_crm_selected, interview_completed, interview_result, changed_at')
            ->whereIn('deal_id', $dealIds)
            ->whereBetween('changed_at', [$start, $end])
            ->orderBy('deal_id')
            ->orderBy('changed_at', 'desc');
            
        $deals = DB::query()->fromSub($latestDealsSub, 'latest')
            ->get();

        // Используем IncrementalSyncService для подтягивания свежих данных из Bitrix24
        // Для недельного отчёта делаем более широкое окно синхронизации
        if (config('bitrix.enable_incremental_sync', false)) {
            $syncService = app(\App\Services\IncrementalSyncService::class);
            
            // Синхронизируем свежие изменения сделок (за последний час)
            $syncService->syncRecentDeals($dealIds, now()->subHour(1));
            
            // Синхронизируем результаты задач за неделю
            $syncService->syncTaskResults($dealIds, $start, $end);
            
            // Синхронизируем историю стадий за неделю
            $syncService->syncStageHistory($dealIds, $start, $end);
        } else {
            // Fallback: используем старую логику
            $this->refreshInterviewResultsFromBitrix($dealIds, $start, $end);
        }
        
        $bitrixDeals = [];

        foreach ($deals as $deal) {
            $this->applyBitrixData($deal, $bitrixDeals[$deal->deal_id] ?? null, $start, $end);
            // Используем уже полученную последнюю стадию из основного запроса
            $stageId = $deal->stage_id;
            
            // Получаем стадию на НАЧАЛО недели (последняя запись до начала выбранной недели)
            $stageAtWeekStart = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->where('changed_at', '<', $start)
                ->orderBy('changed_at', 'desc')
                ->value('stage_id');
            
            // Получаем все переходы за неделю (исключаем записи созданные только для результата собеседования)
            $stagesInWeek = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereBetween('changed_at', [$start, $end])
                ->where(function($query) {
                    $query->whereNull('interview_result')
                          ->orWhere('interview_result', '=', '');
                })
                ->pluck('stage_id')
                ->toArray();
            
            // Проверяем есть ли interview_result в любой записи за эту неделю
            $interviewResultThisWeek = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereBetween('changed_at', [$start, $end])
                ->whereNotNull('interview_result')
                ->where('interview_result', '!=', '')
                ->exists();
            
            // Объединяем: стадия на начало недели + все переходы за неделю
            $stages = $stageAtWeekStart ? array_merge([$stageAtWeekStart], $stagesInWeek) : $stagesInWeek;
            $stages = array_unique($stages);
            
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
            
            // Проверяем реально ли просмотрен - только если был переход из NEW в другую стадию (включая отказы)
            $isReallyViewed = false;
            if (in_array('C1:NEW', $stages)) {
                $progressStages = array_diff($stages, ['C1:NEW']);
                if (!empty($progressStages)) {
                    $isReallyViewed = true;
                }
            }
            
            // ПРОПУСКАЕМ новые отклики, которые не просмотрены и не двигались по воронке
            if (!$isReallyViewed && !$interviewResultThisWeek && count($stagesInWeek) === 1 && in_array('C1:NEW', $stagesInWeek)) {
                continue;
            }
            
            $collection->push([
                'vacancy_title' => $deal->vacancy_title ?? '',
                'phone' => $deal->deal_phone ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'city' => $deal->city ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'viewed' => $isReallyViewed ? '✓' : '',
                'not_reached' => in_array('C1:UC_C6GKX5', $stagesInWeek) ? '✓' : '',
                'selected' => ($isSelected || ($interviewResultThisWeek && !$isRefusal)) ? '✓' : '',
                'interview_completed' => ($deal->interview_completed || $interviewResultThisWeek) ? '✓' : '',
                'passed_to_client' => in_array('C1:1', $stagesInWeek) ? '✓' : '',
                'interview_scheduled' => in_array('C1:3', $stagesInWeek) ? '✓' : '',
                'client_interview' => ($interviewResultThisWeek || in_array('C1:5', $stagesInWeek)) ? '✓' : '',
                'offer_made' => in_array('C1:6', $stagesInWeek) ? '✓' : '',
                'hired' => in_array('C1:WON', $stagesInWeek) ? '✓' : '',
                'rejected_immediate' => in_array('C1:UC_549LAB', $stagesInWeek) ? '✓' : '',
                'rejected_after_response' => in_array('C1:LOSE', $stagesInWeek) ? '✓' : '',
                'rejected_after_interview' => in_array('C1:14', $stagesInWeek) ? '✓' : '',
                'rejected_no_contact' => in_array('C1:13', $stagesInWeek) ? '✓' : '',
                'rejected_by_candidate' => in_array('C1:9', $stagesInWeek) ? '✓' : '',
                'cold_search' => $isColdSearch ? '✓' : '',
            ]);
        }
        
        return $collection;
    }

    private function applyBitrixData(object $deal, ?array $bitrixData, \Illuminate\Support\Carbon $start, \Illuminate\Support\Carbon $end): void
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
            ->whereBetween('changed_at', [$start, $end])
            ->update([
                'interview_completed' => $interviewCompleted,
                'uf_crm_selected' => $ufSelected,
                'assigned_by_id' => $assignedId,
                'assigned_by_name' => $assignedName,
            ]);
    }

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
            'Вакансия',
            'Телефон',
            'Ответственный',
            'Город',
            'Заказчик',
            'ФИО кандидата',
            'Просмотрено',
            'Не дозвонились',
            'Отобрано',
            'Интервью завершено',
            'Передано заказчику',
            'Собеседование запланировано',
            'Собеседование у заказчика',
            'Предложение о работе',
            'Трудоустроен',
            'Отказ сразу',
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
            'A' => 30, // Вакансия
            'B' => 15, // Телефон
            'C' => 20, // Ответственный
            'D' => 15, // Город
            'E' => 20, // Заказчик
            'F' => 25, // ФИО
            'G' => 12, // Просмотрено
            'H' => 16, // Не дозвонились
            'I' => 12, // Отобрано
            'J' => 20, // Интервью завершено
            'K' => 18, // Передано заказчику
            'L' => 22, // Собеседование запланировано
            'M' => 25, // Собеседование у заказчика
            'N' => 20, // Предложение о работе
            'O' => 15, // Трудоустроен
            'P' => 12, // Отказ сразу
            'Q' => 18, // Отказ после отклика
            'R' => 18, // Отказ после интервью
            'S' => 22, // Отказ/Не выходит на связь
            'T' => 15, // Отказ кандидата
            'U' => 15, // Холодный поиск
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $highestRow = $sheet->getHighestRow();
                
                // Форматирование заголовков (строка 1)
                $sheet->getStyle('A1:U1')->applyFromArray([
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
                $sheet->setAutoFilter('A1:U1');
                
                // Границы для всех ячеек
                $sheet->getStyle("A1:U{$highestRow}")->applyFromArray([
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
                
                // Перенос слов для длинных полей (Вакансия и ФИО)
                $sheet->getStyle("A2:A{$highestRow}")->getAlignment()->setWrapText(true);
                $sheet->getStyle("F2:F{$highestRow}")->getAlignment()->setWrapText(true);
                
                // Центрирование галочек (столбцы G-U)
                $sheet->getStyle("G2:U{$highestRow}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                
                // Цветовое кодирование строк (начиная со строки 2)
                for ($row = 2; $row <= $highestRow; $row++) {
                    $hired = $sheet->getCell("O{$row}")->getValue(); // Трудоустроен
                    $rejectedImmediate = $sheet->getCell("P{$row}")->getValue(); // Отказ сразу
                    $rejectedAfterResponse = $sheet->getCell("Q{$row}")->getValue(); // Отказ после отклика
                    $rejectedAfterInterview = $sheet->getCell("R{$row}")->getValue(); // Отказ после интервью
                    $rejectedNoContact = $sheet->getCell("S{$row}")->getValue(); // Отказ/Не выходит на связь
                    $rejectedByCandidate = $sheet->getCell("T{$row}")->getValue(); // Отказ кандидата
                    $passedToClient = $sheet->getCell("K{$row}")->getValue(); // Передано заказчику
                    $interviewScheduled = $sheet->getCell("L{$row}")->getValue(); // Собеседование запланировано
                    $clientInterview = $sheet->getCell("M{$row}")->getValue(); // Собеседование у заказчика
                    $offerMade = $sheet->getCell("N{$row}")->getValue(); // Предложение о работе
                    
                    $fillColor = null;
                    $isBold = false;
                    
                    // Определяем цвет строки
                    if ($hired === '✓') {
                        // Трудоустроен → зелёный
                        $fillColor = 'FFD4EDDA';
                    } elseif ($rejectedImmediate === '✓' || $rejectedAfterResponse === '✓' || 
                              $rejectedAfterInterview === '✓' || $rejectedNoContact === '✓' || 
                              $rejectedByCandidate === '✓') {
                        // Любой отказ → красный
                        $fillColor = 'FFF8D7DA';
                    } elseif ($passedToClient === '✓' && empty($interviewScheduled) && 
                              empty($clientInterview) && empty($offerMade) && empty($hired)) {
                        // Передано заказчику, но дальше пусто → оранжевый + жирный
                        $fillColor = 'FFFFE5B4';
                        $isBold = true;
                    } else {
                        // Остальное → жёлтый
                        $fillColor = 'FFFEF3CD';
                    }
                    
                    // Применяем цвет фона
                    if ($fillColor) {
                        $sheet->getStyle("A{$row}:U{$row}")->applyFromArray([
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => ['argb' => $fillColor]
                            ]
                        ]);
                    }
                    
                    // Применяем жирный шрифт для застрявших
                    if ($isBold) {
                        $sheet->getStyle("A{$row}:U{$row}")->getFont()->setBold(true);
                    }
                }
                
                // Автоматическая ширина столбцов
                foreach (range('A', 'U') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
            },
        ];
    }

}

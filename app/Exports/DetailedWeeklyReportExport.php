<?php

namespace App\Exports;

use App\Models\DealStageSnapshot;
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
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // НЕДЕЛЬНЫЙ ОТЧЕТ - РАБОТАЕТ ПОЛНОСТЬЮ ИЗ БД
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // Логика:
    // 1. НЕ делаем запросы к Bitrix24 (все данные в БД)
    // 2. Если данных нет → используйте команду: php artisan app:sync-week-report 2025-11-11
    // 3. Для синхронизации конкретного дня: php artisan app:sync-day-report 2025-11-12
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    
    protected string $weekStart;
    protected ?string $vacancyFilter;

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
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ СДЕЛКИ С АКТИВНОСТЬЮ ЗА НЕДЕЛЮ ИЗ БД
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // Активность = любое изменение стадии, задач, полей за неделю
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $dealsWithActivityQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereBetween('changed_at', [$start, $end]);
            
        if (!empty($this->vacancyFilter)) {
            $dealsWithActivityQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        $dealIds = $dealsWithActivityQuery->distinct()->pluck('deal_id')->toArray();
        
        if (empty($dealIds)) {
            return $collection;
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ПОСЛЕДНЕЕ СОСТОЯНИЕ КАЖДОЙ СДЕЛКИ ЗА НЕДЕЛЮ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $latestDealsSub = DB::table('deal_stage_snapshots')
            ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id, deal_title, deal_phone, assigned_by_name, assigned_by_id, city, vacancy_title, customer_name, uf_crm_selected, interview_completed, client_interview_completed, changed_at')
            ->whereIn('deal_id', $dealIds)
            ->whereBetween('changed_at', [$start, $end])
            ->orderBy('deal_id')
            ->orderBy('changed_at', 'desc');
            
        $deals = DB::query()->fromSub($latestDealsSub, 'latest')
            ->get();

        foreach ($deals as $deal) {
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ПОЛУЧАЕМ СТАДИЮ НА НАЧАЛО НЕДЕЛИ И ВСЕ ПЕРЕХОДЫ ЗА НЕДЕЛЮ
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            $stageAtWeekStart = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->where('changed_at', '<', $start)
                ->orderBy('changed_at', 'desc')
                ->value('stage_id');
            
            // ВАЖНО: Исключаем "snapshot" записи с временем 00:00:00
            // Это записи состояния на начало дня, НЕ реальные переходы
            $stagesInWeek = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereBetween('changed_at', [$start, $end])
                ->whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")
                ->pluck('stage_id')
                ->toArray();
            
            // Объединяем: стадия на начало недели + все переходы за неделю
            $stages = $stageAtWeekStart ? array_merge([$stageAtWeekStart], $stagesInWeek) : $stagesInWeek;
            $stages = array_unique($stages);
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ПРОВЕРЯЕМ БЫЛО ЛИ "СОБЕСЕДОВАНИЕ С ЗАКАЗЧИКОМ" ЗА НЕДЕЛЮ
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // Используем БД поле client_interview_completed (уже рассчитано при синхронизации)
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            $clientInterviewThisWeek = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereBetween('changed_at', [$start, $end])
                ->where('client_interview_completed', true)
                ->exists();
            
            $isColdSearch = empty($deal->deal_title) || str_starts_with($deal->deal_title, 'Сделка #');
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ПРОВЕРЯЕМ ОТКАЗ ПО ПОЛЮ CRM И НАЗВАНИЮ
            // ═══════════════════════════════════════════════════════════════════════════════════════════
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
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ОПРЕДЕЛЯЕМ "ОТОБРАНО"
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // Отобрано = был переход из NEW в любую стадию (кроме отказов)
            // И НЕ помечено как отказ в CRM
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            $movedFromNew = in_array('C1:NEW', $stages) && !empty(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:15', 'C1:14']));
            $isSelected = !$isRefusal && $movedFromNew;
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ОПРЕДЕЛЯЕМ "ПРОСМОТРЕНО"
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // Просмотрено = был переход из NEW в другую стадию (включая отказы)
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            $isReallyViewed = false;
            if (in_array('C1:NEW', $stages)) {
                $progressStages = array_diff($stages, ['C1:NEW']);
                if (!empty($progressStages)) {
                    $isReallyViewed = true;
                }
            }
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ПРОПУСКАЕМ НОВЫЕ ОТКЛИКИ БЕЗ АКТИВНОСТИ
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // Пропускаем если сделка осталась в NEW и не двигалась
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            if (!$isReallyViewed && count($stagesInWeek) === 1 && in_array('C1:NEW', $stagesInWeek)) {
                continue;
            }
            
            $collection->push([
                'vacancy_title' => $deal->vacancy_title ?? '',
                'phone' => $deal->deal_phone ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'responsible_id' => $deal->assigned_by_id ?? '',
                'city' => $deal->city ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'viewed' => $isReallyViewed ? '✓' : '',
                'not_reached' => in_array('C1:UC_C6GKX5', $stagesInWeek) ? '✓' : '',
                'selected' => $isSelected ? '✓' : '',
                'interview_completed' => $deal->interview_completed ? '✓' : '',
                'passed_to_client' => in_array('C1:1', $stagesInWeek) ? '✓' : '',
                'interview_scheduled' => in_array('C1:3', $stagesInWeek) ? '✓' : '',
                'client_interview' => $clientInterviewThisWeek ? '✓' : '',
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

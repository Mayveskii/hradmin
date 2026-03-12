<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DailyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    protected string $date;
    protected ?string $responsibleId;
    protected ?string $categoryId;
    protected ?string $vacancyFilter;

    private array $metrics = [
        'viewed' => 'Просмотрено',
        'selected' => 'Отобрано',
        'not_reached' => 'Не дозвонились',
        'interview_completed' => 'Интервью проведено',
        'passed_to_client' => 'Передано на рассмотрение',
        'interview_scheduled' => 'Собеседование запланировано',
        'client_interview' => 'Собеседование у заказчика',
        'offer_made' => 'Предложение о работе',
        'hired' => 'Трудоустроено',
        'rejected_after_response' => 'Отказ после отклика',
        'rejected_after_interview' => 'Отказ после интервью',
        'rejected_no_contact' => 'Отказ/Не выходит на связь',
        'rejected_by_candidate' => 'Отказ кандидата',
        'cold_search' => 'Холодный поиск',
    ];

    private array $excludedResponsibles = ['мурашев', 'маевский'];

    public function __construct(string $date, ?string $responsibleId = null, ?string $categoryId = null, ?string $vacancyFilter = null)
    {
        $this->date = $date;
        $this->responsibleId = $responsibleId;
        $this->categoryId = $categoryId;
        $this->vacancyFilter = $vacancyFilter;
    }

    public function collection()
    {
        $detailExport = new DetailedDailyReportExport($this->date, $this->responsibleId, $this->categoryId, $this->vacancyFilter);
        $detailRows = $detailExport->collection();

        if (!$detailRows instanceof Collection) {
            $detailRows = collect($detailRows);
        }

        if ($detailRows->isEmpty()) {
            return collect();
        }

        $summaryRows = collect();

        $groupedByHr = $detailRows->groupBy(function ($row) {
            $id = (string)($row['responsible_id'] ?? '');
            if ($id !== '') {
                return $id;
            }
            $responsible = $row['responsible'] ?? '';
            return $responsible === '' ? 'Без ответственного' : $responsible;
        });
        
        foreach ($groupedByHr as $hrKey => $rows) {
            $hrName = $rows->filter(fn($row) => !empty($row['responsible']))
                ->sortByDesc(fn($row) => mb_strlen($row['responsible']))
                ->first()['responsible'] ?? 'Без ответственного';

            if ($hrName !== 'Без ответственного') {
                $normalized = mb_strtolower($hrName);
                if (Str::contains($normalized, $this->excludedResponsibles)) {
                    continue;
                }
        }
        
            $metricsTotals = array_fill_keys(array_keys($this->metrics), 0);
            $hrDealTotal = 0;

            $byVacancy = $rows->groupBy(function ($row) {
                $vacancy = $row['vacancy_title'] ?? '';
                return $vacancy === '' ? 'Без названия' : $vacancy;
            });

            foreach ($byVacancy as $vacancy => $vacancyRows) {
                $byCity = $vacancyRows->groupBy(function ($row) {
                    $city = $row['city'] ?? '';
                    return $city === '' ? 'Не указан' : $city;
                });

                foreach ($byCity as $city => $cityRows) {
                    $dealCount = $cityRows->count();
                    $counts = [];

                    foreach (array_keys($this->metrics) as $metricKey) {
                        $count = $cityRows->where($metricKey, '✓')->count();
                        $counts[$metricKey] = $count;
                        $metricsTotals[$metricKey] += $count;
                    }

                    $hrDealTotal += $dealCount;

                    $summaryRows->push(array_merge([
                        'responsible' => $hrName,
                        'vacancy' => $vacancy,
                        'city' => $city,
                        'total' => $dealCount,
                    ], $counts));
                }
            }

            $summaryRows->push(array_merge([
                'responsible' => $hrName,
                'vacancy' => 'Итого',
                'city' => '',
                'total' => $hrDealTotal,
            ], $metricsTotals));
        }
        
        return $summaryRows;
    }

    public function headings(): array
    {
        $headings = [
            'HR',
            'Вакансия',
            'Город',
            'Количество сделок',
        ];

        foreach ($this->metrics as $label) {
            $headings[] = $label;
        }

        return $headings;
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    public function columnWidths(): array
    {
        $widths = [
            'A' => 28,
            'B' => 40,
            'C' => 20,
            'D' => 18,
        ];

        $column = 'E';
        foreach ($this->metrics as $label) {
            $widths[$column] = 18;
            $column++;
        }

        return $widths;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $highestRow = $sheet->getHighestRow();
                $highestColumn = $sheet->getHighestColumn();

                $sheet->getStyle("A1:{$highestColumn}1")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11],
                    'alignment' => [
                        'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                        'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER
                    ],
                    'fill' => [
                        'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FFE9ECEF']
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                            'color' => ['argb' => 'FFD3D3D3']
                        ]
                    ],
                ]);

                $sheet->setAutoFilter("A1:{$highestColumn}1");
                $sheet->freezePane('A2');

                $sheet->getStyle("A1:{$highestColumn}{$highestRow}")->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                            'color' => ['argb' => 'FFD3D3D3']
                        ]
                    ],
                    'alignment' => [
                        'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER
                    ],
                ]);

                for ($row = 2; $row <= $highestRow; $row++) {
                    $vacancyValue = $sheet->getCell("B{$row}")->getValue();
                    if ($vacancyValue === 'Итого') {
                        $sheet->getStyle("A{$row}:{$highestColumn}{$row}")->getFont()->setBold(true);
                        $sheet->getStyle("A{$row}:{$highestColumn}{$row}")->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID);
                        $sheet->getStyle("A{$row}:{$highestColumn}{$row}")->getFill()->getStartColor()->setARGB('FFFEECC8');
                    }
                }
            },
        ];
    }
}

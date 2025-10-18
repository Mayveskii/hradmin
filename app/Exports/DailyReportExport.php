<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Illuminate\Support\Collection;

class DailyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    protected array $data;
    protected string $date;

    public function __construct(array $data, string $date)
    {
        $this->data = $data;
        $this->date = $date;
    }

    public function collection()
    {
        $collection = collect();
        $totalCount = array_sum(array_column($this->data, 'cnt'));
        
        // Обрабатываем реальную структуру данных из getRows()
        foreach ($this->data as $row) {
            $percentage = $totalCount > 0 ? round(($row['cnt'] / $totalCount) * 100, 1) : 0;
            $collection->push([
                'date' => $this->date,
                'stage' => $row['stage_label'],
                'count' => $row['cnt'],
                'percentage' => $percentage . '%',
            ]);
        }
        
        return $collection;
    }

    public function headings(): array
    {
        return [
            'Дата',
            'Этап воронки',
            'Количество',
            'Процент от общего',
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
            'A' => 15,
            'B' => 30,
            'C' => 15,
            'D' => 20,
        ];
    }
    
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                
                // Группируем данные по этапам
                $currentStage = '';
                $startRow = 2;
                $groupStart = 2;
                
                foreach ($this->data as $index => $row) {
                    $rowNumber = $index + 2;
                    
                    if ($currentStage !== $row['stage_label']) {
                        if ($currentStage !== '') {
                            // Группируем предыдущую группу
                            if ($startRow < $rowNumber) {
                                $sheet->getRowDimension($startRow)->setOutlineLevel(1);
                                for ($i = $startRow + 1; $i < $rowNumber; $i++) {
                                    $sheet->getRowDimension($i)->setOutlineLevel(2);
                                }
                            }
                        }
                        $currentStage = $row['stage_label'];
                        $startRow = $rowNumber;
                    }
                }
                
                // Группируем последнюю группу
                if ($currentStage !== '') {
                    $sheet->getRowDimension($startRow)->setOutlineLevel(1);
                    for ($i = $startRow + 1; $i <= count($this->data) + 1; $i++) {
                        $sheet->getRowDimension($i)->setOutlineLevel(2);
                    }
                }
                
                // Добавляем автофильтр
                $sheet->setAutoFilter('A1:D' . (count($this->data) + 1));
                
                // Замораживаем первую строку
                $sheet->freezePane('A2');
            },
        ];
    }
}

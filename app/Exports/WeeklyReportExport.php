<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class WeeklyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    protected array $data;
    protected string $weekStart;

    public function __construct(array $data, string $weekStart)
    {
        $this->data = $data;
        $this->weekStart = $weekStart;
    }

    public function collection()
    {
        $collection = collect();
        
        // Обрабатываем реальную структуру данных из getRows()
        foreach ($this->data as $row) {
            $collection->push([
                'date' => $row['week_start'],
                'stage' => $row['stage_label'],
                'count' => $row['cnt'],
                'percentage' => '0%', // Процент не рассчитывается в getRows()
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
                $currentStage = '';
                $startRow = 2;
                
                foreach ($this->data as $index => $row) {
                    $rowNumber = $index + 2;
                    
                    if ($currentStage !== $row['stage_label']) {
                        if ($currentStage !== '') {
                            // Группируем строки от startRow до rowNumber-1
                            for ($i = $startRow; $i < $rowNumber; $i++) {
                                $sheet->getRowDimension($i)->setOutlineLevel(1);
                            }
                        }
                        $currentStage = $row['stage_label'];
                        $startRow = $rowNumber;
                    }
                }
                
                if ($currentStage !== '') {
                    // Группируем последнюю группу
                    for ($i = $startRow; $i <= count($this->data) + 1; $i++) {
                        $sheet->getRowDimension($i)->setOutlineLevel(1);
                    }
                }
            },
        ];
    }
}

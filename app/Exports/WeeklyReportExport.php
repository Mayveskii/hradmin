<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class WeeklyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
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
        
        foreach ($this->data as $date => $dayData) {
            foreach ($dayData as $stageId => $stageData) {
                // Проверяем тип данных и обрабатываем соответственно
                if (is_array($stageData)) {
                    $collection->push([
                        'date' => $date,
                        'stage' => $stageData['name'] ?? $stageId,
                        'count' => $stageData['count'] ?? 0,
                        'percentage' => ($stageData['percentage'] ?? 0) . '%',
                    ]);
                } else {
                    // Если stageData - строка, используем её как название этапа
                    $collection->push([
                        'date' => $date,
                        'stage' => $stageData,
                        'count' => 0,
                        'percentage' => '0%',
                    ]);
                }
            }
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
}

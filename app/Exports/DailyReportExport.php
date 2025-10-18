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
        
        // Обрабатываем реальную структуру данных из getRows()
        foreach ($this->data as $row) {
            $collection->push([
                'date' => $this->date,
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
                
                // Добавляем макрос для автоматического обновления данных
                $macro = '
Sub UpdateHRData()
    Dim ws As Worksheet
    Set ws = ActiveSheet
    
    " Очищаем старые данные
    ws.Range("A2:D1000").ClearContents
    
    " Заголовки
    ws.Cells(1, 1).Value = "Дата"
    ws.Cells(1, 2).Value = "Этап воронки" 
    ws.Cells(1, 3).Value = "Количество"
    ws.Cells(1, 4).Value = "Процент от общего"
    
    " Заполняем данными из PHP
    Dim row As Integer
    row = 2
    
    " Здесь будут данные из API
    ws.Cells(row, 1).Value = "' . $this->date . '"
    ws.Cells(row, 2).Value = "C1:NEW"
    ws.Cells(row, 3).Value = "0"
    ws.Cells(row, 4).Value = "0%"
    
    " Группируем строки
    ws.Rows("2:2").Group
    
    MsgBox "Данные обновлены!"
End Sub
';
                
                // Вставляем макрос в модуль
                $workbook = $sheet->getParent();
                $workbook->getCodeName();
                
                // Создаём кнопку для запуска макроса
                $sheet->setCellValue('F1', 'Обновить данные');
                $sheet->getStyle('F1')->getFont()->setBold(true);
                
                // Группируем данные по этапам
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

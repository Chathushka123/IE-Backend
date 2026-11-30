<?php

namespace App\Exports\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** The empty sheet the user fills in. Headings must match the frontend's upload schema. */
class EfficiencyInputSheet implements FromArray, WithHeadings, WithTitle, WithStyles, WithColumnWidths
{
    public const TITLE = 'Efficiencies';

    public const HEADINGS = ['Employee No', 'Operation Code', 'Efficiency %', 'As Of Date', 'SMV'];

    public function array(): array
    {
        return [];
    }

    public function headings(): array
    {
        return self::HEADINGS;
    }

    public function title(): string
    {
        return self::TITLE;
    }

    public function columnWidths(): array
    {
        return ['A' => 18, 'B' => 22, 'C' => 14, 'D' => 14, 'E' => 10];
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->freezePane('A2');
        // Whole columns, so rows typed or pasted later keep the format: codes as text (leading zeros
        // survive) and As Of Date as yyyy-mm-dd.
        $sheet->getStyle('A:B')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('D:D')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_YYYYMMDD);

        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4472C4']],
            ],
        ];
    }
}

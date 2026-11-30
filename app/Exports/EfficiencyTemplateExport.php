<?php

namespace App\Exports;

use App\Exports\Sheets\EfficiencyInputSheet;
use App\Exports\Sheets\EmployeeLookupSheet;
use App\Exports\Sheets\OperationLookupSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The efficiency upload workbook: an empty input sheet plus the employees and operations to look codes
 * up in. The input sheet must stay first, because the upload reads only the first sheet.
 */
class EfficiencyTemplateExport implements WithMultipleSheets
{
    public function sheets(): array
    {
        return [
            new EfficiencyInputSheet(),
            new EmployeeLookupSheet(),
            new OperationLookupSheet(),
        ];
    }
}

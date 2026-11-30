<?php

namespace App\Exports\Sheets;

use App\Employee;

/** Employees of the selected factories. The columns left of Employee No can all be searched with VLOOKUP. */
class EmployeeLookupSheet extends LookupSheet
{
    public const TITLE = 'Employees';

    public function collection()
    {
        return Employee::with(['factory:id,name', 'team:id,name'])->orderBy('employee_no')->get();
    }

    public function title(): string
    {
        return self::TITLE;
    }

    public function headings(): array
    {
        return ['Full Name', 'NIC No / Passport No / Driving Licence No', 'EPF No', 'Employee No', 'Factory', 'Team', 'Employee Status'];
    }

    public function map($employee): array
    {
        return [
            $employee->full_name ?: trim($employee->first_name . ' ' . $employee->last_name),
            $employee->identification_no,
            $employee->epf_no,
            $employee->employee_no,
            $employee->factory?->name,
            $employee->team?->name,
            $employee->employee_status,
        ];
    }
}

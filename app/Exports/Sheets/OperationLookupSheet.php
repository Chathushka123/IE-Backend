<?php

namespace App\Exports\Sheets;

use App\Operation;

/** All operations. Operation Code is operations.code, the value the upload matches on. */
class OperationLookupSheet extends LookupSheet
{
    public const TITLE = 'Operations';

    public function collection()
    {
        return Operation::with(['productCategory:id,name', 'machineType:id,name'])->orderBy('description')->get();
    }

    public function title(): string
    {
        return self::TITLE;
    }

    public function headings(): array
    {
        return ['Operation Description', 'Operation Code', 'Product Silhouette', 'Machine Type', 'SMV', 'Active'];
    }

    public function map($operation): array
    {
        return [
            $operation->description,
            $operation->code,
            $operation->productCategory?->name,
            $operation->machineType?->name,
            $operation->smv,
            $operation->is_active ? 'Yes' : 'No',
        ];
    }
}

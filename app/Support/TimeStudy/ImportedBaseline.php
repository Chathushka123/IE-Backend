<?php

namespace App\Support\TimeStudy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rules for efficiencies uploaded from before the customer used this system. They are a starting point:
 * once an employee has enough real studies on an operation, the uploaded values stay as history but stop
 * feeding skill-level calculations.
 */
class ImportedBaseline
{
    public const SOURCE_RECORDED = 'recorded';

    public const SOURCE_IMPORTED = 'imported';

    /** Approved, matrix-counting recorded studies of a pair at which its imported values stop counting. */
    public const REPLACED_AFTER_STUDIES = 3;

    /** Percentages at or below this are almost certainly fractions (Excel stores 75% as 0.75). */
    public const FRACTION_CEILING = 2;

    public const MAX_EFFICIENCY_PCT = 200;

    /** Identifies one imported value: an employee has at most one per operation and date. */
    public static function importKey(int $employeeId, int $operationId, string $date): string
    {
        return "{$employeeId}:{$operationId}:{$date}";
    }

    /** The recorded studies that count towards replacing imported values. */
    public static function countableStudies(string $table = 'time_studies'): Builder
    {
        return DB::table($table === 'time_studies' ? 'time_studies' : "time_studies as {$table}")
            ->where("{$table}.source", self::SOURCE_RECORDED)
            ->where("{$table}.counts_in_matrix", true)
            ->where("{$table}.status", 'approved')
            ->whereNotNull("{$table}.efficiency_pct");
    }

    /** Correlated count of countable studies for the employee and operation of the outer time_studies row. */
    public static function countForOuterRow(): Builder
    {
        return self::countableStudies('real_studies')
            ->selectRaw('COUNT(*)')
            ->whereColumn('real_studies.employee_id', 'time_studies.employee_id')
            ->whereColumn('real_studies.operation_id', 'time_studies.operation_id');
    }

    /** Drops imported rows whose employee and operation already have enough recorded studies. */
    public static function excludeReplaced($query): void
    {
        $count = self::countForOuterRow();

        $query->where(function ($q) use ($count) {
            $q->where('time_studies.source', self::SOURCE_RECORDED)
                ->orWhereRaw('(' . $count->toSql() . ') < ?', array_merge($count->getBindings(), [self::REPLACED_AFTER_STUDIES]));
        });
    }
}

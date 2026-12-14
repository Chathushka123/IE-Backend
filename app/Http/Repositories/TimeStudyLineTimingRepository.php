<?php

namespace App\Http\Repositories;

use App\Exceptions\GeneralException;
use App\Style;
use App\StyleOperation;
use App\Support\TimeStudy\StudyTypes;
use Illuminate\Support\Facades\DB;

/**
 * The timings behind the line reports of one style (Yamazumi chart, QCO capacity): each operator's average
 * observed cycle time on each operation they were timed on, and the style's bulletin so untimed operations are
 * not missed.
 *
 * Only raw timings are returned. Loads and capacity depend on figures typed on screen, so the frontend works
 * them out.
 *
 * Unless the user picks study types, Production Floor studies are used: training center studies measure a
 * trainee, not the line. Rejected studies are never used.
 */
class TimeStudyLineTimingRepository
{
    private const DEFAULT_CATEGORY = 'production_floor';

    public static function report(array $filters = []): array
    {
        $styleIds = array_values(array_unique(array_filter((array) ($filters['style_ids'] ?? []))));
        if (count($styleIds) !== 1) {
            throw new GeneralException('Choose exactly one style.');
        }
        // Style is factory scoped, so another factory's style is simply not found.
        $style = Style::find($styleIds[0]);
        if (!$style) {
            throw new GeneralException('Style not found.');
        }

        $types = array_values((array) ($filters['time_study_types'] ?? [])) ?: self::defaultTypes();
        $filters = array_merge($filters, ['style_ids' => [$style->id], 'time_study_types' => $types]);

        $rows = TimeStudyDashboardRepository::baseQuery($filters)
            ->where('time_studies.purpose', 'perf')
            ->where('time_studies.status', '!=', 'rejected')
            ->where('time_studies.avg_cycle_ms', '>', 0)
            ->join('employees as e', 'e.id', '=', 'time_studies.employee_id')
            ->groupBy('time_studies.employee_id', 'time_studies.operation_id', 'e.full_name', 'e.first_name', 'e.last_name')
            ->selectRaw("time_studies.employee_id, time_studies.operation_id, e.full_name, e.first_name, e.last_name,
                AVG(time_studies.avg_cycle_ms) as avg_cycle_ms, COUNT(*) as studies,
                SUM(time_studies.status = 'needs_review') as needs_review")
            ->get();

        return [
            'style' => ['id' => $style->id, 'name' => $style->name, 'style_code' => $style->style_code],
            'time_study_types' => $types,
            'operations' => self::operations($style->id, $rows->pluck('operation_id')->unique()->all(), (array) ($filters['operation_ids'] ?? [])),
            'timings' => $rows->map(fn ($r) => [
                'employee_id' => (int) $r->employee_id,
                'operator' => $r->full_name ?: trim($r->first_name . ' ' . $r->last_name),
                'operation_id' => (int) $r->operation_id,
                'avg_cycle_ms' => (int) round((float) $r->avg_cycle_ms),
                'studies' => (int) $r->studies,
            ])->values()->all(),
            'studies' => (int) $rows->sum('studies'),
            'needs_review' => (int) $rows->sum('needs_review'),
        ];
    }

    /** @return string[] */
    private static function defaultTypes(): array
    {
        return array_values(array_filter(StudyTypes::selectable(), fn ($type) => StudyTypes::TYPES[$type]['category'] === self::DEFAULT_CATEGORY));
    }

    /**
     * The style's active bulletin in sewing order, followed by any operation that was timed for this style
     * but is not on the bulletin (sequence_no null).
     */
    private static function operations(int $styleId, array $timedIds, array $onlyIds): array
    {
        $bulletin = StyleOperation::where('style_id', $styleId)->where('is_active', true)
            ->when($onlyIds, fn ($query) => $query->whereIn('operation_id', $onlyIds))
            ->orderBy('sequence_no')->get(['operation_id', 'sequence_no', 'smv'])->keyBy('operation_id');

        $ids = $bulletin->keys()->merge($timedIds)->unique()->values();
        $labels = DB::table('operations')->whereIn('id', $ids)->get(['id', 'code', 'description', 'smv'])->keyBy('id');

        return $ids->map(function ($id) use ($bulletin, $labels) {
            $operation = $labels[$id] ?? null;
            $step = $bulletin[$id] ?? null;
            $smv = $step->smv ?? $operation->smv ?? null;

            return [
                'operation_id' => (int) $id,
                'label' => $operation ? ($operation->code ? "{$operation->code} — {$operation->description}" : (string) $operation->description) : "Operation #{$id}",
                'sequence_no' => $step ? (int) $step->sequence_no : null,
                'smv' => $smv !== null ? round((float) $smv, 4) : null,
            ];
        })->all();
    }
}

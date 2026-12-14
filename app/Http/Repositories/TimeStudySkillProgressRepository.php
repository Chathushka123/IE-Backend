<?php

namespace App\Http\Repositories;

/**
 * Skill development: how each operator's cycle time and efficiency on an operation changed from one study
 * day to the next, against the efficiency the operation expects of a top level operator.
 *
 * Unless the user picks study types, only Skill Dev capacity studies are used: they are the ones recorded to
 * follow an operator's progress. Rejected studies are never used.
 */
class TimeStudySkillProgressRepository
{
    private const DEFAULT_TYPE = 'skill_dev_capacity_study';

    public static function report(array $filters = []): array
    {
        $types = array_values((array) ($filters['time_study_types'] ?? [])) ?: [self::DEFAULT_TYPE];

        $rows = TimeStudyDashboardRepository::baseQuery(array_merge($filters, ['time_study_types' => $types]))
            ->where('time_studies.purpose', 'perf')
            ->where('time_studies.status', '!=', 'rejected')
            ->where('time_studies.avg_cycle_ms', '>', 0)
            ->join('employees as e', 'e.id', '=', 'time_studies.employee_id')
            ->join('operations as o', 'o.id', '=', 'time_studies.operation_id')
            ->groupBy('time_studies.employee_id', 'time_studies.operation_id', 'time_studies.study_date', 'e.full_name', 'e.first_name', 'e.last_name', 'o.code', 'o.description', 'o.expected_top_level_efficiency')
            ->orderBy('time_studies.study_date')
            ->selectRaw("time_studies.employee_id, time_studies.operation_id, time_studies.study_date, e.full_name, e.first_name, e.last_name,
                o.code, o.description, o.expected_top_level_efficiency,
                AVG(time_studies.avg_cycle_ms) as avg_cycle_ms, AVG(time_studies.efficiency_pct) as efficiency_pct,
                COUNT(*) as studies, SUM(time_studies.status = 'needs_review') as needs_review")
            ->get();

        $series = $rows->groupBy(fn ($r) => "{$r->employee_id}-{$r->operation_id}")->map(function ($days) {
            $first = $days->first();

            return [
                'employee_id' => (int) $first->employee_id,
                'operator' => $first->full_name ?: trim($first->first_name . ' ' . $first->last_name),
                'operation_id' => (int) $first->operation_id,
                'operation' => $first->code ? "{$first->code} — {$first->description}" : (string) $first->description,
                'target_pct' => (float) $first->expected_top_level_efficiency,
                'points' => $days->map(fn ($r) => [
                    'date' => (string) $r->study_date,
                    'avg_cycle_ms' => (int) round((float) $r->avg_cycle_ms),
                    'efficiency_pct' => $r->efficiency_pct !== null ? round((float) $r->efficiency_pct, 1) : null,
                    'studies' => (int) $r->studies,
                ])->values()->all(),
            ];
        })->sortBy([['operator', 'asc'], ['operation', 'asc']])->values()->all();

        return [
            'time_study_types' => $types,
            'series' => $series,
            'studies' => (int) $rows->sum('studies'),
            'needs_review' => (int) $rows->sum('needs_review'),
        ];
    }
}

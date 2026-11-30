<?php

namespace Tests\Unit;

use App\Exports\TimeStudyExport;
use App\Http\Repositories\TimeStudyDashboardRepository;
use Tests\TestCase;

class TimeStudyFilterTest extends TestCase
{
    public function test_dashboard_query_filters_on_conducted_by_not_created_by(): void
    {
        $query = TimeStudyDashboardRepository::baseQuery(['conducted_by_ids' => [3, 7]]);

        $this->assertStringContainsString('`time_studies`.`conducted_by_id` in (?, ?)', $query->toSql());
        $this->assertStringNotContainsString('created_by_id', $query->toSql());
        $this->assertSame(['recorded', 3, 7], $query->getBindings());
    }

    public function test_dashboard_query_ignores_empty_conducted_by(): void
    {
        $query = TimeStudyDashboardRepository::baseQuery(['conducted_by_ids' => []]);

        $this->assertStringNotContainsString('conducted_by_id', $query->toSql());
    }

    public function test_export_query_filters_on_conducted_by(): void
    {
        $query = TimeStudyExport::filteredQuery(['conducted_by_ids' => [5]]);

        $this->assertStringContainsString('`conducted_by_id` in (?)', $query->toSql());
        $this->assertSame([5], $query->getBindings());
    }

    public function test_matrix_only_restricts_to_approved_studies_of_matrix_templates(): void
    {
        $query = TimeStudyDashboardRepository::baseQuery([], true);
        $sql = $query->toSql();

        $this->assertStringContainsString('`time_studies`.`counts_in_matrix` = ?', $sql);
        $this->assertStringContainsString('`time_studies`.`status` = ?', $sql);
        $this->assertSame([true, 'approved'], array_slice($query->getBindings(), 0, 2));
    }

    public function test_matrix_only_includes_imported_values_until_enough_studies_exist(): void
    {
        $query = TimeStudyDashboardRepository::baseQuery([], true);

        $this->assertStringContainsString('`time_studies`.`source` = ? or (select COUNT(*)', $query->toSql());
        // recorded row, or fewer than 3 recorded, matrix-counting, approved studies of the same pair
        $this->assertSame(['recorded', 'recorded', true, 'approved', 3], array_slice($query->getBindings(), 2));
    }

    public function test_reports_see_every_recorded_study_by_default(): void
    {
        $sql = TimeStudyDashboardRepository::baseQuery([])->toSql();

        $this->assertStringNotContainsString('counts_in_matrix', $sql);
        $this->assertStringNotContainsString('`status`', $sql);
        $this->assertStringContainsString('`time_studies`.`source` = ?', $sql);
    }
}

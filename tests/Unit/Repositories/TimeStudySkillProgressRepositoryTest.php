<?php

namespace Tests\Unit\Repositories;

use App\Http\Repositories\TimeStudySkillProgressRepository as Progress;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProductFamilies;

class TimeStudySkillProgressRepositoryTest extends RepositoryTestCase
{
    public function testAnEmptyReportHasTheSameShapeAsAFullOne()
    {
        $this->actingAsTestUser();

        $report = Progress::report();

        $this->assertSame([], $report['series']);
        $this->assertSame(0, $report['studies']);
        $this->assertSame(['skill_dev_capacity_study'], $report['time_study_types']);
    }

    public function testEachStudyDayIsOnePointInDateOrder()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 0, 0, '2026-10-05', 30000, 60);
        $this->study($c, 0, 0, '2026-10-01', 40000, 45, ['status' => 'needs_review']);
        $this->study($c, 0, 0, '2026-10-05', 26000, 70);

        $report = Progress::report();

        $series = $report['series'][0];
        $this->assertSame('Jane Doe', $series['operator']);
        $this->assertSame(85.0, $series['target_pct']);
        $this->assertSame([
            ['date' => '2026-10-01', 'avg_cycle_ms' => 40000, 'efficiency_pct' => 45.0, 'studies' => 1],
            ['date' => '2026-10-05', 'avg_cycle_ms' => 28000, 'efficiency_pct' => 65.0, 'studies' => 2],
        ], $series['points']);
        $this->assertSame(3, $report['studies']);
        $this->assertSame(1, $report['needs_review']);
    }

    public function testEveryOperatorAndOperationPairIsItsOwnSeriesSortedByOperator()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 1, 1, '2026-10-01', 30000, 60);
        $this->study($c, 1, 0, '2026-10-01', 30000, 60);
        $this->study($c, 0, 0, '2026-10-01', 30000, 60);

        $series = Progress::report()['series'];

        $this->assertSame(['Jane Doe', 'Jane Doe', 'Joan Doe'], array_column($series, 'operator'));
        $this->assertSame([$c['operations'][0], $c['operations'][1], $c['operations'][1]], array_column($series, 'operation_id'));
    }

    public function testAStudyWithoutAnSmvKeepsItsTimeButHasNoEfficiency()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 0, 0, '2026-10-01', 30000, null);

        $point = Progress::report()['series'][0]['points'][0];

        $this->assertSame(30000, $point['avg_cycle_ms']);
        $this->assertNull($point['efficiency_pct']);
    }

    public function testRejectedSmvAndOtherTypesAreLeftOutUnlessTheTypeIsChosen()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 0, 0, '2026-10-01', 30000, 60);
        $this->study($c, 0, 0, '2026-10-02', 90000, 10, ['status' => 'rejected']);
        $this->study($c, 0, 0, '2026-10-03', 90000, 10, ['purpose' => 'smv']);
        $this->study($c, 0, 0, '2026-10-04', 90000, 10, ['time_study_type' => 'time_study']);

        $this->assertSame(['2026-10-01'], array_column(Progress::report()['series'][0]['points'], 'date'));
        $this->assertSame(['2026-10-04'], array_column(Progress::report(['time_study_types' => ['time_study']])['series'][0]['points'], 'date'));
    }

    public function testTheCommonFiltersApply()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 0, 0, '2026-09-01', 30000, 60);
        $this->study($c, 0, 0, '2026-10-01', 30000, 60);
        $this->study($c, 0, 1, '2026-10-01', 30000, 60);

        $series = Progress::report(['study_date_from' => '2026-10-01', 'employee_ids' => [$c['employees'][0]]])['series'];

        $this->assertCount(1, $series);
        $this->assertSame(['2026-10-01'], array_column($series[0]['points'], 'date'));
    }

    /** A factory, two operations (top level 85%) and two operators. */
    private function context(): array
    {
        $unique = strtoupper(substr(md5(uniqid('', true)), 0, 8));
        $factory = DB::table('factories')->insertGetId(['name' => 'Plant '.$unique, 'code' => 'PL'.substr($unique, 0, 6), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $baseCategoryId = DB::table('base_operation_categories')->insertGetId(['name' => 'Cat '.$unique, 'created_at' => now(), 'updated_at' => now()]);
        $gradeId = DB::table('operation_grades')->insertGetId(['name' => 'Grade '.$unique, 'code' => 'OG'.$unique, 'created_at' => now(), 'updated_at' => now()]);
        $groupId = DB::table('product_groups')->insertGetId(['name' => 'Group '.$unique, 'code' => 'PG'.$unique, 'created_at' => now(), 'updated_at' => now()]);
        $category = DB::table('product_categories')->insertGetId(['name' => 'Category '.$unique, 'code' => 'PC'.$unique, ...ProductFamilies::placement($groupId), 'created_at' => now(), 'updated_at' => now()]);
        $machineCategoryId = DB::table('machine_categories')->insertGetId(['name' => 'MC '.$unique, 'created_at' => now(), 'updated_at' => now()]);
        $machineId = DB::table('machine_types')->insertGetId(['name' => 'Machine '.$unique, 'code' => 'MT'.$unique, 'machine_category_id' => $machineCategoryId, 'created_at' => now(), 'updated_at' => now()]);

        $operations = [];
        foreach ([1, 2] as $i) {
            $baseId = DB::table('base_operations')->insertGetId(['name' => "Op {$i} {$unique}", 'code' => "BO{$i}{$unique}", 'base_operation_category_id' => $baseCategoryId, 'created_at' => now(), 'updated_at' => now()]);
            $operations[] = DB::table('operations')->insertGetId([
                'code' => "OP{$i}{$unique}", 'description' => "Operation {$i}", 'base_operation_id' => $baseId, 'grade_id' => $gradeId, 'sequence_no' => $i,
                'product_category_id' => $category, 'machine_type_id' => $machineId, 'smv' => 0.5, 'expected_top_level_efficiency' => 85, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $employees = [];
        foreach (['Jane', 'Joan'] as $i => $first) {
            $hierarchyId = DB::table('management_hierarchies')->insertGetId(['name' => 'Operator '.$unique.$i, 'seq_no' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $employees[] = DB::table('employees')->insertGetId([
                'employee_no' => 'EMP-'.$unique.$i, 'identification_no' => 'NIC-'.$unique.$i, 'first_name' => $first, 'last_name' => 'Doe',
                'management_hierarchy_id' => $hierarchyId, 'factory_id' => $factory, 'employee_status' => 'Active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return compact('factory', 'operations', 'employees');
    }

    private function study(array $c, int $operation, int $employee, string $date, int $avgCycleMs, ?float $efficiency, array $overrides = []): void
    {
        DB::table('time_studies')->insert(array_merge([
            'factory_id' => $c['factory'], 'study_date' => $date, 'time_study_type' => 'skill_dev_capacity_study',
            'operation_id' => $c['operations'][$operation], 'employee_id' => $c['employees'][$employee], 'avg_cycle_ms' => $avgCycleMs, 'efficiency_pct' => $efficiency,
        ], $overrides));
    }
}

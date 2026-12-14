<?php

namespace Tests\Unit\Repositories;

use App\Exceptions\GeneralException;
use App\Http\Repositories\TimeStudyLineTimingRepository as LineTimings;
use App\Support\FactoryContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProductFamilies;

class TimeStudyLineTimingRepositoryTest extends RepositoryTestCase
{
    public function testItNeedsExactlyOneStyle()
    {
        $this->actingAsTestUser();
        $c = $this->context();

        foreach ([[], ['style_ids' => [$c['style'], $this->style($c['category'])]]] as $filters) {
            try {
                LineTimings::report($filters);
                $this->fail('A line report without exactly one style was built.');
            } catch (GeneralException $e) {
                $this->assertStringContainsString('exactly one style', $e->getMessage());
            }
        }
    }

    public function testEachOperatorsTimeOnAnOperationIsAveraged()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 0, 0, 30000);
        $this->study($c, 0, 0, 34000, ['time_study_type' => 'yamazumi_study', 'status' => 'needs_review']);
        $this->study($c, 0, 1, 40000, ['time_study_type' => 'production_study']);

        $report = LineTimings::report(['style_ids' => [$c['style']]]);

        $byOperator = collect($report['timings'])->keyBy('employee_id');
        $this->assertCount(2, $byOperator);
        $this->assertSame(32000, $byOperator[$c['employees'][0]]['avg_cycle_ms']);
        $this->assertSame(2, $byOperator[$c['employees'][0]]['studies']);
        $this->assertSame(40000, $byOperator[$c['employees'][1]]['avg_cycle_ms']);
        $this->assertSame('Jane Doe', $byOperator[$c['employees'][0]]['operator']);
        $this->assertSame(3, $report['studies']);
        $this->assertSame(1, $report['needs_review']);
    }

    public function testTheBulletinIsReturnedInSewingOrderIncludingUntimedOperations()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 1, 0, 30000);

        $report = LineTimings::report(['style_ids' => [$c['style']]]);

        $this->assertSame([$c['operations'][1], $c['operations'][0]], array_column($report['operations'], 'operation_id'));
        $this->assertSame([1, 2], array_column($report['operations'], 'sequence_no'));
        // The bulletin's own SMV wins over the operation's default.
        $this->assertSame([0.75, 0.5], array_column($report['operations'], 'smv'));
    }

    public function testATimedOperationThatIsNotOnTheBulletinStillAppears()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        DB::table('style_operations')->where('style_id', $c['style'])->where('operation_id', $c['operations'][0])->update(['is_active' => false]);
        $this->study($c, 0, 0, 30000);

        $operations = LineTimings::report(['style_ids' => [$c['style']]])['operations'];

        $this->assertSame([$c['operations'][1], $c['operations'][0]], array_column($operations, 'operation_id'));
        $this->assertNull($operations[1]['sequence_no']);
    }

    public function testRejectedSmvTrainingCenterAndOtherStyleStudiesAreLeftOut()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 0, 0, 30000);
        $this->study($c, 0, 0, 90000, ['status' => 'rejected']);
        $this->study($c, 0, 0, 90000, ['purpose' => 'smv']);
        $this->study($c, 0, 0, 90000, ['time_study_type' => 'tc_operation']);
        $this->study($c, 0, 0, 90000, ['time_study_type' => 'qco_capacity_study']);
        $this->study($c, 0, 0, 90000, ['style_id' => $this->style($c['category'])]);

        $report = LineTimings::report(['style_ids' => [$c['style']]]);

        $this->assertSame(30000, $report['timings'][0]['avg_cycle_ms']);
        $this->assertSame(1, $report['studies']);
        $this->assertSame(['time_study', 'production_study', 'yamazumi_study'], $report['time_study_types']);
    }

    public function testChosenStudyTypesReplaceTheDefault()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $this->study($c, 0, 0, 30000);
        $this->study($c, 0, 0, 50000, ['time_study_type' => 'yamazumi_study']);

        $report = LineTimings::report(['style_ids' => [$c['style']], 'time_study_types' => ['yamazumi_study']]);

        $this->assertSame(50000, $report['timings'][0]['avg_cycle_ms']);
        $this->assertSame(['yamazumi_study'], $report['time_study_types']);
    }

    public function testAnotherFactorysStyleIsNotFound()
    {
        $this->actingAsTestUser();
        $c = $this->context();
        $other = DB::table('factories')->insertGetId(['name' => 'Other '.uniqid(), 'code' => 'OT'.strtoupper(substr(uniqid(), -6)), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        FactoryContext::reset();
        FactoryContext::set([$other]);

        try {
            $this->expectException(GeneralException::class);
            $this->expectExceptionMessage('Style not found');
            LineTimings::report(['style_ids' => [$c['style']]]);
        } finally {
            FactoryContext::reset();
        }
    }

    /** A factory, a style with two bulletin steps (the second operation is sewn first) and two operators. */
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

        $style = $this->style($category);
        DB::table('factory_style')->insert(['factory_id' => $factory, 'style_id' => $style]);

        $operations = [];
        foreach ([1, 2] as $i) {
            $baseId = DB::table('base_operations')->insertGetId(['name' => "Op {$i} {$unique}", 'code' => "BO{$i}{$unique}", 'base_operation_category_id' => $baseCategoryId, 'created_at' => now(), 'updated_at' => now()]);
            $operations[] = DB::table('operations')->insertGetId([
                'code' => "OP{$i}{$unique}", 'description' => "Operation {$i}", 'base_operation_id' => $baseId, 'grade_id' => $gradeId, 'sequence_no' => $i,
                'product_category_id' => $category, 'machine_type_id' => $machineId, 'smv' => 0.5, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ([[1, 1, 0.75], [0, 2, null]] as [$index, $sequence, $smv]) {
            DB::table('style_operations')->insert(['style_id' => $style, 'operation_id' => $operations[$index], 'sequence_no' => $sequence, 'smv' => $smv, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        $employees = [];
        foreach (['Jane', 'Joan'] as $i => $first) {
            $hierarchyId = DB::table('management_hierarchies')->insertGetId(['name' => 'Operator '.$unique.$i, 'seq_no' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $employees[] = DB::table('employees')->insertGetId([
                'employee_no' => 'EMP-'.$unique.$i, 'identification_no' => 'NIC-'.$unique.$i, 'first_name' => $first, 'last_name' => 'Doe',
                'management_hierarchy_id' => $hierarchyId, 'factory_id' => $factory, 'employee_status' => 'Active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return compact('factory', 'category', 'style', 'operations', 'employees');
    }

    private function style(int $categoryId): int
    {
        $unique = strtoupper(substr(md5(uniqid('', true)), 0, 8));
        $customerId = DB::table('customers')->insertGetId(['description' => 'Customer '.$unique, 'code' => 'CU'.$unique, 'created_at' => now(), 'updated_at' => now()]);
        $seasonId = DB::table('seasons')->insertGetId(['name' => 'Season '.$unique, 'code' => 'SE'.$unique, 'customer_id' => $customerId, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('styles')->insertGetId([
            'name' => 'Style '.$unique, 'style_code' => 'ST'.$unique, 'product_category_id' => $categoryId,
            'customer_id' => $customerId, 'season_id' => $seasonId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function study(array $c, int $operation, int $employee, int $avgCycleMs, array $overrides = []): void
    {
        DB::table('time_studies')->insert(array_merge([
            'factory_id' => $c['factory'], 'study_date' => now()->toDateString(), 'time_study_type' => 'time_study', 'style_id' => $c['style'],
            'operation_id' => $c['operations'][$operation], 'employee_id' => $c['employees'][$employee], 'avg_cycle_ms' => $avgCycleMs,
        ], $overrides));
    }
}

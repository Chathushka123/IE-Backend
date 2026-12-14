<?php

namespace Tests\Feature;

use App\Employee;
use App\Exports\EmployeesExport;
use App\Http\Repositories\EmployeeDashboardRepository;
use App\Http\Repositories\EmployeeRepository;
use App\Http\Repositories\TeamRepository;
use App\Support\TeamNames;
use App\Team;
use App\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Team names and codes are unique per factory only: two factories may both have "Line 01". Covers saving
 * teams, and reading a team back from the text a spreadsheet carries.
 */
class TeamNamePerFactoryTest extends TestCase
{
    use RefreshDatabase;

    private int $factoryA;

    private int $factoryB;

    private int $department;

    private int $section;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factoryA = $this->insert('factories', ['name' => 'Plant A', 'code' => 'PLA', 'is_active' => true]);
        $this->factoryB = $this->insert('factories', ['name' => 'Plant B', 'code' => 'PLB', 'is_active' => true]);
        $this->department = $this->insert('departments', ['name' => 'Production', 'code' => 'PRD', 'is_active' => true]);
        $this->section = $this->insert('sections', ['name' => 'Sewing', 'code' => 'SEW', 'department_id' => $this->department, 'is_active' => true]);
        $this->insert('management_hierarchies', ['name' => 'Operator', 'seq_no' => 1, 'retirement_age' => 55]);
        Auth::login(User::find($this->insert('users', [
            'name' => 'Planner', 'email' => 'planner@example.com', 'password' => bcrypt('Password1'),
            'is_active' => true, 'common_user_state' => 0,
        ])));
    }

    // Fixtures go through the query builder so they need no model events.
    private function insert(string $table, array $attributes): int
    {
        return DB::table($table)->insertGetId($attributes + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Line 01', 'code' => 'L01', 'factory_id' => $this->factoryA,
            'section_id' => $this->section, 'department_id' => $this->department, 'is_active' => true,
        ];
    }

    private function team(int $factoryId, string $name = 'Line 01', string $code = 'L01'): Team
    {
        return TeamRepository::createRec($this->payload(['factory_id' => $factoryId, 'name' => $name, 'code' => $code]));
    }

    private function rename(Team $team, string $name): Team
    {
        return TeamRepository::updateRec($team->id, ['name' => $name, 'updated_at' => $team->fresh()->updated_at]);
    }

    // ─── Saving ──────────────────────────────────────────────────────────────

    public function test_two_factories_can_have_a_team_of_the_same_name_and_code(): void
    {
        $this->team($this->factoryA);
        $this->team($this->factoryB);

        $this->assertSame(2, DB::table('teams')->where('name', 'Line 01')->where('code', 'L01')->count());
    }

    public function test_one_factory_cannot_have_two_teams_of_a_name_whatever_the_case(): void
    {
        $this->team($this->factoryA);

        $this->expectExceptionMessage('This factory already has a team with this name.');
        $this->team($this->factoryA, 'LINE 01', 'L02');
    }

    public function test_one_factory_cannot_have_two_teams_of_a_code(): void
    {
        $this->team($this->factoryA);

        $this->expectExceptionMessage('This factory already has a team with this code.');
        $this->team($this->factoryA, 'Line 02', 'L01');
    }

    public function test_renaming_may_match_another_factorys_team_and_saving_a_team_as_it_is_still_works(): void
    {
        $this->team($this->factoryA);
        $other = $this->team($this->factoryB, 'Line 02', 'L02');

        $this->assertSame('Line 01', $this->rename($other, 'Line 01')->name);
        $this->assertSame('Line 01', $this->rename($other, 'Line 01')->name);
    }

    public function test_renaming_onto_a_name_of_the_same_factory_is_rejected(): void
    {
        $this->team($this->factoryA);
        $second = $this->team($this->factoryA, 'Line 02', 'L02');

        $this->expectExceptionMessage('This factory already has a team with this name.');
        $this->rename($second, 'Line 01');
    }

    public function test_the_database_enforces_the_name_per_factory_too(): void
    {
        $this->team($this->factoryA);

        $this->expectException(QueryException::class);
        $this->insert('teams', $this->payload(['code' => 'L09']));
    }

    // ─── Reading a team back from text ───────────────────────────────────────

    public function test_only_a_shared_name_is_labelled_with_its_factory_code(): void
    {
        $a = $this->team($this->factoryA);
        $b = $this->team($this->factoryB);
        $only = $this->team($this->factoryA, 'Packing', 'PCK');

        // Keyed by team id; the order the ids come back in is irrelevant.
        $this->assertEquals(
            [$a->id => 'Line 01 (PLA)', $b->id => 'Line 01 (PLB)', $only->id => 'Packing'],
            TeamNames::labels()
        );
    }

    public function test_a_name_means_the_rows_own_factory_first(): void
    {
        $this->team($this->factoryA);
        $b = $this->team($this->factoryB);

        $this->assertSame($b->id, TeamNames::resolve('line 01', $this->factoryB, 'Team'));
    }

    public function test_a_factory_code_suffix_picks_the_other_factorys_team(): void
    {
        $this->team($this->factoryA);
        $b = $this->team($this->factoryB);

        $this->assertSame($b->id, TeamNames::resolve('Line 01 (plb)', $this->factoryA, 'Base Team'));
    }

    public function test_a_name_only_one_factory_has_needs_no_suffix(): void
    {
        $b = $this->team($this->factoryB, 'Finishing', 'FIN');

        $this->assertSame($b->id, TeamNames::resolve('Finishing', $this->factoryA, 'Base Team'));
    }

    public function test_brackets_that_belong_to_the_name_are_kept(): void
    {
        $team = $this->team($this->factoryA, 'Line 01 (Night)', 'L1N');

        $this->assertSame($team->id, TeamNames::resolve('Line 01 (Night)', $this->factoryA, 'Team'));
        $this->assertSame($team->id, TeamNames::resolve('Line 01 (Night) (PLA)', $this->factoryB, 'Team'));
    }

    public function test_a_name_shared_by_two_other_factories_is_refused_rather_than_guessed(): void
    {
        $this->team($this->factoryA);
        $this->team($this->factoryB);
        $third = $this->insert('factories', ['name' => 'Plant C', 'code' => 'PLC', 'is_active' => true]);

        $this->expectExceptionMessage("Base Team 'Line 01' is used by more than one factory");
        TeamNames::resolve('Line 01', $third, 'Base Team');
    }

    public function test_an_unknown_name_is_reported_and_a_blank_cell_is_ignored(): void
    {
        $this->assertNull(TeamNames::resolve('  ', $this->factoryA, 'Team'));

        $this->expectExceptionMessage("Team 'Nope' not found");
        TeamNames::resolve('Nope', $this->factoryA, 'Team');
    }

    public function test_an_exported_file_uploads_back_onto_the_same_teams(): void
    {
        $own = $this->team($this->factoryB);
        $home = $this->team($this->factoryA);
        $row = [
            'identification_no' => '199012345678', 'first_name' => 'John', 'last_name' => 'Doe',
            'management_hierarchy' => 'Operator', 'factory' => 'Plant B',
        ];

        $summary = EmployeeRepository::importRows(collect([$row + ['production_line' => 'Line 01', 'base_line' => 'Line 01 (PLA)']]));
        $this->assertSame([], $summary['failed']);
        $employee = Employee::firstOrFail();
        $this->assertSame([$own->id, $home->id], [$employee->team_id, $employee->base_team_id]);

        $export = new EmployeesExport();
        $cells = array_combine($export->headings(), $export->map($employee));
        $this->assertSame(['Line 01 (PLB)', 'Line 01 (PLA)'], [$cells['Team'], $cells['Base Team']]);

        EmployeeRepository::importRows(collect([$row + ['production_line' => $cells['Team'], 'base_line' => $cells['Base Team']]]));
        $employee->refresh();
        $this->assertSame([$own->id, $home->id], [$employee->team_id, $employee->base_team_id]);
    }

    public function test_the_dashboard_tells_two_factories_teams_apart(): void
    {
        foreach ([$this->factoryA => '199012345671', $this->factoryB => '199012345672'] as $factoryId => $nic) {
            EmployeeRepository::createRec([
                'identification_no' => $nic, 'first_name' => 'John', 'last_name' => 'Doe',
                'management_hierarchy_id' => DB::table('management_hierarchies')->value('id'),
                'factory_id' => $factoryId, 'team_id' => $this->team($factoryId)->id,
            ]);
        }

        $data = EmployeeDashboardRepository::getDashboardData(null, null);

        $this->assertEqualsCanonicalizing(['Line 01 (PLA)', 'Line 01 (PLB)'], array_column($data['by_production_line'], 'label'));
        $this->assertSame(['Operator'], array_column($data['by_management_hierarchy'], 'label'));
    }
}

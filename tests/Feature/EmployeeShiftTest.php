<?php

namespace Tests\Feature;

use App\Employee;
use App\EmployeeFieldChange;
use App\Exports\EmployeesExport;
use App\Http\Repositories\EmployeeRepository;
use App\Http\Repositories\ShiftRepository;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** An employee may belong to a shift of their own factory: validation, journey, Excel import/export and deletion. */
class EmployeeShiftTest extends TestCase
{
    use RefreshDatabase;

    private int $factoryA;

    private int $factoryB;

    private int $hierarchy;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factoryA = $this->insert('factories', ['name' => 'Plant A', 'code' => 'PL-A', 'is_active' => true]);
        $this->factoryB = $this->insert('factories', ['name' => 'Plant B', 'code' => 'PL-B', 'is_active' => true]);
        $this->hierarchy = $this->insert('management_hierarchies', ['name' => 'Operator', 'seq_no' => 1, 'retirement_age' => 55]);
        $this->userId = $this->insert('users', [
            'name' => 'Planner',
            'email' => 'planner@example.com',
            'password' => bcrypt('Password1'),
            'is_active' => true,
            'common_user_state' => 0,
        ]);
        Auth::login(User::find($this->userId));
    }

    // Fixtures go through the query builder so they need no model events.
    private function insert(string $table, array $attributes): int
    {
        return DB::table($table)->insertGetId($attributes + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function makeShift(string $code, ?int $factoryId = null, array $overrides = []): int
    {
        return $this->insert('shifts', $overrides + [
            'factory_id' => $factoryId ?? $this->factoryA,
            'name' => "Shift $code",
            'code' => $code,
            'is_active' => true,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'identification_no' => '199012345678',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'management_hierarchy_id' => $this->hierarchy,
            'factory_id' => $this->factoryA,
        ];
    }

    private function create(array $overrides = []): Employee
    {
        return EmployeeRepository::createRec($this->payload($overrides));
    }

    /** Updates through the repository the way the API does: the caller sends the employee's updated_at. */
    private function update(Employee $employee, array $changes): Employee
    {
        return EmployeeRepository::updateRec($employee->id, $changes + ['updated_at' => $employee->fresh()->updated_at]);
    }

    private function journey(Employee $employee): Collection
    {
        return EmployeeFieldChange::where('employee_id', $employee->id)->where('field', 'shift_id')->orderBy('id')->get();
    }

    private function importRow(array $overrides = []): array
    {
        return $overrides + [
            'identification_no' => '199012345678',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'management_hierarchy' => 'Operator',
            'factory' => 'Plant A',
        ];
    }

    // ─── Assigning ───────────────────────────────────────────────────────────

    public function test_an_employee_needs_no_shift(): void
    {
        $this->assertNull($this->create()->shift_id);
        $this->assertCount(0, $this->journey($this->create(['identification_no' => '199012345679'])));
    }

    public function test_an_employee_can_be_given_a_shift_of_their_factory(): void
    {
        $shift = $this->makeShift('GEN');

        $employee = $this->create(['shift_id' => $shift]);

        $this->assertSame($shift, $employee->fresh()->shift_id);
        $this->assertSame('GEN', $employee->fresh()->shift->code);
    }

    public function test_a_shift_of_another_factory_is_rejected(): void
    {
        $this->expectExceptionMessage("Select an active shift of the employee's factory.");

        $this->create(['shift_id' => $this->makeShift('OTH', $this->factoryB)]);
    }

    public function test_an_unknown_shift_is_rejected(): void
    {
        $this->expectExceptionMessage("Select an active shift of the employee's factory.");

        $this->create(['shift_id' => 999999]);
    }

    public function test_an_inactive_shift_cannot_be_newly_assigned(): void
    {
        $this->expectExceptionMessage("Select an active shift of the employee's factory.");

        $this->create(['shift_id' => $this->makeShift('OLD', null, ['is_active' => false])]);
    }

    public function test_an_employee_keeps_a_shift_that_later_becomes_inactive(): void
    {
        $shift = $this->makeShift('GEN');
        $employee = $this->create(['shift_id' => $shift]);
        DB::table('shifts')->where('id', $shift)->update(['is_active' => false]);

        $updated = $this->update($employee, ['last_name' => 'Smith']);

        $this->assertSame($shift, $updated->shift_id);
    }

    public function test_the_shift_can_be_removed(): void
    {
        $employee = $this->create(['shift_id' => $this->makeShift('GEN')]);

        $this->assertNull($this->update($employee, ['shift_id' => null])->shift_id);
    }

    // ─── Moving factory ──────────────────────────────────────────────────────

    public function test_moving_to_another_factory_drops_the_old_shift(): void
    {
        $employee = $this->create(['shift_id' => $this->makeShift('GEN')]);

        $moved = $this->update($employee, ['factory_id' => $this->factoryB]);

        $this->assertNull($moved->shift_id);
    }

    public function test_moving_to_another_factory_can_name_a_shift_there(): void
    {
        $employee = $this->create(['shift_id' => $this->makeShift('GEN')]);
        $shiftB = $this->makeShift('GEN', $this->factoryB);

        $moved = $this->update($employee, ['factory_id' => $this->factoryB, 'shift_id' => $shiftB]);

        $this->assertSame($shiftB, $moved->shift_id);
    }

    public function test_moving_to_another_factory_cannot_keep_the_old_factorys_shift(): void
    {
        $shift = $this->makeShift('GEN');
        $employee = $this->create(['shift_id' => $shift]);

        $this->expectExceptionMessage("Select an active shift of the employee's factory.");

        $this->update($employee, ['factory_id' => $this->factoryB, 'shift_id' => $shift]);
    }

    // ─── Journey ─────────────────────────────────────────────────────────────

    public function test_shift_changes_are_recorded_in_the_journey_with_names(): void
    {
        $first = $this->makeShift('GEN');
        $second = $this->makeShift('NGT');
        $employee = $this->create(['shift_id' => $first]);

        $this->update($employee, ['shift_id' => $second]);
        $this->update($employee, ['shift_id' => null]);

        $rows = $this->journey($employee);
        $this->assertSame([null, 'Shift GEN', 'Shift NGT'], $rows->pluck('old_label')->all());
        $this->assertSame(['Shift GEN', 'Shift NGT', null], $rows->pluck('new_label')->all());
    }

    public function test_an_update_that_keeps_the_shift_adds_no_journey_row(): void
    {
        $employee = $this->create(['shift_id' => $this->makeShift('GEN')]);

        $this->update($employee, ['last_name' => 'Smith']);

        $this->assertCount(1, $this->journey($employee));
    }

    // ─── Excel import ────────────────────────────────────────────────────────

    public function test_import_finds_the_shift_by_code_in_the_employees_factory(): void
    {
        // Both factories have a "GEN"; the one of the row's factory must win.
        $this->makeShift('GEN', $this->factoryB);
        $shiftA = $this->makeShift('GEN');

        $summary = EmployeeRepository::importRows(collect([$this->importRow(['shift' => 'gen'])]));

        $this->assertSame(1, $summary['created']);
        $this->assertSame($shiftA, Employee::where('identification_no', '199012345678')->value('shift_id'));
    }

    public function test_import_also_accepts_the_shift_name(): void
    {
        $shift = $this->makeShift('GEN');

        EmployeeRepository::importRows(collect([$this->importRow(['shift' => 'Shift GEN'])]));

        $this->assertSame($shift, Employee::where('identification_no', '199012345678')->value('shift_id'));
    }

    public function test_import_rejects_a_shift_that_only_exists_in_another_factory(): void
    {
        $this->makeShift('OTH', $this->factoryB);

        $summary = EmployeeRepository::importRows(collect([$this->importRow(['shift' => 'OTH'])]));

        $this->assertSame(0, $summary['created']);
        $this->assertStringContainsString("Shift 'OTH' not found", $summary['failed'][0]['error']);
    }

    public function test_import_with_a_blank_shift_keeps_the_current_one(): void
    {
        $shift = $this->makeShift('GEN');
        $this->create(['shift_id' => $shift]);

        $summary = EmployeeRepository::importRows(collect([$this->importRow(['shift' => null, 'last_name' => 'Smith'])]));

        $this->assertSame(1, $summary['updated']);
        $this->assertSame($shift, Employee::where('identification_no', '199012345678')->value('shift_id'));
    }

    public function test_import_moving_an_employee_to_another_factory_without_a_shift_clears_it(): void
    {
        $this->create(['shift_id' => $this->makeShift('GEN')]);

        $summary = EmployeeRepository::importRows(collect([$this->importRow(['factory' => 'Plant B'])]));

        $this->assertSame(1, $summary['updated']);
        $this->assertNull(Employee::where('identification_no', '199012345678')->value('shift_id'));
    }

    // ─── Excel export ────────────────────────────────────────────────────────

    public function test_export_has_a_shift_column_just_before_the_lookup_column(): void
    {
        $this->create(['shift_id' => $this->makeShift('GEN')]);
        $export = new EmployeesExport([]);
        $headings = $export->headings();
        $row = $export->map($export->collection()->first());

        $position = array_search('Shift', $headings, true);

        $this->assertSame('Employee No (for lookup)', $headings[$position + 1]);
        $this->assertSame('GEN', $row[$position]);
        $this->assertCount(count($headings), $row);
        // The dropdown and its tests assume column AJ; moving it would break the lists.
        $this->assertSame(35, $position);
    }

    public function test_export_leaves_the_shift_blank_when_there_is_none(): void
    {
        $this->create();
        $export = new EmployeesExport([]);

        $row = $export->map($export->collection()->first());

        $this->assertNull($row[array_search('Shift', $export->headings(), true)]);
    }

    // ─── Shift deletion and display ──────────────────────────────────────────

    public function test_a_shift_with_employees_cannot_be_deleted(): void
    {
        $shift = $this->makeShift('GEN');
        $this->create(['shift_id' => $shift]);

        try {
            ShiftRepository::delete($shift);
            $this->fail('The shift was deleted.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Employees are assigned to this shift', $e->getMessage());
        }

        $this->assertDatabaseHas('shifts', ['id' => $shift]);
    }

    public function test_a_shift_without_employees_can_still_be_deleted(): void
    {
        $shift = $this->makeShift('GEN');

        ShiftRepository::delete($shift);

        $this->assertDatabaseMissing('shifts', ['id' => $shift]);
    }

    // ─── Filter and search ───────────────────────────────────────────────────

    /** Three employees: one on GEN, one on NGT, one on no shift. Returns [gen id, ngt id]. */
    private function threeEmployees(): array
    {
        $gen = $this->makeShift('GEN');
        $ngt = $this->makeShift('NGT');
        $this->create(['identification_no' => '199000000001', 'first_name' => 'Gen', 'shift_id' => $gen]);
        $this->create(['identification_no' => '199000000002', 'first_name' => 'Night', 'shift_id' => $ngt]);
        $this->create(['identification_no' => '199000000003', 'first_name' => 'None']);

        return [$gen, $ngt];
    }

    private function signedInHeaders(): array
    {
        DB::table('factory_user')->insertOrIgnore(['factory_id' => $this->factoryA, 'user_id' => $this->userId]);

        return [
            'Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($this->userId)),
            'X-Factory-Ids' => (string) $this->factoryA,
        ];
    }

    public function test_the_filter_endpoint_narrows_to_the_chosen_shifts(): void
    {
        [$gen, $ngt] = $this->threeEmployees();

        $this->postJson('/api/v1/employees/filter', ['shift_id' => [$ngt]], $this->signedInHeaders())
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.first_name', 'Night')
            ->assertJsonPath('data.0.shift.code', 'NGT');

        $this->postJson('/api/v1/employees/filter', ['shift_id' => [$gen, $ngt]], $this->signedInHeaders())
            ->assertJsonCount(2, 'data');
    }

    public function test_an_empty_shift_filter_shows_everyone(): void
    {
        $this->threeEmployees();

        $this->postJson('/api/v1/employees/filter', ['shift_id' => []], $this->signedInHeaders())
            ->assertJsonCount(3, 'data');
    }

    public function test_the_excel_export_applies_the_same_shift_filter(): void
    {
        [, $ngt] = $this->threeEmployees();

        $rows = (new EmployeesExport(['shift_id' => [$ngt]]))->collection();

        $this->assertSame(['Night'], $rows->pluck('first_name')->all());
    }

    public static function shiftSearches(): array
    {
        return [
            'by shift name' => [['name' => 'Shift NGT']],
            'by part of the shift name' => [['name' => 'NGT']],
            'by shift code' => [['code' => 'NGT']],
        ];
    }

    /** @dataProvider shiftSearches */
    public function test_search_finds_employees_by_their_shift(array $criteria): void
    {
        $this->threeEmployees();

        $this->postJson('/api/v1/novelSearch', [
            'Employee' => ['relations' => [['Shift' => $criteria], ['Team' => (object) []]], 'orderby' => 'id:desc'],
        ], $this->signedInHeaders())
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.first_name', 'Night')
            ->assertJsonPath('data.0.shift.code', 'NGT');
    }

    public function test_the_employee_detail_endpoint_returns_the_shift(): void
    {
        $this->insert('factory_user', ['factory_id' => $this->factoryA, 'user_id' => $this->userId]);
        $shift = $this->makeShift('GEN');
        $employee = $this->create(['shift_id' => $shift]);

        $this->getJson("/api/v1/employees/{$employee->id}", [
            'Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($this->userId)),
            'X-Factory-Ids' => (string) $this->factoryA,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.shift_id', $shift)
            ->assertJsonPath('data.shift.code', 'GEN');
    }
}

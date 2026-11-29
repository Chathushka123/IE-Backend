<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Covers the paginated novelSearch requests the Employees table sends when
 * searching by factory, department, designation or team.
 */
class EmployeeSearchTest extends TestCase
{
    use RefreshDatabase;

    private const PARENTS = ['ManagementHierarchy', 'Factory', 'Department', 'Designation', 'Team', 'ReportingManager', 'Country'];

    // Fixtures go through the query builder because the models' boot() hooks need Auth::user().

    private function insert(string $table, array $attributes): int
    {
        return DB::table($table)->insertGetId($attributes + [
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** One factory/department/designation/team chain with $count employees in it. */
    private function makeGroup(string $key, string $factory, string $department, string $designation, string $team, int $count): array
    {
        $factoryId = $this->insert('factories', ['name' => $factory, 'code' => 'F-'.$key, 'is_active' => true]);
        $departmentId = $this->insert('departments', ['name' => $department, 'code' => 'D-'.$key, 'is_active' => true]);
        $designationId = $this->insert('designations', ['name' => $designation, 'code' => 'G-'.$key, 'department_id' => $departmentId, 'is_active' => true]);
        $sectionId = $this->insert('sections', ['name' => 'Section '.$key, 'code' => 'S-'.$key, 'department_id' => $departmentId, 'is_active' => true]);
        $teamId = $this->insert('teams', [
            'name' => $team,
            'code' => 'T-'.$key,
            'factory_id' => $factoryId,
            'section_id' => $sectionId,
            'department_id' => $departmentId,
            'is_active' => true,
        ]);
        $hierarchyId = $this->insert('management_hierarchies', ['name' => 'Level '.$key, 'seq_no' => $factoryId, 'retirement_age' => 55]);

        $employeeIds = [];
        for ($i = 1; $i <= $count; $i++) {
            $employeeIds[] = $this->insert('employees', [
                'employee_no' => "EMP-$key-$i",
                'identification_no' => "NIC-$key-$i",
                'first_name' => 'Worker',
                'last_name' => "$key $i",
                'management_hierarchy_id' => $hierarchyId,
                'factory_id' => $factoryId,
                'department_id' => $departmentId,
                'designation_id' => $designationId,
                'team_id' => $teamId,
            ]);
        }

        return ['factory_id' => $factoryId, 'employee_ids' => $employeeIds];
    }

    private function makeTwoGroups(): array
    {
        return [
            $this->makeGroup('A', 'Colombo Plant', 'Production', 'Machine Operator', 'Alpha Line', 2),
            $this->makeGroup('B', 'Kandy Plant', 'Engineering', 'Technician', 'Bravo Line', 3),
        ];
    }

    private function authHeaders(array $factoryIds): array
    {
        $userId = $this->insert('users', [
            'name' => 'Employee Search Tester',
            'email' => 'employee-search-'.uniqid().'@example.com',
            'password' => bcrypt('Password1'),
            'is_active' => true,
            'common_user_state' => 0,
        ]);
        foreach ($factoryIds as $factoryId) {
            $this->insert('factory_user', ['factory_id' => $factoryId, 'user_id' => $userId]);
        }

        return [
            'Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($userId)),
            'X-Factory-Ids' => implode(',', $factoryIds),
        ];
    }

    private function search(array $headers, string $model, string $term, int $page = 1, int $perPage = 20)
    {
        $relations = array_map(fn ($name) => [$name => $name === $model ? ['name' => $term] : []], self::PARENTS);

        return $this->postJson('/api/v1/novelSearch', [
            'Employee' => ['relations' => $relations, 'orderby' => 'id:desc', 'page' => $page, 'per_page' => $perPage],
        ], $headers);
    }

    public static function parentCases(): array
    {
        return [
            'factory' => ['Factory', 'kandy'],
            'department' => ['Department', 'engineer'],
            'designation' => ['Designation', 'techni'],
            'team' => ['Team', 'bravo'],
        ];
    }

    /** @dataProvider parentCases */
    public function test_pages_through_the_employees_of_the_matching_parent(string $model, string $term)
    {
        [$first, $second] = $this->makeTwoGroups();
        $headers = $this->authHeaders([$first['factory_id'], $second['factory_id']]);

        $response = $this->search($headers, $model, $term, 2, 2);

        $response->assertStatus(200)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second['employee_ids'][0])
            ->assertJsonPath('data.0.factory.name', 'Kandy Plant')
            ->assertJsonPath('data.0.department.name', 'Engineering')
            ->assertJsonPath('data.0.designation.name', 'Technician')
            ->assertJsonPath('data.0.team.name', 'Bravo Line');
    }

    public function test_returns_an_empty_page_when_no_parent_matches()
    {
        [$first] = $this->makeTwoGroups();

        $this->search($this->authHeaders([$first['factory_id']]), 'Team', 'nowhere')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');
    }

    public function test_hides_employees_outside_the_callers_factories()
    {
        [$first] = $this->makeTwoGroups();

        $this->search($this->authHeaders([$first['factory_id']]), 'Factory', 'Plant')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2);
    }
}

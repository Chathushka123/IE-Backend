<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Covers the novelSearch request shapes the Teams table sends: by name, code,
 * factory, section and department.
 */
class TeamSearchTest extends TestCase
{
    use RefreshDatabase;

    // Fixtures go through the query builder because the models' boot() hooks need Auth::user().

    private function insert(string $table, array $attributes): int
    {
        return DB::table($table)->insertGetId($attributes + [
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeTeam(string $name, string $code, string $factory, string $section, string $department): int
    {
        $factoryId = $this->insert('factories', ['name' => $factory, 'code' => 'F-'.$code]);
        $departmentId = $this->insert('departments', ['name' => $department, 'code' => 'D-'.$code]);
        $sectionId = $this->insert('sections', ['name' => $section, 'code' => 'S-'.$code, 'department_id' => $departmentId]);

        return $this->insert('teams', [
            'name' => $name,
            'code' => $code,
            'factory_id' => $factoryId,
            'section_id' => $sectionId,
            'department_id' => $departmentId,
        ]);
    }

    private function authHeaders(array $teamIds): array
    {
        $userId = $this->insert('users', [
            'name' => 'Team Search Tester',
            'email' => 'team-search-'.uniqid().'@example.com',
            'password' => bcrypt('Password1'),
            'common_user_state' => 0,
        ]);
        $factoryIds = DB::table('teams')->whereIn('id', $teamIds)->pluck('factory_id')->all();
        foreach ($factoryIds as $factoryId) {
            DB::table('factory_user')->insert([
                'factory_id' => $factoryId,
                'user_id' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return [
            'Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($userId)),
            'X-Factory-Ids' => implode(',', $factoryIds),
        ];
    }

    private function search(array $headers, array $fieldFilter = [], array $relationFilter = [])
    {
        $relations = [];
        foreach (['Factory', 'Section', 'Department'] as $model) {
            $relations[] = [$model => $relationFilter[$model] ?? []];
        }

        return $this->postJson('/api/v1/novelSearch', [
            'Team' => $fieldFilter + ['relations' => $relations, 'orderby' => 'name:asc', 'limit' => 1000],
        ], $headers);
    }

    private function makeTwoTeams(): array
    {
        return [
            $this->makeTeam('Alpha Line', 'AL-01', 'Colombo Plant', 'Sewing', 'Production'),
            $this->makeTeam('Bravo Line', 'BR-02', 'Kandy Plant', 'Cutting', 'Engineering'),
        ];
    }

    public static function searchCases(): array
    {
        return [
            'name' => [['name' => 'brav'], []],
            'code' => [['code' => 'BR-'], []],
            'factory' => [[], ['Factory' => ['name' => 'kandy']]],
            'section' => [[], ['Section' => ['name' => 'cutt']]],
            'department' => [[], ['Department' => ['name' => 'engineer']]],
        ];
    }

    /** @dataProvider searchCases */
    public function test_returns_only_matching_teams_with_their_parents(array $fieldFilter, array $relationFilter)
    {
        $teamIds = $this->makeTwoTeams();

        $response = $this->search($this->authHeaders($teamIds), $fieldFilter, $relationFilter);

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $teamIds[1])
            ->assertJsonPath('data.0.factory.name', 'Kandy Plant')
            ->assertJsonPath('data.0.section.name', 'Cutting')
            ->assertJsonPath('data.0.department.name', 'Engineering');
    }

    public function test_returns_nothing_when_no_parent_matches()
    {
        $teamIds = $this->makeTwoTeams();

        $this->search($this->authHeaders($teamIds), [], ['Section' => ['name' => 'nowhere']])
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_hides_teams_outside_the_callers_factories()
    {
        [$allowed] = $this->makeTwoTeams();

        $this->search($this->authHeaders([$allowed]), ['name' => 'Line'])
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $allowed);
    }
}

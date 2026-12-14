<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Covers the paginated novelSearch requests the Product Silhouettes table sends:
 * by name, code, product family and product group.
 */
class ProductCategorySearchTest extends TestCase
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

    private function makeCategory(string $name, string $code, string $family, string $group): int
    {
        $groupId = $this->insert('product_groups', ['name' => $group, 'code' => 'G-'.$code]);
        $familyId = $this->insert('product_families', ['name' => $family, 'code' => 'F-'.$code]);
        DB::table('product_group_families')->insert(['product_group_id' => $groupId, 'product_family_id' => $familyId]);

        return $this->insert('product_categories', [
            'name' => $name, 'code' => $code, 'product_group_id' => $groupId, 'product_family_id' => $familyId,
        ]);
    }

    private function makeTwoCategories(): array
    {
        return [
            $this->makeCategory('Crew Neck', 'CN-01', 'Tops', 'Knitwear'),
            $this->makeCategory('Cargo Pant', 'CP-02', 'Bottoms', 'Wovens'),
        ];
    }

    private function authHeaders(): array
    {
        $userId = $this->insert('users', [
            'name' => 'Silhouette Search Tester',
            'email' => 'silhouette-search-'.uniqid().'@example.com',
            'password' => bcrypt('Password1'),
            'common_user_state' => 0,
        ]);

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($userId))];
    }

    private function search(array $fieldFilter = [], array $familyFilter = [], array $groupFilter = [])
    {
        return $this->postJson('/api/v1/novelSearch', [
            'ProductCategory' => $fieldFilter + [
                'relations' => [['ProductFamily' => $familyFilter], ['ProductGroup' => $groupFilter]],
                'orderby' => 'name:asc',
                'page' => 1,
                'per_page' => 20,
            ],
        ], $this->authHeaders());
    }

    public static function searchCases(): array
    {
        return [
            'name' => [['name' => 'cargo'], [], []],
            'code' => [['code' => 'CP-'], [], []],
            'product family' => [[], ['name' => 'bottom'], []],
            'product group' => [[], [], ['name' => 'woven']],
        ];
    }

    /** @dataProvider searchCases */
    public function test_returns_only_matching_categories_with_family_and_group(array $fieldFilter, array $familyFilter, array $groupFilter)
    {
        [, $cargo] = $this->makeTwoCategories();

        $this->search($fieldFilter, $familyFilter, $groupFilter)
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $cargo)
            ->assertJsonPath('data.0.productFamily.name', 'Bottoms')
            ->assertJsonPath('data.0.productGroup.name', 'Wovens');
    }

    public function test_returns_nothing_when_no_group_matches()
    {
        $this->makeTwoCategories();

        $this->search([], [], ['name' => 'nowhere'])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');
    }
}

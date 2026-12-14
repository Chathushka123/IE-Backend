<?php

namespace Tests\Feature;

use App\BaseSkill;
use App\Http\Repositories\BaseSkillRepository;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Unit\Repositories\RepositoryTestCase;

/** The generic endpoints behind the "Base Skill - Categories" tab. */
class BaseSkillCategoryApiTest extends RepositoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // actingAs() covers the models' audit hooks; the routes themselves need a real bearer token.
        $this->withHeader('Authorization', 'Bearer '.JWTAuth::fromUser($this->actingAsTestUser()));
    }

    public function testListsCategoriesAndSkillsWithTheirCategory()
    {
        $this->createSkill('Teamwork', 'TWK', 3);
        $spec = ['distinct' => false, 'select' => [], 'where' => [], 'wherein' => [], 'limit' => null, 'page' => 1];

        $this->postJson('/api/v1/searchByParameters', ['BaseSkillCategory' => $spec + ['relations' => [], 'orderby' => 'id:asc']])
            ->assertOk()
            ->assertJsonCount(4, '0.BaseSkillCategory');

        $this->postJson('/api/v1/searchByParameters', ['BaseSkill' => $spec + ['relations' => ['category'], 'orderby' => 'name:asc']])
            ->assertOk()
            ->assertJsonPath('0.BaseSkill.0.category.name', 'Attitude and behavioural traits');
    }

    public function testCreatesACategory()
    {
        $this->createCategory('Safety')->assertOk()->assertJsonPath('data.0.name', 'Safety');

        $this->assertDatabaseHas('base_skill_categories', ['name' => 'Safety']);
    }

    /** @dataProvider rejectedNames */
    public function testRejectsAnInvalidCategoryName(string $name)
    {
        $this->createCategory($name)->assertStatus(400);

        $this->assertDatabaseCount('base_skill_categories', 4);
    }

    public static function rejectedNames(): array
    {
        return [
            'blank' => [''],
            'duplicate' => ['Technical competency'],
            'reserved' => ['Uncategorised'],
            'too long' => [str_repeat('a', 256)],
        ];
    }

    private function createCategory(string $name)
    {
        return $this->postJson('/api/v1/masterDetails', ['BaseSkillCategory' => ['CRE' => [['name' => $name]]]]);
    }

    public function testMovesSeveralSkillsInOneRequest()
    {
        $first = $this->createSkill('Teamwork', 'TWK', 1);
        $second = $this->createSkill('Punctuality', 'PNC', 1);

        $this->moveToCategory([$first, $second], 3)->assertOk();

        $this->assertSame(2, BaseSkill::where('base_skill_category_id', 3)->count());
    }

    public function testMovesNothingWhenOneSkillWasChangedBySomeoneElse()
    {
        $first = $this->createSkill('Teamwork', 'TWK', 1);
        $stale = $this->createSkill('Punctuality', 'PNC', 1);
        $stale->updated_at = $stale->updated_at->subMinute();

        $this->moveToCategory([$first, $stale], 3)->assertStatus(400);

        $this->assertSame(0, BaseSkill::where('base_skill_category_id', 3)->count());
    }

    private function createSkill(string $name, string $code, int $categoryId): BaseSkill
    {
        return BaseSkillRepository::createRec(['name' => $name, 'code' => $code, 'base_skill_category_id' => $categoryId]);
    }

    private function moveToCategory(array $skills, int $categoryId)
    {
        return $this->postJson('/api/v1/masterDetails', ['BaseSkill' => ['UPD' => array_map(
            fn (BaseSkill $skill) => [(string) $skill->id => [
                'base_skill_category_id' => $categoryId,
                'updated_at' => $skill->updated_at->toJSON(),
            ]],
            $skills
        )]]);
    }
}

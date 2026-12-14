<?php

namespace Tests\Feature;

use App\BaseOperation;
use App\BaseOperationCategory;
use App\BaseOperationSkill;
use App\BaseSkill;
use App\Http\Repositories\BaseSkillRepository;
use App\Http\Repositories\OperationRepository;
use App\MachineCategory;
use App\MachineType;
use App\Operation;
use App\OperationGrade;
use App\OperationSkill;
use App\ProductCategory;
use App\ProductGroup;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\ProductFamilies;
use Tests\Unit\Repositories\RepositoryTestCase;

/** Default skills on a base operation, and how operations pick them up. */
class BaseOperationSkillTest extends RepositoryTestCase
{
    private BaseOperation $baseOperation;

    protected function setUp(): void
    {
        parent::setUp();
        // actingAs() covers the models' audit hooks; the routes themselves need a real bearer token.
        $this->withHeader('Authorization', 'Bearer '.JWTAuth::fromUser($this->actingAsTestUser()));

        $categoryId = BaseOperationCategory::create(['name' => 'Sewing'])->id;
        $this->baseOperation = BaseOperation::create(['name' => 'Stitch Sleeve', 'code' => 'BO1', 'base_operation_category_id' => $categoryId]);
    }

    public function testAddsSeveralSkillsToABaseOperationAndReadsThemBack()
    {
        $this->addDefaults([$this->createSkill('SK1'), $this->createSkill('SK2')])->assertOk();

        $this->postJson('/api/v1/searchByParameters', ['BaseOperationSkill' => [
            'distinct' => false, 'select' => [], 'wherein' => [], 'limit' => null, 'page' => 1, 'orderby' => 'id:asc',
            'where' => [['field-name' => 'base_operation_id', 'operator' => '=', 'value' => $this->baseOperation->id]],
            'relations' => ['baseSkill.category'],
        ]])
            ->assertOk()
            ->assertJsonCount(2, '0.BaseOperationSkill')
            ->assertJsonPath('0.BaseOperationSkill.0.base_skill.code', 'SK1')
            ->assertJsonPath('0.BaseOperationSkill.0.base_skill.category.name', 'Technical competency');
    }

    public function testRejectsTheSameSkillTwiceAndAddsNothing()
    {
        $skill = $this->createSkill('SK1');

        $this->addDefaults([$skill, $skill])->assertStatus(400);

        $this->assertSame(0, BaseOperationSkill::count());
    }

    public function testRemovesASkillFromABaseOperation()
    {
        $this->addDefaults([$this->createSkill('SK1')]);
        $mapping = BaseOperationSkill::first();

        $this->postJson('/api/v1/masterDetails', ['BaseOperationSkill' => ['UPD' => [[
            (string) $mapping->id => ['is_active' => false, 'updated_at' => $mapping->updated_at->toJSON()],
        ]]]])->assertOk();

        $this->assertDatabaseHas('base_operation_skill', ['id' => $mapping->id, 'is_active' => false]);
    }

    public function testANewOperationStartsWithTheActiveDefaultSkills()
    {
        $kept = $this->createSkill('SK1');
        $removedMapping = $this->createSkill('SK2');
        $inactiveSkill = $this->createSkill('SK3');
        $this->addDefaults([$kept, $removedMapping, $inactiveSkill]);
        BaseOperationSkill::where('base_skill_id', $removedMapping->id)->first()->update(['is_active' => false]);
        $inactiveSkill->update(['is_active' => false]);

        $operation = $this->createOperation();

        $this->assertSame([$kept->id], $this->skillIdsOf($operation));
    }

    public function testChangingTheDefaultsLeavesExistingOperationsAlone()
    {
        $operation = $this->createOperation();

        $this->addDefaults([$this->createSkill('SK1')]);

        $this->assertSame([], $this->skillIdsOf($operation));
    }

    public function testCopiesOnlyTheMissingSkillsToAnExistingOperation()
    {
        $removed = $this->createSkill('SK1');
        $missing = $this->createSkill('SK2');
        $this->addDefaults([$removed]);
        $operation = $this->createOperation();
        OperationSkill::first()->update(['is_active' => false]);
        $this->addDefaults([$missing]);

        $this->postJson("/api/v1/operationSkills/copyFromBaseOperation/{$operation->id}")
            ->assertOk()
            ->assertJsonPath('data.added', 1);

        $this->assertSame([$removed->id, $missing->id], $this->skillIdsOf($operation));
        $this->assertDatabaseHas('operation_skill', ['base_skill_id' => $removed->id, 'is_active' => false]);
    }

    public function testCopyingToAnUnknownOperationFails()
    {
        $this->postJson('/api/v1/operationSkills/copyFromBaseOperation/999')->assertStatus(400);
    }

    public function testDeletingABaseOperationRemovesItsDefaults()
    {
        $this->addDefaults([$this->createSkill('SK1')]);

        $this->baseOperation->delete();

        $this->assertSame(0, BaseOperationSkill::count());
    }

    private function createSkill(string $code): BaseSkill
    {
        return BaseSkillRepository::createRec(['name' => 'Skill '.$code, 'code' => $code, 'base_skill_category_id' => 4]);
    }

    private function addDefaults(array $skills)
    {
        return $this->postJson('/api/v1/masterDetails', ['BaseOperationSkill' => ['CRE' => array_map(
            fn (BaseSkill $skill) => ['base_operation_id' => $this->baseOperation->id, 'base_skill_id' => $skill->id, 'is_active' => true],
            $skills
        )]]);
    }

    private function createOperation(): Operation
    {
        $groupId = ProductGroup::create(['name' => 'Knits', 'code' => 'KN'])->id;
        $machineCategoryId = MachineCategory::create(['name' => 'Sewing Machines'])->id;

        return OperationRepository::createRec([
            'code' => 'OP1',
            'base_operation_id' => $this->baseOperation->id,
            'product_category_id' => ProductCategory::create(['name' => 'T-Shirts', 'code' => 'TS', ...ProductFamilies::placement($groupId)])->id,
            'machine_type_id' => MachineType::create(['name' => 'Single Needle', 'code' => 'SN', 'machine_category_id' => $machineCategoryId])->id,
            'grade_id' => OperationGrade::create(['name' => 'Grade A', 'code' => 'GA'])->id,
        ]);
    }

    private function skillIdsOf(Operation $operation): array
    {
        return OperationSkill::where('operation_id', $operation->id)->orderBy('base_skill_id')->pluck('base_skill_id')->all();
    }
}

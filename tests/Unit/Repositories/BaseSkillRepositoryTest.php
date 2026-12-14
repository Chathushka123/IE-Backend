<?php

namespace Tests\Unit\Repositories;

use App\BaseSkill;
use App\BaseSkillCategory;
use App\Exceptions\GeneralException;
use App\Http\Repositories\BaseSkillRepository;

class BaseSkillRepositoryTest extends RepositoryTestCase
{
    public function testCreatesWithAUniqueCode()
    {
        $this->actingAsTestUser();

        $model = BaseSkillRepository::createRec(['name' => 'Teamwork', 'code' => 'TWK', 'base_skill_category_id' => 1]);

        $this->assertDatabaseHas('base_skills', ['id' => $model->id, 'code' => 'TWK', 'base_skill_category_id' => 1]);
    }

    public function testRejectsAMissingCode()
    {
        $this->actingAsTestUser();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        BaseSkillRepository::createRec(['name' => 'Teamwork', 'base_skill_category_id' => 1]);
    }

    public function testRejectsADuplicateCodeOnCreate()
    {
        $this->actingAsTestUser();

        BaseSkillRepository::createRec(['name' => 'Teamwork', 'code' => 'TWK', 'base_skill_category_id' => 1]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        BaseSkillRepository::createRec(['name' => 'Communication', 'code' => 'TWK', 'base_skill_category_id' => 1]);
    }

    public function testRejectsAnUpdateThatDuplicatesAnotherRecordsCode()
    {
        $this->actingAsTestUser();

        $model = BaseSkillRepository::createRec(['name' => 'Teamwork', 'code' => 'TWK', 'base_skill_category_id' => 1]);
        BaseSkillRepository::createRec(['name' => 'Communication', 'code' => 'COM', 'base_skill_category_id' => 1]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        BaseSkillRepository::updateRec($model->id, [
            'name' => 'Teamwork',
            'code' => 'COM',
            'updated_at' => $model->updated_at,
        ]);
    }

    public function testSeedsTheFourCategories()
    {
        $this->assertSame([
            'Physical and motor skills',
            'Cognitive and practical aptitudes',
            'Attitude and behavioural traits',
            'Technical competency',
        ], BaseSkillCategory::orderBy('id')->pluck('name')->all());
    }

    public function testRequiresACategoryOnCreate()
    {
        $this->actingAsTestUser();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/category/i');

        BaseSkillRepository::createRec(['name' => 'Teamwork', 'code' => 'TWK']);
    }

    public function testRejectsAnUnknownCategory()
    {
        $this->actingAsTestUser();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/category/i');

        BaseSkillRepository::createRec(['name' => 'Teamwork', 'code' => 'TWK', 'base_skill_category_id' => 999]);
    }

    public function testMovesASkillToAnotherCategory()
    {
        $this->actingAsTestUser();
        $model = $this->createSkill();

        BaseSkillRepository::updateRec($model->id, ['base_skill_category_id' => 3, 'updated_at' => $model->updated_at]);

        $this->assertDatabaseHas('base_skills', ['id' => $model->id, 'base_skill_category_id' => 3]);
    }

    public function testRemovesASkillFromItsCategory()
    {
        $this->actingAsTestUser();
        $model = $this->createSkill();

        BaseSkillRepository::updateRec($model->id, ['base_skill_category_id' => null, 'updated_at' => $model->updated_at]);

        $this->assertDatabaseHas('base_skills', ['id' => $model->id, 'base_skill_category_id' => null]);
    }

    public function testKeepsTheCategoryWhenAnUpdateOmitsIt()
    {
        $this->actingAsTestUser();
        $model = $this->createSkill();

        BaseSkillRepository::updateRec($model->id, ['name' => 'Team Work', 'updated_at' => $model->updated_at]);

        $this->assertDatabaseHas('base_skills', ['id' => $model->id, 'name' => 'Team Work', 'base_skill_category_id' => 1]);
    }

    private function createSkill(): BaseSkill
    {
        return BaseSkillRepository::createRec(['name' => 'Teamwork', 'code' => 'TWK', 'base_skill_category_id' => 1]);
    }
}

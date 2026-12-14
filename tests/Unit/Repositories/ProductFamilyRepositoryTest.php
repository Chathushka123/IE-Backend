<?php

namespace Tests\Unit\Repositories;

use App\Exceptions\ConcurrencyCheckFailedException;
use App\Exceptions\GeneralException;
use App\Http\Repositories\ProductFamilyRepository;
use App\ProductCategory;
use App\ProductFamily;
use App\ProductGroup;

class ProductFamilyRepositoryTest extends RepositoryTestCase
{
    private function makeProductGroup(string $name = 'Tops', string $code = 'TOP'): int
    {
        return ProductGroup::create(['name' => $name, 'code' => $code])->id;
    }

    public function testCreatesUnderAGroup()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();

        $model = ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);

        $this->assertDatabaseHas('product_families', ['id' => $model->id, 'code' => 'KT']);
        $this->assertDatabaseHas('product_group_families', ['product_family_id' => $model->id, 'product_group_id' => $groupId]);
    }

    public function testRejectsAMissingCode()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'product_group_ids' => [$groupId]]);
    }

    public function testRejectsAMissingGroup()
    {
        $this->actingAsTestUser();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/product group/i');

        ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT']);
    }

    public function testRejectsAGroupThatDoesNotExist()
    {
        $this->actingAsTestUser();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/product group/i');

        ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [999999]]);
    }

    public function testRejectsADuplicateCodeOnCreate()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();
        ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        ProductFamilyRepository::createRec(['name' => 'Woven Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);
    }

    public function testRejectsADuplicateNameOnCreate()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();
        ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/name/i');

        ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT2', 'product_group_ids' => [$groupId]]);
    }

    public function testRejectsAnUpdateThatDuplicatesAnotherRecordsCode()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();
        $model = ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);
        ProductFamilyRepository::createRec(['name' => 'Woven Tops', 'code' => 'WT', 'product_group_ids' => [$groupId]]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        ProductFamilyRepository::updateRec($model->id, [
            'name' => 'Knit Tops',
            'code' => 'WT',
            'product_group_ids' => [$groupId],
            'updated_at' => $model->updated_at,
        ]);
    }

    public function testRejectsAnUpdateThatDuplicatesAnotherRecordsName()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();
        $model = ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);
        ProductFamilyRepository::createRec(['name' => 'Woven Tops', 'code' => 'WT', 'product_group_ids' => [$groupId]]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/name/i');

        ProductFamilyRepository::updateRec($model->id, [
            'name' => 'Woven Tops',
            'code' => 'KT',
            'product_group_ids' => [$groupId],
            'updated_at' => $model->updated_at,
        ]);
    }

    public function testAFamilyCanBeInSeveralGroups()
    {
        $this->actingAsTestUser();
        $tops = $this->makeProductGroup();
        $bottoms = $this->makeProductGroup('Bottoms', 'BOT');

        $model = ProductFamilyRepository::createRec(['name' => 'Basics', 'code' => 'BSC', 'product_group_ids' => [$tops, $bottoms]]);

        $this->assertEqualsCanonicalizing([$tops, $bottoms], $model->productGroups()->pluck('product_groups.id')->all());
    }

    public function testUpdateReplacesTheGroups()
    {
        $this->actingAsTestUser();
        $tops = $this->makeProductGroup();
        $bottoms = $this->makeProductGroup('Bottoms', 'BOT');
        $model = $this->makeFamily([$tops]);

        ProductFamilyRepository::updateRec($model->id, [
            'name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$bottoms], 'updated_at' => $model->updated_at,
        ]);

        $this->assertSame([$bottoms], $model->productGroups()->pluck('product_groups.id')->all());
    }

    public function testUpdateWithoutGroupsLeavesThemAsTheyAre()
    {
        $this->actingAsTestUser();
        $model = $this->makeFamily([$this->makeProductGroup()]);

        ProductFamilyRepository::updateRec($model->id, ['name' => 'Renamed', 'code' => 'KT', 'updated_at' => $model->updated_at]);

        $this->assertSame(1, $model->productGroups()->count());
    }

    public function testRejectsRemovingEveryGroup()
    {
        $this->actingAsTestUser();
        $model = $this->makeFamily([$this->makeProductGroup()]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessage('Select at least one product group.');

        ProductFamilyRepository::updateRec($model->id, [
            'name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [], 'updated_at' => $model->updated_at,
        ]);
    }

    public function testRejectsRemovingAGroupThatHasCategoriesUnderTheFamily()
    {
        $this->actingAsTestUser();
        $tops = $this->makeProductGroup();
        $bottoms = $this->makeProductGroup('Bottoms', 'BOT');
        $model = $this->makeFamily([$tops, $bottoms]);
        ProductCategory::create(['name' => 'Tees', 'code' => 'TEE', 'product_group_id' => $tops, 'product_family_id' => $model->id]);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessage('This family still has silhouettes under Tops.');

        ProductFamilyRepository::updateRec($model->id, [
            'name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$bottoms], 'updated_at' => $model->updated_at,
        ]);
    }

    private function makeFamily(array $groupIds): ProductFamily
    {
        return ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => $groupIds])->fresh();
    }

    public function testRejectsAnUpdateOfAStaleRecord()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();
        $model = ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);

        $this->expectException(ConcurrencyCheckFailedException::class);

        ProductFamilyRepository::updateRec($model->id, [
            'name' => 'Knit Tops',
            'code' => 'KT',
            'product_group_ids' => [$groupId],
            'updated_at' => $model->updated_at->copy()->subDay()->toDateTimeString(),
        ]);
    }

    public function testDeletesRecords()
    {
        $this->actingAsTestUser();
        $groupId = $this->makeProductGroup();
        $model = ProductFamilyRepository::createRec(['name' => 'Knit Tops', 'code' => 'KT', 'product_group_ids' => [$groupId]]);

        ProductFamilyRepository::deleteRecs([$model->id]);

        $this->assertNull(ProductFamily::find($model->id));
    }
}

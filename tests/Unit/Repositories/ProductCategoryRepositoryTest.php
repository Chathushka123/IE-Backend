<?php

namespace Tests\Unit\Repositories;

use App\Exceptions\GeneralException;
use App\Http\Repositories\ProductCategoryRepository;
use App\ProductFamily;
use App\ProductGroup;

class ProductCategoryRepositoryTest extends RepositoryTestCase
{
    /** @return array{product_group_id: int, product_family_id: int} a family and the group it is in */
    private function makePlacement(): array
    {
        $groupId = ProductGroup::create(['name' => 'Knits', 'code' => 'KNT'])->id;
        $family = ProductFamily::create(['name' => 'Tees', 'code' => 'TEE']);
        $family->productGroups()->attach($groupId);

        return ['product_group_id' => $groupId, 'product_family_id' => $family->id];
    }

    public function testCreatesWithAUniqueCode()
    {
        $this->actingAsTestUser();
        $placement = $this->makePlacement();

        $model = ProductCategoryRepository::createRec([
            'name' => 'T-Shirts',
            'code' => 'TSH',
        ] + $placement + [
        ]);

        $this->assertDatabaseHas('product_categories', ['id' => $model->id, 'code' => 'TSH']);
    }

    public function testRejectsAMissingCode()
    {
        $this->actingAsTestUser();
        $placement = $this->makePlacement();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        ProductCategoryRepository::createRec([
            'name' => 'T-Shirts',
        ] + $placement + [
        ]);
    }

    public function testRejectsADuplicateCodeOnCreate()
    {
        $this->actingAsTestUser();
        $placement = $this->makePlacement();

        ProductCategoryRepository::createRec(['name' => 'T-Shirts', 'code' => 'TSH'] + $placement);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        ProductCategoryRepository::createRec(['name' => 'Polos', 'code' => 'TSH'] + $placement);
    }

    public function testRejectsAnUpdateThatDuplicatesAnotherRecordsCode()
    {
        $this->actingAsTestUser();
        $placement = $this->makePlacement();

        $model = ProductCategoryRepository::createRec(['name' => 'T-Shirts', 'code' => 'TSH'] + $placement);
        ProductCategoryRepository::createRec(['name' => 'Polos', 'code' => 'PLO'] + $placement);

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/code/i');

        ProductCategoryRepository::updateRec($model->id, [
            'name' => 'T-Shirts',
            'code' => 'PLO',
        ] + $placement + [
            'updated_at' => $model->updated_at,
        ]);
    }

    public function testRejectsAMissingFamily()
    {
        $this->actingAsTestUser();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/product family/i');

        ProductCategoryRepository::createRec(['name' => 'T-Shirts', 'code' => 'TSH']);
    }

    public function testRejectsAFamilyThatDoesNotExist()
    {
        $this->actingAsTestUser();

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessageMatches('/product family/i');

        ProductCategoryRepository::createRec(['name' => 'T-Shirts', 'code' => 'TSH', 'product_family_id' => 999999]);
    }

    public function testTheCategoryRecordsItsGroup()
    {
        $this->actingAsTestUser();
        $placement = $this->makePlacement();

        $model = ProductCategoryRepository::createRec(['name' => 'T-Shirts', 'code' => 'TSH'] + $placement);

        $this->assertSame('Knits', $model->fresh()->productGroup->name);
    }

    public function testRejectsAGroupTheFamilyIsNotIn()
    {
        $this->actingAsTestUser();
        $placement = $this->makePlacement();
        $other = ProductGroup::create(['name' => 'Wovens', 'code' => 'WVN'])->id;

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessage('This product family is not in the selected product group.');

        ProductCategoryRepository::createRec(['name' => 'T-Shirts', 'code' => 'TSH', 'product_group_id' => $other] + $placement);
    }
}

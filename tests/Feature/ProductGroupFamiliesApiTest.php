<?php

namespace Tests\Feature;

use App\ProductFamily;
use App\ProductGroup;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Unit\Repositories\RepositoryTestCase;

/** Adding product families to a group while saving the group, as the Product Group form does. */
class ProductGroupFamiliesApiTest extends RepositoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // actingAs() covers the models' audit hooks; the routes themselves need a real bearer token.
        $this->withHeader('Authorization', 'Bearer '.JWTAuth::fromUser($this->actingAsTestUser()));
    }

    public function testCreatesAGroupAndAddsFamiliesToIt()
    {
        $family = $this->createFamily('Polos', 'PLO');

        $this->postJson('/api/v1/masterDetails', ['ProductGroup' => ['CRE' => [
            ['name' => 'Knits', 'code' => 'KNT', 'is_active' => true, 'add_product_family_ids' => [$family->id]],
        ]]])->assertOk();

        // The family keeps the group it was already in.
        $this->assertSame(2, $family->productGroups()->count());
    }

    public function testAddsFamiliesWhenAGroupIsEdited()
    {
        $group = ProductGroup::create(['name' => 'Knits', 'code' => 'KNT']);
        $first = $this->createFamily('Polos', 'PLO');
        $second = $this->createFamily('Chinos', 'CHN');

        $this->updateGroup($group, [$first->id, $second->id])->assertOk();

        $this->assertSame(2, $group->productFamilies()->count());
    }

    public function testSavesNothingWhenAFamilyDoesNotExist()
    {
        $group = ProductGroup::create(['name' => 'Knits', 'code' => 'KNT']);
        $family = $this->createFamily('Polos', 'PLO');

        $this->updateGroup($group, [$family->id, 999999], 'Renamed')->assertStatus(400);

        $this->assertSame(0, $group->productFamilies()->count());
        $this->assertSame('Knits', $group->fresh()->name);
    }

    public function testCreatesAFamilyInSeveralGroupsAndListsThem()
    {
        $knits = ProductGroup::create(['name' => 'Knits', 'code' => 'KNT'])->id;
        $wovens = ProductGroup::create(['name' => 'Wovens', 'code' => 'WVN'])->id;

        $this->postJson('/api/v1/masterDetails', ['ProductFamily' => ['CRE' => [
            ['name' => 'Basics', 'code' => 'BSC', 'is_active' => true, 'product_group_ids' => [$knits, $wovens]],
        ]]])->assertOk();

        $this->postJson('/api/v1/searchByParameters', ['ProductFamily' => [
            'distinct' => false, 'select' => [], 'where' => [], 'wherein' => [], 'limit' => null,
            'relations' => ['productGroups'], 'orderby' => 'name:asc',
        ]])->assertOk()->assertJsonCount(2, '0.ProductFamily.0.product_groups');
    }

    private function createFamily(string $name, string $code): ProductFamily
    {
        $group = ProductGroup::create(['name' => "Old {$name}", 'code' => "O{$code}"]);
        $family = ProductFamily::create(['name' => $name, 'code' => $code]);
        $family->productGroups()->attach($group->id);

        return $family->fresh();
    }

    private function updateGroup(ProductGroup $group, array $familyIds, string $name = 'Knits')
    {
        $group = $group->fresh();

        return $this->postJson('/api/v1/masterDetails', ['ProductGroup' => ['UPD' => [[
            (string) $group->id => [
                'name' => $name, 'code' => $group->code, 'updated_at' => $group->updated_at->toJSON(), 'add_product_family_ids' => $familyIds,
            ],
        ]]]]);
    }
}

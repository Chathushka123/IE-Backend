<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Test fixture helper: a product category needs a (group, family) pair, so tests that only care
 * about the category create a throwaway family under their group here.
 */
class ProductFamilies
{
    /** @return array{product_group_id: int, product_family_id: int} spread into a product category row */
    public static function placement(int $productGroupId): array
    {
        $unique = strtoupper(substr(md5(uniqid('', true)), 0, 10));

        $familyId = DB::table('product_families')->insertGetId([
            'name' => 'Family '.$unique,
            'code' => 'PF'.$unique,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_group_families')->insert(['product_group_id' => $productGroupId, 'product_family_id' => $familyId]);

        return ['product_group_id' => $productGroupId, 'product_family_id' => $familyId];
    }
}

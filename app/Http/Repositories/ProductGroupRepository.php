<?php

namespace App\Http\Repositories;

use App\ProductGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Exception;

use App\Http\Validators\ProductGroupCreateValidator;
use App\Http\Validators\ProductGroupUpdateValidator;

class ProductGroupRepository
{
  public static function createRec(array $rec)
  {
    $validator = Validator::make(
      $rec,
      ProductGroupCreateValidator::getCreateRules()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      $model = DB::transaction(function () use ($rec) {
        $model = ProductGroup::create($rec);
        self::addFamilies($model, $rec['add_product_family_ids'] ?? []);
        return $model;
      });
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  public static function updateRec($model_id, array $rec)
  {
    $model = ProductGroup::findOrFail($model_id);

    if (!$model->updated_at->eq(\Carbon\Carbon::parse($rec['updated_at']))) {
      $entity = (new \ReflectionClass($model))->getShortName();
      throw new \App\Exceptions\ConcurrencyCheckFailedException($entity);
    }
    Utilities::hydrate($model, $rec);
    $validator = Validator::make(
      $rec,
      ProductGroupUpdateValidator::getUpdateRules($model_id)
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      DB::transaction(function () use ($model, $rec) {
        $model->update($rec);
        self::addFamilies($model, $rec['add_product_family_ids'] ?? []);
      });
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  /** Additive only: a family keeps its other groups, and is removed from one on the family's own form. */
  private static function addFamilies(ProductGroup $group, array $familyIds): void
  {
    if (!$familyIds) {
      return;
    }
    $attached = $group->productFamilies()->syncWithoutDetaching($familyIds)['attached'];
    // So a family form opened before this cannot save over the new link.
    $group->productFamilies()->whereIn('product_families.id', $attached)->get()->each->touch();
  }

  public static function createMultipleRecs($master_id, array $recs)
  {
    $ret = [];
    foreach ($recs as $rec) {
      $parent_key = array_search("!PARENT_KEY!", $rec);
      if ($parent_key) {
        $rec[$parent_key] = $master_id;
      }
      $ret[] = self::createRec($rec);
    }

    return $ret;
  }

  public static function updateMultipleRecs($master_id, array $recs)
  {
    $ret = [];
    foreach ($recs as $index => $body) {
      foreach ($body as $child_id => $rec) {
        $parent_key = array_search("!PARENT_KEY!", $rec);
        if ($parent_key) {
          $rec[$parent_key] = $master_id;
        }
        $ret[] = self::updateRec($child_id, $rec);
      }
    }

    return $ret;
  }

  public static function deleteRecs(array $recs)
  {
    ProductGroup::destroy($recs);
  }
}

<?php

namespace App\Http\Repositories;

use App\ProductCategory;
use App\ProductFamily;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Exception;

use App\Http\Validators\ProductFamilyCommonValidator;
use App\Http\Validators\ProductFamilyCreateValidator;
use App\Http\Validators\ProductFamilyUpdateValidator;

class ProductFamilyRepository
{
  public static function createRec(array $rec)
  {
    $validator = Validator::make(
      $rec,
      ProductFamilyCreateValidator::getCreateRules(),
      ProductFamilyCommonValidator::getMessages()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      $model = DB::transaction(function () use ($rec) {
        $model = ProductFamily::create($rec);
        $model->productGroups()->sync($rec['product_group_ids']);
        return $model;
      });
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  public static function updateRec($model_id, array $rec)
  {
    $model = ProductFamily::findOrFail($model_id);

    if (!$model->updated_at->eq(\Carbon\Carbon::parse($rec['updated_at']))) {
      $entity = (new \ReflectionClass($model))->getShortName();
      throw new \App\Exceptions\ConcurrencyCheckFailedException($entity);
    }
    Utilities::hydrate($model, $rec);
    $validator = Validator::make(
      $rec,
      ProductFamilyUpdateValidator::getUpdateRules($model_id),
      ProductFamilyCommonValidator::getMessages()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    if (array_key_exists('product_group_ids', $rec)) {
      self::assertGroupsCanBeRemoved($model, $rec['product_group_ids']);
    }
    try {
      DB::transaction(function () use ($model, $rec) {
        $model->update($rec);
        if (array_key_exists('product_group_ids', $rec)) {
          $changes = $model->productGroups()->sync($rec['product_group_ids']);
          // Links live in another table: bump updated_at so another open editor is seen as stale.
          if ($changes['attached'] || $changes['detached']) {
            $model->touch();
          }
        }
      });
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  /** A group cannot be removed while the family still has categories filed under it. */
  private static function assertGroupsCanBeRemoved(ProductFamily $family, array $keptGroupIds): void
  {
    $inUse = ProductCategory::with('productGroup')
      ->where('product_family_id', $family->id)
      ->whereNotIn('product_group_id', $keptGroupIds)
      ->get()
      ->pluck('productGroup.name')
      ->unique();

    if ($inUse->isNotEmpty()) {
      throw new \App\Exceptions\GeneralException(
        "This family still has silhouettes under {$inUse->implode(', ')}. Move them before removing the group."
      );
    }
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
    ProductFamily::destroy($recs);
  }
}

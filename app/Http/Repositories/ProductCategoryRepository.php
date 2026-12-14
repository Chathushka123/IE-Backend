<?php

namespace App\Http\Repositories;

use App\ProductCategory;
use Illuminate\Support\Facades\Validator;
use Exception;

use App\Http\Validators\ProductCategoryCommonValidator;
use App\Http\Validators\ProductCategoryCreateValidator;
use App\Http\Validators\ProductCategoryUpdateValidator;

class ProductCategoryRepository
{
  public static function createRec(array $rec)
  {
    $validator = Validator::make(
      $rec,
      ProductCategoryCreateValidator::getCreateRules($rec['product_family_id'] ?? null),
      ProductCategoryCommonValidator::getMessages()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      $model = ProductCategory::create($rec);
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  public static function updateRec($model_id, array $rec)
  {
    $model = ProductCategory::findOrFail($model_id);

    if (!$model->updated_at->eq(\Carbon\Carbon::parse($rec['updated_at']))) {
      $entity = (new \ReflectionClass($model))->getShortName();
      throw new \App\Exceptions\ConcurrencyCheckFailedException($entity);
    }
    Utilities::hydrate($model, $rec);
    $validator = Validator::make(
      $rec,
      ProductCategoryUpdateValidator::getUpdateRules($model_id, $rec['product_family_id'] ?? null),
      ProductCategoryCommonValidator::getMessages()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      $model->update($rec);
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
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
    ProductCategory::destroy($recs);
  }
}

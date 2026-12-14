<?php

namespace App\Http\Repositories;

use App\BaseOperationSkill;
use App\Operation;
use App\OperationSkill;
use Illuminate\Support\Facades\Validator;
use Exception;

use App\Http\Validators\OperationSkillCreateValidator;
use App\Http\Validators\OperationSkillUpdateValidator;

class OperationSkillRepository
{
  public static function createRec(array $rec)
  {
    $validator = Validator::make(
      $rec,
      OperationSkillCreateValidator::getCreateRules($rec)
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      $model = OperationSkill::create($rec);
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  /**
   * Gives an operation the default skills of its base operation, skipping inactive ones.
   * A skill the operation already has a row for is left alone, so one that was removed stays removed.
   * Call inside a transaction.
   *
   * @return int number of skills added
   */
  public static function copyFromBaseOperation(Operation $operation): int
  {
    $skillIds = BaseOperationSkill::where('base_operation_id', $operation->base_operation_id)
      ->where('is_active', true)
      ->whereHas('baseSkill', fn ($query) => $query->where('is_active', true))
      ->whereNotIn('base_skill_id', OperationSkill::where('operation_id', $operation->id)->select('base_skill_id'))
      ->pluck('base_skill_id');

    foreach ($skillIds as $skillId) {
      OperationSkill::create(['operation_id' => $operation->id, 'base_skill_id' => $skillId, 'is_active' => true]);
    }

    return $skillIds->count();
  }

  public static function updateRec($model_id, array $rec)
  {
    $model = OperationSkill::findOrFail($model_id);

    if (!$model->updated_at->eq(\Carbon\Carbon::parse($rec['updated_at']))) {
      $entity = (new \ReflectionClass($model))->getShortName();
      throw new \App\Exceptions\ConcurrencyCheckFailedException($entity);
    }
    Utilities::hydrate($model, $rec);
    $validator = Validator::make(
      $rec,
      OperationSkillUpdateValidator::getUpdateRules($model_id, $rec)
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
    OperationSkill::destroy($recs);
  }
}

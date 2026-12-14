<?php

namespace App\Http\Repositories;

use App\Team;
use Illuminate\Support\Facades\Validator;
use Exception;

use App\Http\Validators\TeamCreateValidator;
use App\Http\Validators\TeamUpdateValidator;

class TeamRepository
{
  /** Say which rule was broken: uniqueness is per factory, which "already been taken" doesn't tell you. */
  private const MESSAGES = [
    'name.unique' => 'This factory already has a team with this name.',
    'code.unique' => 'This factory already has a team with this code.',
  ];

  public static function createRec(array $rec)
  {
    $validator = Validator::make(
      $rec,
      TeamCreateValidator::getCreateRules($rec),
      self::MESSAGES
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    Utilities::assertFactoryIdAllowed($rec['factory_id']);
    try {
      $model = Team::create($rec);
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  public static function updateRec($model_id, array $rec)
  {
    $model = Team::findOrFail($model_id);

    if (!$model->updated_at->eq(\Carbon\Carbon::parse($rec['updated_at']))) {
      $entity = (new \ReflectionClass($model))->getShortName();
      throw new \App\Exceptions\ConcurrencyCheckFailedException($entity);
    }
    Utilities::hydrate($model, $rec);
    $validator = Validator::make(
      $rec,
      TeamUpdateValidator::getUpdateRules($model_id, $rec),
      self::MESSAGES
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    Utilities::assertFactoryIdAllowed($rec['factory_id']);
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
    Team::destroy($recs);
  }
}

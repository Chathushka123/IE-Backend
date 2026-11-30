<?php

namespace App\Http\Repositories;

use App\HolidayReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Exception;

use App\Http\Validators\HolidayReasonCreateValidator;
use App\Http\Validators\HolidayReasonUpdateValidator;

class HolidayReasonRepository
{
  public static function createRec(array $rec)
  {
    $validator = Validator::make(
      $rec,
      HolidayReasonCreateValidator::getCreateRules()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      $model = HolidayReason::create($rec);
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  public static function updateRec($model_id, array $rec)
  {
    $model = HolidayReason::findOrFail($model_id);

    if (!$model->updated_at->eq(\Carbon\Carbon::parse($rec['updated_at']))) {
      $entity = (new \ReflectionClass($model))->getShortName();
      throw new \App\Exceptions\ConcurrencyCheckFailedException($entity);
    }
    Utilities::hydrate($model, $rec);
    $validator = Validator::make(
      $rec,
      HolidayReasonUpdateValidator::getUpdateRules($model_id)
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

  /** A reason that holidays refer to is kept; it can be made inactive instead. */
  public static function deleteRecs(array $recs)
  {
    // Deliberately unscoped: a reason used by any factory is in use, whoever is asking.
    $used = HolidayReason::whereIn('id', $recs)
      ->whereIn('id', DB::table('factory_holidays')->select('holiday_reason_id'))
      ->orderBy('name')
      ->pluck('name');

    if ($used->isNotEmpty()) {
      throw new \App\Exceptions\GeneralException(
        'Cannot delete a reason used by holidays: ' . $used->implode(', ') . '. Make it inactive instead.'
      );
    }

    HolidayReason::destroy($recs);
  }
}

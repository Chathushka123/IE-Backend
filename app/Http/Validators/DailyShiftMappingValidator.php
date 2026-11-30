<?php

namespace App\Http\Validators;

/**
 * Rules for the Daily Shift Mapping endpoints. One class rather than the Common/Create/Update trio:
 * these are several operations on one entity, not generic masterDetails create/update.
 */
class DailyShiftMappingValidator
{
  public const MIN_YEAR = 2000;

  public const MAX_YEAR = 2100;

  /** A whole leap year: the most one bulk action can cover. */
  public const MAX_DATES = 366;

  public static function listRules()
  {
    return [
      'factory_id' => 'required|integer|exists:factories,id',
      'year' => 'required|integer|between:' . self::MIN_YEAR . ',' . self::MAX_YEAR,
    ];
  }

  public static function createRules()
  {
    return array_merge(self::timeRules(), [
      'factory_id' => 'required|integer|exists:factories,id',
      'shift_date' => self::dateRules(),
      'shift_id' => 'required|integer',
    ]);
  }

  public static function updateRules()
  {
    return array_merge(self::timeRules(), [
      'updated_at' => 'required|date',
    ]);
  }

  public static function autoMapRules()
  {
    return array_merge(self::dateListRules(), [
      'shift_ids' => 'required|array|min:1',
      'shift_ids.*' => 'integer|distinct',
      'replace_existing' => 'nullable|boolean',
    ]);
  }

  public static function bulkRemoveRules()
  {
    return array_merge(self::dateListRules(), [
      // Empty = every shift on the selected dates.
      'shift_ids' => 'nullable|array',
      'shift_ids.*' => 'integer|distinct',
    ]);
  }

  public static function messages()
  {
    return [
      'shift_id.required' => 'Select a shift.',
      'shift_ids.required' => 'Select at least one shift.',
      'dates.required' => 'Select at least one date.',
      'dates.max' => 'Select at most ' . self::MAX_DATES . ' dates at a time.',
    ];
  }

  private static function timeRules()
  {
    return [
      'start_time' => 'required|date_format:H:i',
      'end_time' => 'required|date_format:H:i',
      'overlap_midnight' => 'required|boolean',
    ];
  }

  private static function dateListRules()
  {
    return [
      'factory_id' => 'required|integer|exists:factories,id',
      'dates' => 'required|array|min:1|max:' . self::MAX_DATES,
      'dates.*' => array_merge(self::dateRules(), ['distinct']),
    ];
  }

  private static function dateRules()
  {
    return ['required', 'date_format:Y-m-d', 'after_or_equal:' . self::MIN_YEAR . '-01-01', 'before_or_equal:' . self::MAX_YEAR . '-12-31'];
  }
}

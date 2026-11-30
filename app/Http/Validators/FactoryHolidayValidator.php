<?php

namespace App\Http\Validators;

use Illuminate\Validation\Rule;

/**
 * Rules for the Holiday Calendar endpoints. One class rather than the Common/Create/Update trio:
 * these are five operations on one entity, not generic masterDetails create/update.
 */
class FactoryHolidayValidator
{
  public const MIN_YEAR = 2000;

  public const MAX_YEAR = 2100;

  public static function listRules()
  {
    return [
      'year' => self::yearRule(),
      'factory_ids' => 'required|array|min:1',
      'factory_ids.*' => 'integer|distinct|exists:factories,id',
    ];
  }

  public static function createRules()
  {
    return array_merge(self::detailRules(), [
      'factory_id' => 'required|integer|exists:factories,id',
      'holiday_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:' . self::MIN_YEAR . '-01-01', 'before_or_equal:' . self::MAX_YEAR . '-12-31'],
      'holiday_reason_id' => self::reasonRule(),
    ]);
  }

  /** @param int $currentReasonId an inactive reason may be kept, just not newly chosen */
  public static function updateRules($currentReasonId)
  {
    return array_merge(self::detailRules(), [
      'holiday_reason_id' => self::reasonRule($currentReasonId),
      'is_working' => 'required|boolean',
      'updated_at' => 'required|date',
    ]);
  }

  public static function bulkMarkRules()
  {
    return array_merge(self::detailRules(), self::weekdayRules(), [
      'holiday_reason_id' => self::reasonRule(),
      'replace_existing' => 'nullable|boolean',
    ]);
  }

  public static function bulkRemoveRules()
  {
    return array_merge(self::weekdayRules(), [
      'holiday_reason_id' => 'nullable|integer|exists:holiday_reasons,id',
    ]);
  }

  public static function copyRules()
  {
    return [
      'source_factory_id' => 'required|integer|exists:factories,id',
      'target_factory_ids' => 'required|array|min:1',
      'target_factory_ids.*' => 'integer|distinct|different:source_factory_id|exists:factories,id',
      'year' => self::yearRule(),
      'replace_existing' => 'nullable|boolean',
      'copy_working_mark' => 'nullable|boolean',
    ];
  }

  public static function messages()
  {
    return [
      'holiday_reason_id.required' => 'Select a reason for the holiday.',
      'holiday_reason_id.exists' => 'Select an active holiday reason.',
      'work_start_time.required_with' => 'Enter both the start and end of the working period.',
      'work_end_time.required_with' => 'Enter both the start and end of the working period.',
      'work_end_time.after' => 'The working period must end after it starts.',
      'target_factory_ids.*.different' => 'A factory cannot be copied onto itself.',
    ];
  }

  private static function detailRules()
  {
    return [
      'remark' => 'nullable|string|max:500',
      // Both empty = full-day holiday.
      'work_start_time' => 'nullable|required_with:work_end_time|date_format:H:i',
      'work_end_time' => 'nullable|required_with:work_start_time|date_format:H:i|after:work_start_time',
    ];
  }

  private static function weekdayRules()
  {
    return [
      'factory_id' => 'required|integer|exists:factories,id',
      'year' => self::yearRule(),
      // ISO-8601: 1 = Monday … 7 = Sunday.
      'weekdays' => 'required|array|min:1',
      'weekdays.*' => 'integer|distinct|between:1,7',
    ];
  }

  private static function yearRule()
  {
    return 'required|integer|between:' . self::MIN_YEAR . ',' . self::MAX_YEAR;
  }

  private static function reasonRule($alsoAllow = null)
  {
    return ['required', 'integer', Rule::exists('holiday_reasons', 'id')->where(function ($query) use ($alsoAllow) {
      $query->where(function ($query) use ($alsoAllow) {
        $query->where('is_active', true);
        if ($alsoAllow !== null) {
          $query->orWhere('id', $alsoAllow);
        }
      });
    })];
  }
}

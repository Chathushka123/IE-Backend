<?php

namespace App\Http\Validators;

use App\Support\TimeStudy\ImportedBaseline;
use App\Support\TimeStudy\StudyTypes;

class ImportedEfficiencyValidator
{
  public const MAX_ROWS = 10000;

  public static function listRules()
  {
    return [
      'search' => 'nullable|string|max:100',
      'batch_id' => 'nullable|integer',
      'page' => 'nullable|integer|min:1',
      'per_page' => 'nullable|integer|min:1|max:100',
    ];
  }

  public static function createRules(string $today)
  {
    return array_merge([
      'employee_id' => 'required|integer',
      'operation_id' => 'required|integer|exists:operations,id',
    ], self::valueRules($today));
  }

  /** $currentType may be kept even when it is no longer offered, so an old row can still be corrected. */
  public static function updateRules(string $today, string $currentType)
  {
    return array_merge(['updated_at' => 'required|date'], self::valueRules($today, [$currentType]));
  }

  /** The request around an upload; each row is then checked on its own with rowRules(). */
  public static function uploadRules()
  {
    return [
      'file_name' => 'nullable|string|max:255',
      'time_study_type' => 'required|in:' . implode(',', StudyTypes::importable()),
      'rows' => 'required|array|min:1|max:' . self::MAX_ROWS,
      'rows.*' => 'array',
    ];
  }

  public static function rowRules(string $today)
  {
    return [
      'employee_no' => 'required|max:50',
      'operation_code' => 'required|max:50',
      'efficiency_pct' => self::efficiencyRules(),
      'as_of_date' => self::dateRules($today),
      'smv' => self::smvRules(),
    ];
  }

  public static function messages()
  {
    $floor = ImportedBaseline::FRACTION_CEILING;

    return [
      'efficiency_pct.gt' => "Efficiency % must be more than {$floor}. Enter 75% as 75, not 0.75.",
      'efficiency_pct.max' => 'Efficiency % cannot be more than ' . ImportedBaseline::MAX_EFFICIENCY_PCT . '.',
      'as_of_date.before_or_equal' => 'The as of date cannot be in the future.',
      'study_date.before_or_equal' => 'The as of date cannot be in the future.',
    ];
  }

  public static function attributes()
  {
    return [
      'employee_no' => 'Employee No',
      'operation_code' => 'Operation Code',
      'efficiency_pct' => 'Efficiency %',
      'as_of_date' => 'As Of Date',
      'study_date' => 'As Of Date',
      'smv' => 'SMV',
    ];
  }

  private static function valueRules(string $today, array $alsoAllowed = [])
  {
    return [
      'efficiency_pct' => self::efficiencyRules(),
      'study_date' => self::dateRules($today),
      'time_study_type' => 'required|in:' . implode(',', array_merge(StudyTypes::importable(), $alsoAllowed)),
      'smv' => self::smvRules(),
    ];
  }

  private static function efficiencyRules()
  {
    return ['bail', 'required', 'numeric', 'gt:' . ImportedBaseline::FRACTION_CEILING, 'max:' . ImportedBaseline::MAX_EFFICIENCY_PCT];
  }

  private static function dateRules(string $today)
  {
    return ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:' . $today];
  }

  /** Minutes, matching time_studies.smv decimal(8,4). Optional. */
  private static function smvRules()
  {
    return ['nullable', 'numeric', 'gt:0', 'max:9999'];
  }
}

<?php

namespace App\Http\Validators;

use Illuminate\Validation\Rule;

class HolidayReasonUpdateValidator
{
  public static function getUpdateRules($keyIgnore)
  {
    return array_merge(HolidayReasonCommonValidator::getCommonRules(), [
      'name' => ['required', 'string', 'max:255', Rule::unique('holiday_reasons', 'name')->ignore($keyIgnore)],
    ]);
  }
}

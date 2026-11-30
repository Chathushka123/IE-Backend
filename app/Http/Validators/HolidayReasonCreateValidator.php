<?php

namespace App\Http\Validators;

class HolidayReasonCreateValidator
{
  public static function getCreateRules()
  {
    return array_merge(HolidayReasonCommonValidator::getCommonRules(), [
      'name' => 'required|string|max:255|unique:holiday_reasons,name',
    ]);
  }
}

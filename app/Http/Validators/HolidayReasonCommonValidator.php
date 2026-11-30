<?php

namespace App\Http\Validators;

class HolidayReasonCommonValidator
{
  public static function getCommonRules()
  {
    return [
      'name' => 'required|string|max:255',
      'is_active' => 'nullable|boolean',
    ];
  }
}

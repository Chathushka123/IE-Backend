<?php

namespace App\Http\Validators;

class ShiftCommonValidator
{
  public static function getCommonRules()
  {
    return [
      'name' => 'required|string|max:100',
      'code' => 'required|string|max:20',
      'is_active' => 'nullable|boolean',
    ];
  }

  public static function messages()
  {
    return [
      'name.unique' => 'This factory already has a shift with that name.',
      'code.unique' => 'This factory already has a shift with that code.',
    ];
  }
}

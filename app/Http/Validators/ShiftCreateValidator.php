<?php

namespace App\Http\Validators;

use Illuminate\Validation\Rule;

class ShiftCreateValidator
{
  public static function getCreateRules($factoryId)
  {
    $unique = Rule::unique('shifts')->where(fn ($query) => $query->where('factory_id', $factoryId));

    return array_merge(ShiftCommonValidator::getCommonRules(), [
      'factory_id' => 'required|integer|exists:factories,id',
      'name' => ['required', 'string', 'max:100', $unique],
      'code' => ['required', 'string', 'max:20', $unique],
    ]);
  }
}

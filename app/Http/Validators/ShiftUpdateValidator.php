<?php

namespace App\Http\Validators;

use Illuminate\Validation\Rule;

class ShiftUpdateValidator
{
  /** A shift's factory is fixed once created, so factory_id is not accepted here. */
  public static function getUpdateRules($keyIgnore, $factoryId)
  {
    $unique = Rule::unique('shifts')
      ->where(fn ($query) => $query->where('factory_id', $factoryId))
      ->ignore($keyIgnore);

    return array_merge(ShiftCommonValidator::getCommonRules(), [
      'name' => ['required', 'string', 'max:100', $unique],
      'code' => ['required', 'string', 'max:20', $unique],
      'updated_at' => 'required|date',
    ]);
  }
}

<?php

namespace App\Http\Validators;

use Illuminate\Validation\Rule;

class BaseOperationSkillUpdateValidator
{
  public static function getUpdateRules($keyIgnore, array $rec = [])
  {
    return array_merge(BaseOperationSkillCommonValidator::getCommonRules(), [
      'base_skill_id' => [
        'required',
        'integer',
        'exists:base_skills,id',
        Rule::unique('base_operation_skill')->where('base_operation_id', $rec['base_operation_id'] ?? null)->ignore($keyIgnore),
      ],
    ]);
  }
}

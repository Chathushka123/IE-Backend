<?php

namespace App\Http\Validators;

class BaseOperationSkillCommonValidator
{
  public static function getCommonRules()
  {
    return [
      'base_operation_id' => 'required|integer|exists:base_operations,id',
      'base_skill_id' => 'required|integer|exists:base_skills,id',
      'is_active' => 'nullable|boolean',
    ];
  }
}

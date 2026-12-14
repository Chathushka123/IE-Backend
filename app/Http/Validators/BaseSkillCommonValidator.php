<?php

namespace App\Http\Validators;

class BaseSkillCommonValidator
{
  public static function getCommonRules()
  {
    return [
      'name' => 'required|string|max:255',
      'code' => 'required|string|max:50',
      // Nullable on update so a skill can be removed from its category (and pre-category rows stay editable).
      'base_skill_category_id' => 'nullable|integer|exists:base_skill_categories,id',
      'is_active' => 'nullable|boolean',
    ];
  }
}

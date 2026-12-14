<?php

namespace App\Http\Validators;

class BaseSkillCategoryCreateValidator
{
  public static function getCreateRules()
  {
    return [
      // "Uncategorised" is the label the UI gives skills with no category.
      'name' => 'required|string|max:255|not_in:Uncategorised|unique:base_skill_categories,name',
    ];
  }
}

<?php

namespace App\Http\Repositories;

use App\BaseSkillCategory;
use App\Http\Validators\BaseSkillCategoryCreateValidator;
use Exception;
use Illuminate\Support\Facades\Validator;

/** Create only: categories cannot be renamed or deleted. */
class BaseSkillCategoryRepository
{
  public static function createRec(array $rec)
  {
    $validator = Validator::make($rec, BaseSkillCategoryCreateValidator::getCreateRules());
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    try {
      $model = BaseSkillCategory::create($rec);
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }
}

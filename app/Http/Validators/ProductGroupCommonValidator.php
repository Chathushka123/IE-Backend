<?php

namespace App\Http\Validators;

class ProductGroupCommonValidator
{
  public static function getCommonRules()
  {
    return [
      'name' => 'required|string|max:255',
      'code' => 'required|string|max:50',
      'is_active' => 'nullable|boolean',
      'add_product_family_ids' => 'sometimes|array',
      'add_product_family_ids.*' => 'integer|exists:product_families,id',
    ];
  }
}

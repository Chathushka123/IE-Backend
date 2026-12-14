<?php

namespace App\Http\Validators;

use Illuminate\Validation\Rule;

class ProductCategoryCommonValidator
{
  public static function getCommonRules($familyId = null)
  {
    return [
      'name' => 'required|string|max:255',
      'code' => 'required|string|max:50',
      // Listed before the family so a missing or unknown family is the message reported.
      'product_group_id' => ['required', 'integer', Rule::exists('product_group_families', 'product_group_id')->where('product_family_id', $familyId)],
      'product_family_id' => 'required|integer|exists:product_families,id',
      'is_active' => 'nullable|boolean',
    ];
  }

  public static function getMessages()
  {
    return ['product_group_id.exists' => 'This product family is not in the selected product group.'];
  }
}

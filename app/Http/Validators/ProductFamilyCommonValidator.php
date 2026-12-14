<?php

namespace App\Http\Validators;

class ProductFamilyCommonValidator
{
  public static function getCommonRules()
  {
    return [
      'name' => 'required|string|max:255',
      'code' => 'required|string|max:50',
      'product_group_ids.*' => 'integer|distinct|exists:product_groups,id',
      'is_active' => 'nullable|boolean',
    ];
  }

  public static function getMessages()
  {
    return [
      'product_group_ids.required' => 'Select at least one product group.',
      'product_group_ids.*.exists' => 'A selected product group no longer exists.',
    ];
  }
}

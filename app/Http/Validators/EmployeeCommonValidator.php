<?php

namespace App\Http\Validators;

use Illuminate\Validation\Rule;

class EmployeeCommonValidator
{
  /**
   * An employee's shift must be a shift of the employee's own factory, and an active one — except that
   * the shift the employee already has may stay even after it is made inactive.
   *
   * @param mixed $factoryId the employee's factory (as submitted)
   * @param int|null $currentShiftId the shift the employee has now, when updating
   */
  public static function shiftRule($factoryId, $currentShiftId = null)
  {
    return ['nullable', 'integer', Rule::exists('shifts', 'id')->where(function ($query) use ($factoryId, $currentShiftId) {
      $query->where('factory_id', is_scalar($factoryId) ? $factoryId : null)
        ->where(function ($query) use ($currentShiftId) {
          $query->where('is_active', true);
          if ($currentShiftId !== null) {
            $query->orWhere('id', $currentShiftId);
          }
        });
    })];
  }

  public static function messages()
  {
    return [
      'shift_id.exists' => "Select an active shift of the employee's factory.",
    ];
  }

  public static function getCommonRules()
  {
    return [
      'first_name' => 'required|string|max:100',
      'last_name' => 'required|string|max:100',
      'full_name' => 'nullable|string|max:255',
      'gender' => 'nullable|in:Male,Female,Other',
      'birthday' => 'nullable|date',
      'email_address' => 'nullable|email|max:255',
      'contact_no' => 'nullable|string|max:20',
      'address' => 'nullable|string|max:500',
      'street_name' => 'nullable|string|max:255',
      'house_no' => 'nullable|string|max:50',
      'address_line' => 'nullable|string|max:255',
      'city_or_province' => 'nullable|string|max:255',
      'postal_code' => 'nullable|string|max:20',
      'country_id' => 'nullable|integer|exists:countries,id',
      'marital_status' => 'nullable|in:Single,Married,Divorced,Other',
      'nationality' => 'nullable|string|max:255',
      'religion' => 'nullable|string|max:255',
      'photo_url' => 'nullable|string|max:500',
      'management_hierarchy_id' => 'required|integer|exists:management_hierarchies,id',
      'factory_id' => 'required|integer|exists:factories,id',
      'department_id' => 'nullable|integer|exists:departments,id',
      'designation_id' => 'nullable|integer|exists:designations,id',
      'joining_date' => 'nullable|date',
      'leaving_date' => 'nullable|date',
      'confirmation_date' => 'nullable|date',
      'group_join_date' => 'nullable|date|before_or_equal:today',
      'employment_type' => 'nullable|in:Permanent,Contract,Casual',
      'employee_category' => 'nullable|in:Direct,Indirect',
      'reporting_manager_id' => 'nullable|integer|exists:employees,id',
      'team_id' => 'nullable|integer|exists:teams,id',
      'base_team_id' => 'nullable|integer|exists:teams,id',
      'employee_status' => 'nullable|in:Active,Resigned,Terminated',
    ];
  }
}

<?php

namespace App\Http\Validators;

/** A shift's whole week is saved at once, so there is one rule set rather than create/update. */
class ShiftDetailValidator
{
  public static function weekRules()
  {
    return [
      // The shift's updated_at: saving the week counts as changing the shift.
      'updated_at' => 'required|date',
      // An empty list is valid: the shift then runs on no day.
      'details' => 'present|array|max:7',
      'details.*.day_of_week' => 'required|integer|distinct|between:1,7',
      'details.*.start_time' => 'required|date_format:H:i',
      'details.*.end_time' => 'required|date_format:H:i',
      'details.*.overlap_midnight' => 'required|boolean',
    ];
  }

  public static function messages()
  {
    return [
      'details.*.day_of_week.distinct' => 'A day of the week can only be listed once.',
      'details.*.start_time.required' => 'Enter a start time for every working day.',
      'details.*.end_time.required' => 'Enter an end time for every working day.',
    ];
  }
}

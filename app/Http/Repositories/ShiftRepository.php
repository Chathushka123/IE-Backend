<?php

namespace App\Http\Repositories;

use App\Exceptions\ConcurrencyCheckFailedException;
use App\Exceptions\GeneralException;
use App\Http\Validators\ShiftCommonValidator;
use App\Http\Validators\ShiftCreateValidator;
use App\Http\Validators\ShiftDetailValidator;
use App\Http\Validators\ShiftUpdateValidator;
use App\Shift;
use App\Support\ShiftTimes;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Shift master and shift details. Deliberately has no createRec/updateRec/deleteRecs, so the generic
 * masterDetails endpoint cannot write shifts around the factory and time checks.
 */
class ShiftRepository
{
  public static function listForFactory(array $input)
  {
    $data = self::validate($input, ['factory_id' => 'required|integer|exists:factories,id']);
    Utilities::assertFactoryIdAllowed($data['factory_id']);

    return Shift::where('factory_id', $data['factory_id'])->with('details')->orderBy('name')->get();
  }

  public static function create(array $input)
  {
    $data = self::validate($input, ShiftCreateValidator::getCreateRules($input['factory_id'] ?? null));
    Utilities::assertFactoryIdAllowed($data['factory_id']);

    return Shift::create($data)->refresh()->load('details');
  }

  public static function update($id, array $input)
  {
    // Scoped to the caller's factories, so another factory's shift is simply "not found".
    $shift = Shift::findOrFail($id);
    $data = self::validate($input, ShiftUpdateValidator::getUpdateRules($shift->id, $shift->factory_id));
    self::assertUnchangedSince($shift, $data['updated_at']);

    $shift->update([
      'name' => $data['name'],
      'code' => $data['code'],
      'is_active' => $data['is_active'] ?? $shift->is_active,
    ]);

    return $shift->refresh()->load('details');
  }

  /** A shift that has been mapped to a date is kept; it can be made inactive instead. */
  public static function delete($id)
  {
    $shift = Shift::lockForUpdate()->findOrFail($id);
    if ($shift->dailyMappings()->exists()) {
      throw new GeneralException('This shift is mapped to one or more dates, so it cannot be deleted. Make it inactive instead.');
    }
    if ($shift->employees()->exists()) {
      throw new GeneralException('Employees are assigned to this shift, so it cannot be deleted. Move them to another shift, or make this one inactive.');
    }
    // Its details go with it (cascading foreign key).
    $shift->delete();
  }

  /**
   * Replaces the shift's week: listed days are created or updated, unlisted days are removed.
   * Dates already mapped keep the times they were mapped with.
   */
  public static function saveDetails($id, array $input)
  {
    $shift = Shift::lockForUpdate()->findOrFail($id);
    $data = self::validate($input, ShiftDetailValidator::weekRules());
    self::assertUnchangedSince($shift, $data['updated_at']);

    $details = $data['details'] ?? [];
    foreach ($details as $detail) {
      ShiftTimes::assertConsistent(
        $detail['start_time'],
        $detail['end_time'],
        (bool) $detail['overlap_midnight'],
        Carbon::getDays()[$detail['day_of_week'] % 7]
      );
    }

    $shift->details()->whereNotIn('day_of_week', array_column($details, 'day_of_week'))->delete();
    foreach ($details as $detail) {
      $shift->details()->updateOrCreate(['day_of_week' => $detail['day_of_week']], [
        'start_time' => $detail['start_time'],
        'end_time' => $detail['end_time'],
        'overlap_midnight' => (bool) $detail['overlap_midnight'],
      ]);
    }
    $shift->touch();

    return $shift->refresh()->load('details');
  }

  private static function assertUnchangedSince(Shift $shift, string $updatedAt): void
  {
    if (!$shift->updated_at->eq(Carbon::parse($updatedAt))) {
      throw new ConcurrencyCheckFailedException('Shift');
    }
  }

  private static function validate(array $input, array $rules): array
  {
    $validator = Validator::make($input, $rules, ShiftCommonValidator::messages() + ShiftDetailValidator::messages());
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }

    return $validator->validated();
  }
}

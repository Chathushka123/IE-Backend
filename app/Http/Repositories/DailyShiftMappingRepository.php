<?php

namespace App\Http\Repositories;

use App\DailyShiftMapping;
use App\Exceptions\ConcurrencyCheckFailedException;
use App\Exceptions\GeneralException;
use App\FactoryHoliday;
use App\Http\Validators\DailyShiftMappingValidator;
use App\Shift;
use App\Support\RequestTimezone;
use App\Support\ShiftTimes;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Which shifts work on which dates.
 *
 * Past dates are locked: nothing here maps, edits or removes a date before today, where "today" is
 * the calendar date in the request's timezone (the one the user's screen is using).
 */
class DailyShiftMappingRepository
{
  /** Columns overwritten when an auto-map replaces an existing mapping. */
  private const REPLACEABLE = ['start_time', 'end_time', 'overlap_midnight', 'updated_by_id', 'updated_at'];

  /** Keeps one statement within every database driver's bound-parameter limit. */
  private const WRITE_CHUNK = 500;

  public static function listForYear(array $input)
  {
    $data = self::validate($input, DailyShiftMappingValidator::listRules());
    Utilities::assertFactoryIdAllowed($data['factory_id']);

    return DailyShiftMapping::where('factory_id', $data['factory_id'])
      ->whereBetween('shift_date', [$data['year'] . '-01-01', $data['year'] . '-12-31'])
      ->orderBy('shift_date')
      ->orderBy('start_time')
      ->get();
  }

  /** Maps one shift to one date by hand; this is how holidays that are worked get their shifts. */
  public static function create(array $input)
  {
    $data = self::validate($input, DailyShiftMappingValidator::createRules());
    Utilities::assertFactoryIdAllowed($data['factory_id']);
    self::assertNotPast($data['shift_date']);
    self::activeShifts($data['factory_id'], [$data['shift_id']]);
    ShiftTimes::assertConsistent($data['start_time'], $data['end_time'], (bool) $data['overlap_midnight'], 'Shift times');

    $taken = DailyShiftMapping::where('shift_id', $data['shift_id'])
      ->where('shift_date', $data['shift_date'])
      ->exists();
    if ($taken) {
      throw new GeneralException('This shift is already mapped to that date. Refresh the calendar and try again.');
    }

    return DailyShiftMapping::create($data)->refresh();
  }

  /** Changes the times of one mapped date. The shift and date themselves are fixed. */
  public static function update($id, array $input)
  {
    $mapping = DailyShiftMapping::findOrFail($id);
    self::assertNotPast($mapping->shift_date->toDateString());
    $data = self::validate($input, DailyShiftMappingValidator::updateRules());
    ShiftTimes::assertConsistent($data['start_time'], $data['end_time'], (bool) $data['overlap_midnight'], 'Shift times');

    if (!$mapping->updated_at->eq(Carbon::parse($data['updated_at']))) {
      throw new ConcurrencyCheckFailedException('DailyShiftMapping');
    }

    $mapping->update([
      'start_time' => $data['start_time'],
      'end_time' => $data['end_time'],
      'overlap_midnight' => (bool) $data['overlap_midnight'],
    ]);

    return $mapping->refresh();
  }

  public static function delete($id)
  {
    $mapping = DailyShiftMapping::findOrFail($id);
    self::assertNotPast($mapping->shift_date->toDateString());
    $mapping->delete();
  }

  /**
   * Maps the chosen shifts onto the chosen dates, taking each date's times from the shift's details
   * for that day of the week. Holidays are never auto-mapped: full-day ones are ignored, and
   * part-day or worked ones are left for the user to map by hand.
   *
   * Returns day counts (past, full_holidays, manual_holidays) and shift-day counts
   * (created, replaced, skipped, no_detail).
   */
  public static function autoMap(array $input): array
  {
    $data = self::validate($input, DailyShiftMappingValidator::autoMapRules());
    Utilities::assertFactoryIdAllowed($data['factory_id']);
    $shifts = self::activeShifts($data['factory_id'], $data['shift_ids']);
    $replace = (bool) ($data['replace_existing'] ?? false);

    $today = self::today();
    $dates = Collection::make($data['dates'])->sort()->values();
    $upcoming = $dates->filter(fn ($date) => $date >= $today)->values();
    $summary = [
      'created' => 0, 'replaced' => 0, 'skipped' => 0, 'no_detail' => 0,
      'full_holidays' => 0, 'manual_holidays' => 0, 'past' => $dates->count() - $upcoming->count(),
    ];
    if ($upcoming->isEmpty()) {
      return $summary;
    }

    $holidays = self::holidaysByDate($data['factory_id'], $upcoming->first(), $upcoming->last());
    $mapped = DailyShiftMapping::whereIn('shift_id', $shifts->pluck('id'))
      ->whereBetween('shift_date', [$upcoming->first(), $upcoming->last()])
      ->get(['shift_id', 'shift_date'])
      ->map(fn ($mapping) => $mapping->shift_id . '|' . $mapping->shift_date->toDateString())
      ->flip();
    $detailsByShift = $shifts->mapWithKeys(fn ($shift) => [$shift->id => $shift->details->keyBy('day_of_week')]);

    // upsert() bypasses model events, so the audit columns are stamped here. created_by_id and
    // created_at are not in REPLACEABLE and therefore survive a replacement.
    $audit = ['created_by_id' => Auth::id(), 'updated_by_id' => Auth::id(), 'created_at' => now(), 'updated_at' => now()];
    $rows = [];

    foreach ($upcoming as $date) {
      if ($holiday = $holidays->get($date)) {
        $isFullDay = !$holiday->is_working && $holiday->work_start_time === null;
        $summary[$isFullDay ? 'full_holidays' : 'manual_holidays']++;
        continue;
      }

      $weekday = Carbon::parse($date)->dayOfWeekIso;
      foreach ($shifts as $shift) {
        $detail = $detailsByShift[$shift->id]->get($weekday);
        if (!$detail) {
          $summary['no_detail']++;
          continue;
        }

        $exists = $mapped->has($shift->id . '|' . $date);
        if ($exists && !$replace) {
          $summary['skipped']++;
          continue;
        }

        $summary[$exists ? 'replaced' : 'created']++;
        $rows[] = [
          'factory_id' => $data['factory_id'],
          'shift_date' => $date,
          'shift_id' => $shift->id,
          'start_time' => $detail->start_time,
          'end_time' => $detail->end_time,
          'overlap_midnight' => $detail->overlap_midnight,
        ] + $audit;
      }
    }

    foreach (array_chunk($rows, self::WRITE_CHUNK) as $chunk) {
      DailyShiftMapping::upsert($chunk, ['shift_id', 'shift_date'], self::REPLACEABLE);
    }

    return $summary;
  }

  /** Removes the mappings on the chosen dates from today onwards, optionally only for some shifts. */
  public static function bulkRemove(array $input): array
  {
    $data = self::validate($input, DailyShiftMappingValidator::bulkRemoveRules());
    Utilities::assertFactoryIdAllowed($data['factory_id']);

    $today = self::today();
    $dates = array_values(array_filter($data['dates'], fn ($date) => $date >= $today));
    $removed = DailyShiftMapping::where('factory_id', $data['factory_id'])
      ->whereIn('shift_date', $dates)
      ->when($data['shift_ids'] ?? null, fn ($query, $ids) => $query->whereIn('shift_id', $ids))
      ->delete();

    return ['removed' => $removed];
  }

  /** The requested shifts, which must all be active shifts of the factory. */
  private static function activeShifts($factoryId, array $shiftIds): Collection
  {
    $shifts = Shift::where('factory_id', $factoryId)
      ->where('is_active', true)
      ->whereIn('id', $shiftIds)
      ->with('details')
      ->get();
    if ($shifts->count() !== count($shiftIds)) {
      throw new GeneralException('Select active shifts of this factory. Refresh the page if the shift list has changed.');
    }

    return $shifts;
  }

  private static function holidaysByDate($factoryId, string $from, string $to): Collection
  {
    return FactoryHoliday::where('factory_id', $factoryId)
      // The end of the last day, so a date stored with a midnight time is still inside the range.
      ->whereBetween('holiday_date', [$from, $to . ' 23:59:59'])
      ->get()
      ->keyBy(fn ($holiday) => $holiday->holiday_date->toDateString());
  }

  private static function today(): string
  {
    return RequestTimezone::todayDate()->toDateString();
  }

  /** @param string $date "Y-m-d", which compares correctly as text */
  private static function assertNotPast(string $date): void
  {
    if ($date < self::today()) {
      throw new GeneralException('Past dates are locked. Shifts can only be mapped from today onwards.');
    }
  }

  private static function validate(array $input, array $rules): array
  {
    $validator = Validator::make($input, $rules, DailyShiftMappingValidator::messages());
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }

    return $validator->validated();
  }
}

<?php

namespace App\Http\Repositories;

use App\Exceptions\ConcurrencyCheckFailedException;
use App\Exceptions\GeneralException;
use App\FactoryHoliday;
use App\Http\Validators\FactoryHolidayValidator;
use App\Support\RequestTimezone;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Business rules of the Holiday Calendar. Deliberately has no createRec/updateRec/deleteRecs, so
 * the generic masterDetails endpoint cannot write holidays around these checks.
 *
 * Past dates are locked: nothing here marks, edits or unmarks a date before today, where "today"
 * is the calendar date in the request's timezone (the one the user's screen is using).
 */
class FactoryHolidayRepository
{
  /** Columns overwritten when a bulk mark or copy replaces a holiday already on that date. */
  private const REPLACEABLE = [
    'holiday_reason_id', 'remark', 'work_start_time', 'work_end_time', 'is_working', 'updated_by_id', 'updated_at',
  ];

  public static function listForYear(array $input)
  {
    $data = self::validate($input, FactoryHolidayValidator::listRules());
    Utilities::assertFactoryIdsAllowed($data['factory_ids']);

    return self::inYear($data['factory_ids'], $data['year'])->with('holidayReason')->orderBy('holiday_date')->get();
  }

  public static function create(array $input)
  {
    $data = self::validate($input, FactoryHolidayValidator::createRules());
    Utilities::assertFactoryIdAllowed($data['factory_id']);
    self::assertNotPast($data['holiday_date']);

    $taken = FactoryHoliday::where('factory_id', $data['factory_id'])
      ->whereDate('holiday_date', $data['holiday_date'])
      ->exists();
    if ($taken) {
      throw new GeneralException('This date is already marked as a holiday. Refresh the calendar and try again.');
    }

    return FactoryHoliday::create($data)->refresh()->load('holidayReason');
  }

  public static function update($id, array $input)
  {
    // Scoped to the caller's factories, so another factory's holiday is simply "not found".
    $holiday = FactoryHoliday::findOrFail($id);
    self::assertNotPast($holiday->holiday_date->toDateString());
    $data = self::validate($input, FactoryHolidayValidator::updateRules($holiday->holiday_reason_id));

    if (!$holiday->updated_at->eq(Carbon::parse($data['updated_at']))) {
      throw new ConcurrencyCheckFailedException('FactoryHoliday');
    }

    // Absent working times mean "full day", so they are always written.
    $holiday->update([
      'holiday_reason_id' => $data['holiday_reason_id'],
      'remark' => $data['remark'] ?? null,
      'work_start_time' => $data['work_start_time'] ?? null,
      'work_end_time' => $data['work_end_time'] ?? null,
      'is_working' => $data['is_working'],
    ]);

    return $holiday->refresh()->load('holidayReason');
  }

  public static function delete($id)
  {
    $holiday = FactoryHoliday::findOrFail($id);
    self::assertNotPast($holiday->holiday_date->toDateString());
    $holiday->delete();
  }

  /** Marks every selected weekday from today to the end of the year. Returns ['created' => n, 'replaced' => n, 'skipped' => n]. */
  public static function bulkMark(array $input)
  {
    $data = self::validate($input, FactoryHolidayValidator::bulkMarkRules());
    Utilities::assertFactoryIdAllowed($data['factory_id']);

    $rows = array_map(fn ($date) => [
      'factory_id' => $data['factory_id'],
      'holiday_date' => $date,
      'holiday_reason_id' => $data['holiday_reason_id'],
      'remark' => $data['remark'] ?? null,
      'work_start_time' => $data['work_start_time'] ?? null,
      'work_end_time' => $data['work_end_time'] ?? null,
      'is_working' => false,
    ], array_values(array_filter(
      self::datesOnWeekdays($data['year'], $data['weekdays']),
      fn ($date) => $date >= self::today()
    )));

    return self::write($data['factory_id'], $data['year'], $rows, (bool) ($data['replace_existing'] ?? false));
  }

  /** Unmarks the upcoming holidays on the selected weekdays, optionally only those with one reason. */
  public static function bulkRemove(array $input)
  {
    $data = self::validate($input, FactoryHolidayValidator::bulkRemoveRules());
    Utilities::assertFactoryIdAllowed($data['factory_id']);

    $ids = self::inYear([$data['factory_id']], $data['year'])
      ->where('holiday_date', '>=', self::today())
      ->when($data['holiday_reason_id'] ?? null, fn ($query, $reasonId) => $query->where('holiday_reason_id', $reasonId))
      ->get(['id', 'holiday_date'])
      ->filter(fn ($holiday) => in_array($holiday->holiday_date->dayOfWeekIso, $data['weekdays']))
      ->pluck('id');

    return ['removed' => FactoryHoliday::whereIn('id', $ids)->delete()];
  }

  /** Copies one factory's holidays of a year, from today onwards, onto other factories. */
  public static function copy(array $input)
  {
    $data = self::validate($input, FactoryHolidayValidator::copyRules());
    Utilities::assertFactoryIdsAllowed(array_merge([$data['source_factory_id']], $data['target_factory_ids']));

    $source = self::inYear([$data['source_factory_id']], $data['year'])
      ->where('holiday_date', '>=', self::today())
      ->get();
    if ($source->isEmpty()) {
      throw new GeneralException('The source factory has no holidays from today onwards in ' . $data['year'] . ' to copy.');
    }

    $keepWorkingMark = (bool) ($data['copy_working_mark'] ?? false);
    $replace = (bool) ($data['replace_existing'] ?? false);
    $totals = ['created' => 0, 'replaced' => 0, 'skipped' => 0];

    foreach ($data['target_factory_ids'] as $factoryId) {
      $rows = $source->map(fn ($holiday) => [
        'factory_id' => $factoryId,
        'holiday_date' => $holiday->holiday_date->toDateString(),
        'holiday_reason_id' => $holiday->holiday_reason_id,
        'remark' => $holiday->remark,
        'work_start_time' => $holiday->work_start_time,
        'work_end_time' => $holiday->work_end_time,
        'is_working' => $keepWorkingMark && $holiday->is_working,
      ])->all();

      foreach (self::write($factoryId, $data['year'], $rows, $replace) as $key => $count) {
        $totals[$key] += $count;
      }
    }

    return $totals;
  }

  /** Set-based write of one factory's rows: dates already taken are replaced or skipped. */
  private static function write($factoryId, $year, array $rows, bool $replace): array
  {
    $taken = self::inYear([$factoryId], $year)
      ->get(['holiday_date'])
      ->map(fn ($holiday) => $holiday->holiday_date->toDateString())
      ->flip();

    [$existing, $fresh] = Collection::make($rows)->partition(fn ($row) => $taken->has($row['holiday_date']));
    $toWrite = $replace ? $fresh->concat($existing) : $fresh;

    if ($toWrite->isNotEmpty()) {
      // upsert() bypasses model events, so the audit columns are stamped here. created_by_id and
      // created_at are not in REPLACEABLE and therefore survive a replacement.
      $userId = Auth::id();
      $now = now();
      FactoryHoliday::upsert(
        $toWrite->map(fn ($row) => $row + [
          'created_by_id' => $userId,
          'updated_by_id' => $userId,
          'created_at' => $now,
          'updated_at' => $now,
        ])->values()->all(),
        ['factory_id', 'holiday_date'],
        self::REPLACEABLE
      );
    }

    return [
      'created' => $fresh->count(),
      'replaced' => $replace ? $existing->count() : 0,
      'skipped' => $replace ? 0 : $existing->count(),
    ];
  }

  private static function today(): string
  {
    return RequestTimezone::todayDate()->toDateString();
  }

  /** @param string $date "Y-m-d", which compares correctly as text */
  private static function assertNotPast(string $date): void
  {
    if ($date < self::today()) {
      throw new GeneralException('Past dates are locked. Holidays can only be changed from today onwards.');
    }
  }

  private static function inYear(array $factoryIds, $year)
  {
    return FactoryHoliday::whereIn('factory_id', $factoryIds)
      ->whereBetween('holiday_date', [$year . '-01-01', $year . '-12-31']);
  }

  /** @return string[] "Y-m-d" dates of the year falling on the given ISO weekdays */
  private static function datesOnWeekdays($year, array $weekdays): array
  {
    $dates = [];
    for ($date = Carbon::create($year, 1, 1); $date->year === (int) $year; $date->addDay()) {
      if (in_array($date->dayOfWeekIso, $weekdays)) {
        $dates[] = $date->toDateString();
      }
    }

    return $dates;
  }

  private static function validate(array $input, array $rules): array
  {
    $validator = Validator::make($input, $rules, FactoryHolidayValidator::messages());
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }

    return $validator->validated();
  }
}

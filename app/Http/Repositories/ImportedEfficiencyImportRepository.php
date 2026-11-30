<?php

namespace App\Http\Repositories;

use App\Employee;
use App\Exceptions\GeneralException;
use App\Http\Validators\ImportedEfficiencyValidator;
use App\Operation;
use App\Support\FactoryContext;
use App\Support\RequestTimezone;
use App\Support\TimeStudy\ImportedBaseline;
use App\TimeStudy;
use App\TimeStudyImportBatch;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Uploads of pre-calculated efficiencies. preview() and import() share one analysis, so what the user
 * is shown is what gets saved. Rows are matched on Employee No and Operation Code (operations.code).
 * Bad rows are reported and skipped; good rows are saved together as one batch that can be undone.
 *
 * All lookups are done in bulk, so the number of queries does not grow with the number of rows.
 */
class ImportedEfficiencyImportRepository
{
  private const CHUNK = 500;

  private const BATCH_LIST_LIMIT = 100;

  private const DUPLICATE_KEY_STATE = '23000';

  public static function preview(array $input): array
  {
    $data = self::validateUpload($input);

    return self::summarise(self::analyse($data['rows'], $data['time_study_type'], false));
  }

  public static function import(array $input): array
  {
    $data = self::validateUpload($input);

    try {
      return DB::transaction(function () use ($data) {
        $analysis = self::analyse($data['rows'], $data['time_study_type'], true);
        $batch = null;

        if (count($analysis['create']) + count($analysis['update']) > 0) {
          $batch = self::createBatch($data, $analysis);
          self::insertRows($analysis['create'], $batch->id);
          self::updateRows($analysis['update'], $batch->id);
        }

        return array_merge(self::summarise($analysis), ['batch_id' => $batch?->id]);
      });
    } catch (QueryException $e) {
      if ($e->getCode() === self::DUPLICATE_KEY_STATE) {
        throw new GeneralException('Someone else saved some of these rows at the same time. Upload the file again.');
      }
      throw $e;
    }
  }

  /** Newest first. Only uploads whose factories are all within the caller's current selection. */
  public static function batches(): array
  {
    return TimeStudyImportBatch::with(['importedBy:id,name', 'revertedBy:id,name'])
      ->orderByDesc('id')
      ->get()
      ->filter(fn ($batch) => self::inScope($batch))
      ->take(self::BATCH_LIST_LIMIT)
      ->map(function (TimeStudyImportBatch $batch) {
        return array_merge($batch->only([
          'id', 'file_name', 'time_study_type', 'total_rows', 'created_count', 'updated_count',
          'unchanged_count', 'failed_count', 'created_at', 'reverted_at',
        ]), [
          'failed_rows' => $batch->failed_rows ?? [],
          'imported_by' => $batch->importedBy?->name,
          'reverted_by' => $batch->revertedBy?->name,
          // What undoing it would remove now: rows later changed or deleted no longer belong to it.
          'current_row_count' => TimeStudy::where('import_batch_id', $batch->id)->count(),
        ]);
      })
      ->values()
      ->all();
  }

  /**
   * Removes the rows whose current value came from this upload. Rows the upload updated are removed too;
   * their earlier values are not kept.
   */
  public static function revert($id): array
  {
    return DB::transaction(function () use ($id) {
      $batch = TimeStudyImportBatch::lockForUpdate()->findOrFail($id);
      if (!self::inScope($batch)) {
        throw new GeneralException('This upload includes factories you have not selected. Select all of them to undo it.');
      }
      if ($batch->reverted_at !== null) {
        throw new GeneralException('This upload has already been undone.');
      }

      $removed = TimeStudy::where('import_batch_id', $batch->id)
        ->where('source', ImportedBaseline::SOURCE_IMPORTED)
        ->delete();
      $batch->update(['reverted_at' => now(), 'reverted_by_id' => Auth::id()]);

      return ['id' => $batch->id, 'removed_count' => $removed];
    });
  }

  /**
   * @return array{total:int, create:array[], update:array[], unchanged:int, failed:array[], replaced:int}
   */
  private static function analyse(array $rows, string $timeStudyType, bool $lock): array
  {
    [$valid, $failed] = self::checkFormat($rows);

    $employees = self::employeesByNo(array_column($valid, 'employee_key'));
    $operations = self::operationsByCode(array_column($valid, 'operation_key'));

    $matched = [];
    $firstSeen = [];
    foreach ($valid as $row) {
      $employee = $employees->get($row['employee_key']);
      $operation = $operations->get($row['operation_key']);

      $problems = [];
      if (!$employee) {
        $problems['unknown_employee'] = "No employee with Employee No '{$row['employee_no']}' was found in your selected factories.";
      }
      if (!$operation) {
        $problems['unknown_operation'] = "No operation with Operation Code '{$row['operation_code']}' was found.";
      }
      if ($problems) {
        $failed[] = self::failure($row, $problems);
        continue;
      }

      $key = ImportedBaseline::importKey($employee->id, $operation->id, $row['as_of_date']);
      if (isset($firstSeen[$key])) {
        $failed[] = self::failure($row, ['duplicate' => "Same employee, operation and date as row {$firstSeen[$key]}."]);
        continue;
      }
      $firstSeen[$key] = $row['row'];
      $matched[$key] = ['row' => $row, 'employee' => $employee, 'operation' => $operation];
    }

    $existing = self::existingByKey(array_keys($matched), $lock);
    $studyCounts = self::studyCounts($matched);

    $create = [];
    $update = [];
    $unchanged = 0;
    $replaced = 0;

    foreach ($matched as $key => $match) {
      $row = $match['row'];
      $current = $existing->get($key);

      if (($studyCounts[$match['employee']->id . ':' . $match['operation']->id] ?? 0) >= ImportedBaseline::REPLACED_AFTER_STUDIES) {
        $replaced++;
      }

      $efficiency = round((float) $row['efficiency_pct'], 2);
      $smv = $row['smv'] !== null ? round((float) $row['smv'], 4) : null;

      if (!$current) {
        $create[] = array_merge(
          ImportedEfficiencyRepository::rowAttributes($match['employee'], $match['operation'], $timeStudyType),
          ['study_date' => $row['as_of_date'], 'efficiency_pct' => $efficiency, 'smv' => $smv, 'import_key' => $key]
        );
        continue;
      }

      // A blank SMV cell leaves the stored SMV as it is.
      $currentSmv = $current->smv !== null ? round((float) $current->smv, 4) : null;
      $smv = $smv ?? $currentSmv;

      if (round((float) $current->efficiency_pct, 2) === $efficiency && $currentSmv === $smv && $current->time_study_type === $timeStudyType) {
        $unchanged++;
        continue;
      }

      $update[] = [
        'id' => $current->id,
        'factory_id' => $current->factory_id,
        'values' => ['efficiency_pct' => $efficiency, 'smv' => $smv, 'time_study_type' => $timeStudyType],
      ];
    }

    usort($failed, fn ($a, $b) => $a['row'] <=> $b['row']);

    return ['total' => count($rows), 'create' => $create, 'update' => $update, 'unchanged' => $unchanged, 'failed' => $failed, 'replaced' => $replaced];
  }

  /** @return array{0: array[], 1: array[]} well-formed rows and failures */
  private static function checkFormat(array $rows): array
  {
    $rules = ImportedEfficiencyValidator::rowRules(RequestTimezone::todayDate()->toDateString());
    $valid = [];
    $failed = [];

    foreach (array_values($rows) as $index => $raw) {
      $row = [
        'row' => Utilities::importRowNumber($raw, $index),
        'employee_no' => self::text($raw['employee_no'] ?? null),
        'operation_code' => self::text($raw['operation_code'] ?? null),
        'efficiency_pct' => $raw['efficiency_pct'] ?? null,
        'as_of_date' => $raw['as_of_date'] ?? null,
        'smv' => $raw['smv'] ?? null,
      ];
      $row['smv'] = $row['smv'] === '' ? null : $row['smv'];

      $validator = Validator::make($row, $rules, ImportedEfficiencyValidator::messages(), ImportedEfficiencyValidator::attributes());
      if ($validator->fails()) {
        $failed[] = self::failure($row, ['invalid' => implode(' ', $validator->errors()->all())]);
        continue;
      }

      $row['employee_key'] = mb_strtoupper($row['employee_no']);
      $row['operation_key'] = mb_strtoupper($row['operation_code']);
      $valid[] = $row;
    }

    return [$valid, $failed];
  }

  private static function text($value): ?string
  {
    return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
  }

  /** Factory-scoped through the Employee model. */
  private static function employeesByNo(array $numbers): Collection
  {
    return collect(array_unique($numbers))->chunk(self::CHUNK)
      ->flatMap(fn ($chunk) => Employee::whereIn('employee_no', $chunk->values()->all())->get(['id', 'employee_no', 'factory_id']))
      ->keyBy(fn ($e) => mb_strtoupper(trim($e->employee_no)));
  }

  private static function operationsByCode(array $codes): Collection
  {
    return collect(array_unique($codes))->chunk(self::CHUNK)
      ->flatMap(fn ($chunk) => Operation::whereIn('code', $chunk->values()->all())->get(['id', 'code', 'product_category_id', 'machine_type_id']))
      ->keyBy(fn ($o) => mb_strtoupper(trim($o->code)));
  }

  /** Unscoped: the unique key covers every factory (an employee may have moved since the earlier upload). */
  private static function existingByKey(array $keys, bool $lock): Collection
  {
    return collect($keys)->chunk(self::CHUNK)
      ->flatMap(fn ($chunk) => TimeStudy::withoutGlobalScopes()
        ->whereIn('import_key', $chunk->values()->all())
        ->when($lock, fn ($q) => $q->lockForUpdate())
        ->get(['id', 'import_key', 'factory_id', 'efficiency_pct', 'smv', 'time_study_type']))
      ->keyBy('import_key');
  }

  /** @return array<string,int> countable recorded studies keyed "employeeId:operationId" */
  private static function studyCounts(array $matched): array
  {
    $employeeIds = collect($matched)->map(fn ($m) => $m['employee']->id)->unique()->values();
    $counts = [];

    foreach ($employeeIds->chunk(self::CHUNK) as $chunk) {
      ImportedBaseline::countableStudies()
        ->whereIn('employee_id', $chunk->values()->all())
        ->groupBy('employee_id', 'operation_id')
        ->selectRaw('employee_id, operation_id, COUNT(*) as studies')
        ->get()
        ->each(function ($r) use (&$counts) {
          $counts[$r->employee_id . ':' . $r->operation_id] = (int) $r->studies;
        });
    }

    return $counts;
  }

  private static function createBatch(array $data, array $analysis): TimeStudyImportBatch
  {
    $factoryIds = collect($analysis['create'])->concat($analysis['update'])
      ->pluck('factory_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

    return TimeStudyImportBatch::create([
      'file_name' => $data['file_name'] ?? null,
      'time_study_type' => $data['time_study_type'],
      'factory_ids' => $factoryIds,
      'total_rows' => $analysis['total'],
      'created_count' => count($analysis['create']),
      'updated_count' => count($analysis['update']),
      'unchanged_count' => $analysis['unchanged'],
      'failed_count' => count($analysis['failed']),
      'failed_rows' => $analysis['failed'],
      'imported_by_id' => Auth::id(),
    ]);
  }

  /** Bulk insert, which skips model events: created_by_id and timestamps are set explicitly. */
  private static function insertRows(array $rows, int $batchId): void
  {
    $now = (new TimeStudy())->freshTimestampString();

    foreach (array_chunk($rows, self::CHUNK) as $chunk) {
      DB::table('time_studies')->insert(array_map(
        fn ($row) => array_merge($row, ['import_batch_id' => $batchId, 'created_at' => $now, 'updated_at' => $now]),
        $chunk
      ));
    }
  }

  private static function updateRows(array $updates, int $batchId): void
  {
    $now = (new TimeStudy())->freshTimestampString();

    foreach ($updates as $update) {
      DB::table('time_studies')->where('id', $update['id'])->update(array_merge($update['values'], [
        'import_batch_id' => $batchId,
        'updated_by_id' => Auth::id(),
        'updated_at' => $now,
      ]));
    }
  }

  private static function summarise(array $analysis): array
  {
    return [
      'total' => $analysis['total'],
      'created' => count($analysis['create']),
      'updated' => count($analysis['update']),
      'unchanged' => $analysis['unchanged'],
      // Saved, but not counted: these pairs already have enough recorded studies.
      'replaced' => $analysis['replaced'],
      'failed' => $analysis['failed'],
      'unknown_employees' => self::unknown($analysis['failed'], 'unknown_employee', 'employee_no'),
      'unknown_operations' => self::unknown($analysis['failed'], 'unknown_operation', 'operation_code'),
    ];
  }

  /** Each value that could not be matched, once, with the Excel rows that used it. */
  private static function unknown(array $failed, string $reason, string $field): array
  {
    return collect($failed)
      ->filter(fn ($f) => in_array($reason, $f['reasons'], true))
      ->groupBy(fn ($f) => mb_strtoupper($f[$field]))
      ->map(fn ($group) => [$field => $group->first()[$field], 'rows' => $group->pluck('row')->values()->all()])
      ->values()
      ->all();
  }

  private static function failure(array $row, array $problems): array
  {
    $echo = fn ($value) => is_scalar($value) ? (string) $value : null;

    return [
      'row' => $row['row'],
      'employee_no' => $row['employee_no'],
      'operation_code' => $row['operation_code'],
      'efficiency_pct' => $echo($row['efficiency_pct']),
      'as_of_date' => $echo($row['as_of_date']),
      'reasons' => array_keys($problems),
      'error' => implode(' ', $problems),
    ];
  }

  private static function inScope(TimeStudyImportBatch $batch): bool
  {
    if (FactoryContext::isBypassed() || !FactoryContext::isResolved()) {
      return true;
    }

    return array_diff($batch->factory_ids ?? [], FactoryContext::ids()) === [];
  }

  private static function validateUpload(array $input): array
  {
    $validator = Validator::make($input, ImportedEfficiencyValidator::uploadRules());
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }

    // Not validated(): with a `rows.*` rule it would drop the row keys, which are checked one by one.
    return [
      'file_name' => $input['file_name'] ?? null,
      'time_study_type' => $input['time_study_type'],
      'rows' => $input['rows'],
    ];
  }
}

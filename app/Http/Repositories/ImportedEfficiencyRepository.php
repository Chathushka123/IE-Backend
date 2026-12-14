<?php

namespace App\Http\Repositories;

use App\Employee;
use App\Exceptions\ConcurrencyCheckFailedException;
use App\Exceptions\GeneralException;
use App\Http\Validators\ImportedEfficiencyValidator;
use App\Operation;
use App\Support\RequestTimezone;
use App\Support\TimeStudy\ImportedBaseline;
use App\TimeStudy;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * The Imported Efficiencies table: listing and one-at-a-time changes (uploads are in
 * ImportedEfficiencyImportRepository). Deliberately has no createRec/updateRec/deleteRecs, so the generic
 * masterDetails endpoint, which has no administrator check, cannot reach these rules.
 *
 * Every query goes through the TimeStudy model, so factory scoping applies.
 */
class ImportedEfficiencyRepository
{
  private const DEFAULT_PER_PAGE = 25;

  private const ALREADY_IMPORTED = 'This employee already has an imported efficiency for this operation on this date. Edit that row instead.';

  public static function list(array $input): array
  {
    $data = self::validate($input, ImportedEfficiencyValidator::listRules());

    $query = self::imported()
      ->select('time_studies.*')
      ->selectSub(ImportedBaseline::countForOuterRow(), 'recorded_study_count')
      ->with([
        'employee:id,employee_no,first_name,last_name,full_name,factory_id',
        'operation:id,code,description',
        'factory:id,name,code',
      ]);

    if (!empty($data['batch_id'])) {
      $query->where('import_batch_id', $data['batch_id']);
    }

    $term = trim((string) ($data['search'] ?? ''));
    if ($term !== '') {
      $like = '%' . addcslashes($term, '%_\\') . '%';
      $query->where(function ($q) use ($like) {
        $q->whereHas('employee', fn ($e) => $e->where('employee_no', 'like', $like)
          ->orWhere('full_name', 'like', $like)
          ->orWhere('first_name', 'like', $like)
          ->orWhere('last_name', 'like', $like))
          ->orWhereHas('operation', fn ($o) => $o->where('code', 'like', $like)->orWhere('description', 'like', $like));
      });
    }

    $page = $query->orderByDesc('time_studies.id')
      ->paginate($data['per_page'] ?? self::DEFAULT_PER_PAGE, ['*'], 'page', $data['page'] ?? 1);

    return [
      'rows' => collect($page->items())->map(fn ($row) => self::present($row))->all(),
      'total' => $page->total(),
      'page' => $page->currentPage(),
      'per_page' => $page->perPage(),
      'replaced_after_studies' => ImportedBaseline::REPLACED_AFTER_STUDIES,
    ];
  }

  public static function create(array $input): array
  {
    $data = self::validate($input, ImportedEfficiencyValidator::createRules(self::today()));

    // Factory-scoped, so another factory's employee is simply "not found".
    $employee = Employee::find($data['employee_id']);
    if (!$employee) {
      throw new GeneralException('This employee was not found in your selected factories.');
    }
    $operation = Operation::findOrFail($data['operation_id']);
    $key = ImportedBaseline::importKey($employee->id, $operation->id, $data['study_date']);
    self::assertKeyFree($key);

    try {
      $row = TimeStudy::create(array_merge(
        self::rowAttributes($employee, $operation, $data['time_study_type']),
        [
          'study_date' => $data['study_date'],
          'efficiency_pct' => $data['efficiency_pct'],
          'smv' => $data['smv'] ?? null,
          'import_key' => $key,
        ]
      ));
    } catch (QueryException $e) {
      // The unique key caught a second save of the same value that raced past the check above.
      if ($e->getCode() === '23000') {
        throw new GeneralException(self::ALREADY_IMPORTED);
      }
      throw $e;
    }

    return self::find($row->id);
  }

  public static function update($id, array $input): array
  {
    $row = self::imported()->lockForUpdate()->findOrFail($id);
    $data = self::validate($input, ImportedEfficiencyValidator::updateRules(self::today(), $row->time_study_type));

    if (!$row->updated_at->eq(Carbon::parse($data['updated_at']))) {
      throw new ConcurrencyCheckFailedException('TimeStudy');
    }

    $key = ImportedBaseline::importKey($row->employee_id, $row->operation_id, $data['study_date']);
    self::assertKeyFree($key, $row->id);

    $row->update([
      'study_date' => $data['study_date'],
      'efficiency_pct' => $data['efficiency_pct'],
      'time_study_type' => $data['time_study_type'],
      'smv' => $data['smv'] ?? null,
      'import_key' => $key,
      // A hand-corrected value no longer belongs to its upload, so undoing that upload keeps it.
      'import_batch_id' => null,
    ]);

    return self::find($row->id);
  }

  public static function delete($id): array
  {
    $row = self::imported()->findOrFail($id);
    $row->delete();

    return ['id' => (int) $id];
  }

  /**
   * Everything an imported row holds apart from its values. It has no laps, cycle times, template or
   * conductor: nothing was measured here.
   */
  public static function rowAttributes(Employee $employee, Operation $operation, string $timeStudyType): array
  {
    return [
      'source' => ImportedBaseline::SOURCE_IMPORTED,
      'factory_id' => $employee->factory_id,
      'employee_id' => $employee->id,
      'operation_id' => $operation->id,
      // Snapshotted from the operation, as recorded studies do.
      'product_category_id' => $operation->product_category_id,
      'machine_type_id' => $operation->machine_type_id,
      'time_study_type' => $timeStudyType,
      'purpose' => 'perf',
      'status' => 'approved',
      'counts_in_matrix' => true,
      'created_by_id' => Auth::id(),
      'updated_by_id' => Auth::id(),
    ];
  }

  private static function imported()
  {
    return TimeStudy::where('time_studies.source', ImportedBaseline::SOURCE_IMPORTED);
  }

  private static function find(int $id): array
  {
    $row = self::imported()
      ->select('time_studies.*')
      ->selectSub(ImportedBaseline::countForOuterRow(), 'recorded_study_count')
      ->with(['employee', 'operation', 'factory'])
      ->findOrFail($id);

    return self::present($row);
  }

  private static function present(TimeStudy $row): array
  {
    $employee = $row->employee;
    $recorded = (int) $row->recorded_study_count;

    return [
      'id' => $row->id,
      'study_date' => $row->study_date->toDateString(),
      'time_study_type' => $row->time_study_type,
      'efficiency_pct' => (float) $row->efficiency_pct,
      'smv' => $row->smv !== null ? (float) $row->smv : null,
      'import_batch_id' => $row->import_batch_id,
      'recorded_study_count' => $recorded,
      // False once enough recorded studies exist: the value is kept as history only.
      'in_use' => $recorded < ImportedBaseline::REPLACED_AFTER_STUDIES,
      'updated_at' => $row->updated_at,
      'employee' => $employee ? [
        'id' => $employee->id,
        'employee_no' => $employee->employee_no,
        'name' => $employee->full_name ?: trim($employee->first_name . ' ' . $employee->last_name),
      ] : null,
      'operation' => $row->operation ? [
        'id' => $row->operation->id,
        'code' => $row->operation->code,
        'description' => $row->operation->description,
      ] : null,
      'factory' => $row->factory ? ['id' => $row->factory->id, 'name' => $row->factory->name] : null,
    ];
  }

  /** Unscoped on purpose: the unique key covers every factory (an employee may have moved). */
  private static function assertKeyFree(string $key, ?int $exceptId = null): void
  {
    $taken = TimeStudy::withoutGlobalScopes()
      ->where('import_key', $key)
      ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
      ->exists();

    if ($taken) {
      throw new GeneralException(self::ALREADY_IMPORTED);
    }
  }

  private static function today(): string
  {
    return RequestTimezone::todayDate()->toDateString();
  }

  private static function validate(array $input, array $rules): array
  {
    $validator = Validator::make(
      $input,
      $rules,
      ImportedEfficiencyValidator::messages(),
      ImportedEfficiencyValidator::attributes()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }

    return $validator->validated();
  }
}

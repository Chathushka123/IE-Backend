<?php

namespace App\Http\Repositories;

use App\Country;
use App\Employee;
use App\EmployeeFieldChange;
use App\ManagementHierarchy;
use App\Factory;
use App\Department;
use App\Designation;
use App\Shift;
use App\Team;
use App\Support\TeamNames;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Exception;

use App\Http\Validators\EmployeeCommonValidator;
use App\Http\Validators\EmployeeCreateValidator;
use App\Http\Validators\EmployeeUpdateValidator;

class EmployeeRepository
{
  /** Filter keys that map straight onto an equal-named `whereIn` column — see applyExportFilters(). */
  private const EXPORT_WHERE_IN_FILTERS = [
    'gender',
    'marital_status',
    'nationality',
    'religion',
    'country_id',
    'factory_id',
    'management_hierarchy_id',
    'department_id',
    'team_id',
    'shift_id',
    'employment_type',
    'employee_status',
    'reporting_manager_id',
    'employee_category',
  ];

  /** Filter key prefix => column, for the three from/to date-range filters. */
  private const EXPORT_DATE_RANGE_FILTERS = [
    'birthday' => 'birthday',
    'joining_date' => 'joining_date',
    'created_at' => 'created_at',
  ];

  /**
   * Applies every non-empty filter (from the Export/Filter dialog) as an AND
   * condition — an unset/empty filter is simply skipped, not "match nothing".
   * Shared by EmployeesExport (Excel download) and EmployeeController::filter()
   * (the Employees table's "Filter" button) so both stay identical by construction.
   */
  public static function applyExportFilters($query, array $filters): void
  {
    foreach (self::EXPORT_WHERE_IN_FILTERS as $field) {
      $values = $filters[$field] ?? null;
      if (!empty($values)) {
        $query->whereIn($field, (array) $values);
      }
    }

    foreach (self::EXPORT_DATE_RANGE_FILTERS as $filterPrefix => $column) {
      $from = $filters["{$filterPrefix}_from"] ?? null;
      $to = $filters["{$filterPrefix}_to"] ?? null;
      if (!empty($from)) {
        $query->whereDate($column, '>=', $from);
      }
      if (!empty($to)) {
        $query->whereDate($column, '<=', $to);
      }
    }
  }

  /**
   * Employee fields whose changes over time form the "employee journey" —
   * assignments/statuses that can legitimately change after the employee is
   * created, as opposed to fixed identity data (name, NIC, birthday, ...).
   */
  private const TRACKED_FIELDS = [
    'marital_status',
    'factory_id',
    'management_hierarchy_id',
    'department_id',
    'team_id',
    'designation_id',
    'shift_id',
    'employment_type',
    'employee_category',
    'employee_status',
    'reporting_manager_id',
    'group_join_date',
  ];

  /** Foreign-key tracked fields, mapped to the model whose `name` resolves a human-readable label. */
  private const FIELD_LOOKUP_MODELS = [
    'factory_id' => Factory::class,
    'management_hierarchy_id' => ManagementHierarchy::class,
    'department_id' => Department::class,
    'team_id' => Team::class,
    'designation_id' => Designation::class,
    'shift_id' => Shift::class,
  ];

  public static function createRec(array $rec)
  {
    $validator = Validator::make(
      $rec,
      EmployeeCreateValidator::getCreateRules($rec),
      EmployeeCommonValidator::messages()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    Utilities::assertFactoryIdAllowed($rec['factory_id']);
    try {
      $model = Employee::create($rec);
      self::recordFieldChanges($model->id, array_fill_keys(self::TRACKED_FIELDS, null), $model->only(self::TRACKED_FIELDS));
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  public static function updateRec($model_id, array $rec)
  {
    $model = Employee::findOrFail($model_id);

    if (!$model->updated_at->eq(\Carbon\Carbon::parse($rec['updated_at']))) {
      $entity = (new \ReflectionClass($model))->getShortName();
      throw new \App\Exceptions\ConcurrencyCheckFailedException($entity);
    }
    $oldValues = $model->only(self::TRACKED_FIELDS);
    // A shift belongs to one factory, so moving the employee to another factory drops it unless the
    // caller names a shift of the new one. Decided before hydrate(), which would otherwise copy the old
    // shift back in for a payload that doesn't mention it.
    $factoryChanged = isset($rec['factory_id']) && (int) $rec['factory_id'] !== (int) $model->factory_id;
    if ($factoryChanged && !array_key_exists('shift_id', $rec)) {
      $rec['shift_id'] = null;
    }
    Utilities::hydrate($model, $rec);
    $validator = Validator::make(
      $rec,
      EmployeeUpdateValidator::getUpdateRules($model_id, $rec, $model->shift_id),
      EmployeeCommonValidator::messages()
    );
    if ($validator->fails()) {
      Utilities::extractError($validator);
    }
    Utilities::assertFactoryIdAllowed($rec['factory_id']);
    try {
      $model->update($rec);
      self::recordFieldChanges($model->id, $oldValues, $model->only(self::TRACKED_FIELDS));
    } catch (Exception $e) {
      throw new \App\Exceptions\GeneralException($e->getMessage());
    }
    return $model;
  }

  /**
   * Returns the employee's journey — one row per tracked-field value change
   * (including the baseline set at creation), newest first.
   */
  public static function getJourney($employeeId)
  {
    return EmployeeFieldChange::where('employee_id', $employeeId)
      ->orderByDesc('created_at')
      ->orderByDesc('id')
      ->get();
  }

  /**
   * Diffs tracked-field old/new values and inserts one EmployeeFieldChange row
   * per field that actually changed, with a human-readable label snapshot for
   * FK fields so history stays readable even if the referenced record is
   * later renamed or deleted.
   */
  private static function recordFieldChanges($employeeId, array $oldValues, array $newValues)
  {
    $user = Auth::user();
    $now = now();
    $rows = [];

    foreach (self::TRACKED_FIELDS as $field) {
      $old = self::normalizeTrackedValue($oldValues[$field] ?? null);
      $new = self::normalizeTrackedValue($newValues[$field] ?? null);
      if ((string) $old === (string) $new) {
        continue;
      }
      $rows[] = [
        'employee_id' => $employeeId,
        'field' => $field,
        'old_value' => $old !== null ? (string) $old : null,
        'new_value' => $new !== null ? (string) $new : null,
        'old_label' => self::resolveFieldLabel($field, $old),
        'new_label' => self::resolveFieldLabel($field, $new),
        'changed_by_user_id' => $user->id ?? null,
        'changed_by_name' => $user->name ?? null,
        'created_at' => $now,
      ];
    }

    if (!empty($rows)) {
      EmployeeFieldChange::insert($rows);
    }
  }

  /**
   * Date-cast tracked fields (group_join_date) come back as Carbon instances, whose
   * string form carries a "00:00:00" time — reduce them to Y-m-d so the diff and the
   * stored old/new values match what the user actually entered.
   */
  private static function normalizeTrackedValue($value)
  {
    return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
  }

  private static function resolveFieldLabel($field, $value)
  {
    if ($value === null) {
      return null;
    }

    if ($field === 'reporting_manager_id') {
      $manager = Employee::find($value);
      if (!$manager) {
        return null;
      }
      $name = $manager->full_name ?: trim($manager->first_name . ' ' . $manager->last_name);
      return "{$manager->employee_no} – {$name}";
    }

    $modelClass = self::FIELD_LOOKUP_MODELS[$field] ?? null;
    if ($modelClass === null) {
      // Plain enum/string field (marital_status, employment_type, employee_category,
      // employee_status) — the raw value is already human-readable.
      return $value;
    }

    $record = $modelClass::find($value);
    return $record ? $record->name : null;
  }

  public static function createMultipleRecs($master_id, array $recs)
  {
    $ret = [];
    foreach ($recs as $rec) {
      $parent_key = array_search("!PARENT_KEY!", $rec);
      if ($parent_key) {
        $rec[$parent_key] = $master_id;
      }
      $ret[] = self::createRec($rec);
    }

    return $ret;
  }

  public static function updateMultipleRecs($master_id, array $recs)
  {
    $ret = [];
    foreach ($recs as $index => $body) {
      foreach ($body as $child_id => $rec) {
        $parent_key = array_search("!PARENT_KEY!", $rec);
        if ($parent_key) {
          $rec[$parent_key] = $master_id;
        }
        $ret[] = self::updateRec($child_id, $rec);
      }
    }

    return $ret;
  }

  public static function deleteRecs(array $recs)
  {
    Employee::destroy($recs);
  }

  /**
   * Bulk create/update from an Excel import. Rows are matched to an existing employee by
   * identification_no (trimmed + uppercased, same normalization used for comparison
   * elsewhere) — it's required and globally unique, unlike employee_no which is now
   * server-generated (see Employee::boot()) and never present in the uploaded file. Each
   * row is processed in its own transaction so one bad row doesn't affect the rest —
   * failures are collected and returned instead of aborting the whole file.
   */
  public static function importRows($rows)
  {
    $summary = ['total' => 0, 'created' => 0, 'updated' => 0, 'failed' => []];
    $seenIdentificationNos = [];

    foreach ($rows as $index => $row) {
      $rowNumber = Utilities::importRowNumber($row, $index); // the Excel row the frontend sent (blank rows are skipped client-side)
      $summary['total']++;
      $identificationNo = Str::upper(trim((string) ($row['identification_no'] ?? '')));

      try {
        if ($identificationNo === '') {
          throw new Exception('NIC No / Passport No / Driving Licence No is required');
        }

        $rec = self::mapImportRow($row, $identificationNo);

        if (isset($seenIdentificationNos[$identificationNo])) {
          throw new Exception("Duplicate NIC No / Passport No / Driving Licence No '{$identificationNo}' in file (first seen at row {$seenIdentificationNos[$identificationNo]})");
        }
        $seenIdentificationNos[$identificationNo] = $rowNumber;

        $existing = Employee::where('identification_no', $identificationNo)->first();

        DB::beginTransaction();
        if ($existing) {
          self::updateRec($existing->id, array_merge($rec, ['updated_at' => $existing->updated_at]));
          DB::commit();
          $summary['updated']++;
        } else {
          self::createRec($rec);
          DB::commit();
          $summary['created']++;
        }
      } catch (Exception $e) {
        DB::rollBack();
        $summary['failed'][] = [
          'row' => $rowNumber,
          'identification_no' => $identificationNo ?: null,
          'error' => self::unwrapExceptionMessage($e),
        ];
      }
    }

    return $summary;
  }

  /**
   * Builds the create/update payload for one import row. Optional fields are
   * only included when the cell has a value, so a blank cell leaves an
   * existing employee's value untouched on update (Utilities::hydrate fills
   * missing keys) and lets the DB column default apply on create.
   */
  private static function mapImportRow($row, $identificationNo)
  {
    $rec = [
      'identification_no' => $identificationNo,
      'first_name' => trim((string) ($row['first_name'] ?? '')),
      'last_name' => trim((string) ($row['last_name'] ?? '')),
      'management_hierarchy_id' => self::resolveForeignKey(ManagementHierarchy::class, $row['management_hierarchy'] ?? null, 'Management Hierarchy', true),
      'factory_id' => self::resolveForeignKey(Factory::class, $row['factory'] ?? null, 'Factory', true),
    ];

    self::setIfNotNull($rec, 'full_name', self::blankToNull($row['full_name'] ?? null));
    self::setIfNotNull($rec, 'gender', self::blankToNull($row['gender'] ?? null));
    self::setIfNotNull($rec, 'birthday', self::parseImportDate($row['birthday'] ?? null));
    self::setIfNotNull($rec, 'email_address', self::blankToNull($row['email_address'] ?? null));
    self::setIfNotNull($rec, 'contact_no', self::joinContactNo($row['contact_country_code'] ?? null, $row['contact_no'] ?? null));
    self::setIfNotNull($rec, 'marital_status', self::blankToNull($row['marital_status'] ?? null));
    self::setIfNotNull($rec, 'nationality', self::blankToNull($row['nationality'] ?? null));
    self::setIfNotNull($rec, 'religion', self::blankToNull($row['religion'] ?? null));
    self::setIfNotNull($rec, 'epf_no', self::blankToNull($row['epf_no'] ?? null));
    self::setIfNotNull($rec, 'street_name', self::blankToNull($row['street_name'] ?? null));
    self::setIfNotNull($rec, 'house_no', self::blankToNull($row['house_no'] ?? null));
    self::setIfNotNull($rec, 'address_line', self::blankToNull($row['address_line'] ?? null));
    self::setIfNotNull($rec, 'city_or_province', self::blankToNull($row['city_or_province'] ?? null));
    self::setIfNotNull($rec, 'postal_code', self::blankToNull($row['postal_code'] ?? null));
    self::setIfNotNull($rec, 'country_id', self::resolveForeignKey(Country::class, $row['country'] ?? null, 'Country', false));
    self::setIfNotNull($rec, 'department_id', self::resolveForeignKey(Department::class, $row['department'] ?? null, 'Department', false));
    self::setIfNotNull($rec, 'designation_id', self::resolveForeignKey(Designation::class, $row['designation'] ?? null, 'Designation', false));
    self::setIfNotNull($rec, 'employee_category', self::blankToNull($row['employee_category'] ?? null));
    self::setIfNotNull($rec, 'joining_date', self::parseImportDate($row['joining_date'] ?? null));
    self::setIfNotNull($rec, 'group_join_date', self::parseImportDate($row['group_join_date'] ?? null));
    self::setIfNotNull($rec, 'leaving_date', self::parseImportDate($row['leaving_date'] ?? null));
    self::setIfNotNull($rec, 'confirmation_date', self::parseImportDate($row['confirmation_date'] ?? null));
    self::setIfNotNull($rec, 'employment_type', self::blankToNull($row['employment_type'] ?? null));
    self::setIfNotNull($rec, 'reporting_manager_id', self::resolveReportingManager($row['reporting_manager'] ?? null));
    // NOTE: the Excel import-row keys 'production_line'/'base_line' are intentionally left as-is —
    // the frontend's IMPORT_HEADER_MAP still maps them from the "Team"/"Base Team" column headers
    // (see EmployeesExport.php), only the DB-facing $rec output keys and user-facing labels changed
    // to match the renamed team_id/base_team_id columns.
    self::setIfNotNull($rec, 'team_id', TeamNames::resolve($row['production_line'] ?? null, $rec['factory_id'], 'Team'));
    self::setIfNotNull($rec, 'base_team_id', TeamNames::resolve($row['base_line'] ?? null, $rec['factory_id'], 'Base Team'));
    self::setIfNotNull($rec, 'shift_id', self::resolveShift($row['shift'] ?? null, $rec['factory_id']));
    self::setIfNotNull($rec, 'employee_status', self::blankToNull($row['employee_status'] ?? null));

    return $rec;
  }

  private static function setIfNotNull(array &$rec, $key, $value)
  {
    if ($value !== null) {
      $rec[$key] = $value;
    }
  }

  /**
   * Normalizes a raw Excel cell to a trimmed string, or null if blank.
   * Excel stores anything that looks numeric (e.g. a phone number) as an
   * int/float rather than a string, which fails the `string` validation
   * rule downstream unless cast back here.
   */
  private static function blankToNull($value)
  {
    if ($value === null) {
      return null;
    }
    $value = trim(is_string($value) ? $value : (string) $value);
    return $value === '' ? null : $value;
  }

  /**
   * Joins the "Contact Country Code" and "Contact No" import columns into the single
   * stored "<country code>-<number>" contact_no value, mirroring the frontend's
   * splitContactNo()/join in EmployeeFormModal.tsx. Defaults the country code to +94
   * (same default as the manual form) when a number is given without one.
   */
  private static function joinContactNo($countryCode, $number)
  {
    $number = self::blankToNull($number);
    if ($number === null) {
      return null;
    }
    $countryCode = self::blankToNull($countryCode) ?? '+94';
    return "{$countryCode}-{$number}";
  }

  private static function parseImportDate($value)
  {
    $value = self::blankToNull($value);
    if ($value === null) {
      return null;
    }
    if ($value instanceof \DateTimeInterface) {
      return $value->format('Y-m-d');
    }
    if (is_numeric($value)) {
      return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($value)->format('Y-m-d');
    }
    try {
      return \Carbon\Carbon::parse($value)->format('Y-m-d');
    } catch (Exception $e) {
      throw new Exception("Invalid date '{$value}'");
    }
  }

  private static function resolveForeignKey($modelClass, $value, $label, $required)
  {
    $value = self::blankToNull($value);
    if ($value === null) {
      if ($required) {
        throw new Exception("{$label} is required");
      }
      return null;
    }
    $match = $modelClass::whereRaw('LOWER(name) = ?', [Str::lower(trim($value))])->first();
    if (!$match) {
      throw new Exception("{$label} '{$value}' not found");
    }
    return $match->id;
  }

  /**
   * Finds the shift an import cell names within the row's own factory, by code first and then by name.
   * Not resolveForeignKey(): shift codes and names are only unique per factory, so a match across all
   * factories could pick another factory's shift.
   */
  private static function resolveShift($value, $factoryId)
  {
    $value = self::blankToNull($value);
    if ($value === null) {
      return null;
    }
    $needle = Str::lower(trim($value));

    foreach (['code', 'name'] as $column) {
      $match = Shift::where('factory_id', $factoryId)->whereRaw("LOWER({$column}) = ?", [$needle])->first();
      if ($match) {
        return $match->id;
      }
    }

    throw new Exception("Shift '{$value}' not found in the employee's factory");
  }

  private static function resolveReportingManager($value)
  {
    $value = self::blankToNull($value);
    if ($value === null) {
      return null;
    }
    $value = trim($value);

    $byNo = Employee::where('employee_no', $value)->first();
    if ($byNo) {
      return $byNo->id;
    }

    $byName = Employee::whereRaw('LOWER(full_name) = ?', [Str::lower($value)])->get();
    if ($byName->count() === 1) {
      return $byName->first()->id;
    }
    if ($byName->count() > 1) {
      throw new Exception("Reporting Manager '{$value}' matches multiple employees — use the employee number instead");
    }

    throw new Exception("Reporting Manager '{$value}' not found");
  }

  private static function unwrapExceptionMessage(Exception $e)
  {
    $decoded = json_decode($e->getMessage(), true);
    if (is_array($decoded) && !empty($decoded['err']) && is_array($decoded['err'])) {
      return implode(' ', array_filter($decoded['err']));
    }
    return $e->getMessage();
  }
}

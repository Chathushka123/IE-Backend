<?php

namespace Tests\Feature;

use App\Exports\EfficiencyTemplateExport;
use App\Exports\OperationsExport;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\ProductFamilies;
use Tests\TestCase;

class ImportedEfficiencyApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/importedEfficiencies';

    private int $factoryId;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factoryId = $this->factory();
        $this->headers = $this->userHeaders('Admin', [$this->factoryId]);
    }

    // ---------------------------------------------------------------
    // Fixtures (query builder: model boot() hooks need an authenticated user)
    // ---------------------------------------------------------------

    private function unique(): string
    {
        return strtoupper(substr(md5(uniqid('', true)), 0, 8));
    }

    private function row(string $table, array $values): int
    {
        return DB::table($table)->insertGetId(array_merge($values, ['created_at' => now(), 'updated_at' => now()]));
    }

    private function factory(): int
    {
        $u = $this->unique();

        return $this->row('factories', ['name' => 'Plant '.$u, 'code' => 'PL'.$u, 'is_active' => true]);
    }

    private function userHeaders(string $roleCode, array $factoryIds): array
    {
        $roleId = DB::table('roles')->where('role_code', $roleCode)->value('id')
            ?? $this->row('roles', ['role_code' => $roleCode, 'description' => $roleCode]);
        $userId = $this->row('users', [
            'name' => $roleCode.' User', 'email' => 'u-'.uniqid().'@example.com', 'password' => bcrypt('Password1'),
            'role_id' => $roleId, 'is_active' => true, 'common_user_state' => 0,
        ]);
        foreach ($factoryIds as $factoryId) {
            $this->row('factory_user', ['factory_id' => $factoryId, 'user_id' => $userId]);
        }

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser(User::withoutGlobalScopes()->find($userId)), 'X-Factory-Ids' => implode(',', $factoryIds)];
    }

    /** @return array{id:int, employee_no:string} */
    private function employee(?int $factoryId = null): array
    {
        $u = $this->unique();
        $hierarchyId = $this->row('management_hierarchies', ['name' => 'Operator '.$u, 'seq_no' => 1]);
        $id = $this->row('employees', [
            'employee_no' => 'EMP-'.$u, 'identification_no' => 'NIC-'.$u, 'first_name' => 'Jane', 'last_name' => 'Doe',
            'management_hierarchy_id' => $hierarchyId, 'factory_id' => $factoryId ?? $this->factoryId, 'employee_status' => 'Active',
        ]);

        return ['id' => $id, 'employee_no' => 'EMP-'.$u];
    }

    /** @return array{id:int, code:string, base_code:string, product_category_id:int, machine_type_id:int} */
    private function operation(): array
    {
        $u = $this->unique();
        $baseCategoryId = $this->row('base_operation_categories', ['name' => 'Cat '.$u]);
        $baseOperationId = $this->row('base_operations', ['name' => 'Base '.$u, 'code' => 'BO'.$u, 'base_operation_category_id' => $baseCategoryId]);
        $gradeId = $this->row('operation_grades', ['name' => 'Grade '.$u, 'code' => 'OG'.$u]);
        $groupId = $this->row('product_groups', ['name' => 'Group '.$u, 'code' => 'PG'.$u]);
        $categoryId = $this->row('product_categories', ['name' => 'Category '.$u, 'code' => 'PC'.$u, ...ProductFamilies::placement($groupId)]);
        $machineCategoryId = $this->row('machine_categories', ['name' => 'MC '.$u]);
        $machineId = $this->row('machine_types', ['name' => 'Machine '.$u, 'code' => 'MT'.$u, 'machine_category_id' => $machineCategoryId]);
        $id = $this->row('operations', [
            'code' => 'OP'.$u, 'description' => 'Operation '.$u, 'base_operation_id' => $baseOperationId, 'grade_id' => $gradeId,
            'product_category_id' => $categoryId, 'machine_type_id' => $machineId, 'is_active' => true,
        ]);

        return ['id' => $id, 'code' => 'OP'.$u, 'base_code' => 'BO'.$u, 'product_category_id' => $categoryId, 'machine_type_id' => $machineId];
    }

    private function recordedStudy(array $employee, array $operation, float $efficiency, array $overrides = []): int
    {
        return $this->row('time_studies', array_merge([
            'factory_id' => $this->factoryId, 'study_date' => '2026-02-01', 'time_study_type' => 'time_study',
            'operation_id' => $operation['id'], 'employee_id' => $employee['id'], 'efficiency_pct' => $efficiency,
        ], $overrides));
    }

    private function sheetRow(array $employee, array $operation, $efficiency = 75, array $overrides = []): array
    {
        return array_merge([
            '_row' => 2, 'employee_no' => $employee['employee_no'], 'operation_code' => $operation['code'],
            'efficiency_pct' => $efficiency, 'as_of_date' => '2026-01-15', 'smv' => null,
        ], $overrides);
    }

    private function upload(array $rows, string $action = 'import', ?array $headers = null)
    {
        return $this->postJson(self::BASE.'/'.$action, [
            'file_name' => 'eff.xlsx', 'time_study_type' => 'time_study', 'rows' => $rows,
        ], $headers ?? $this->headers);
    }

    private function manualPayload(array $employee, array $operation, array $overrides = []): array
    {
        return array_merge([
            'employee_id' => $employee['id'], 'operation_id' => $operation['id'], 'efficiency_pct' => 70,
            'study_date' => '2026-01-10', 'time_study_type' => 'time_study',
        ], $overrides);
    }

    private function matrixCell(array $employee, array $operation): ?array
    {
        $cells = $this->getJson('/api/v1/timeStudies/skillMatrix', $this->headers)->assertOk()->json('data.cells');

        return collect($cells)->first(fn ($c) => $c['employee_id'] === $employee['id'] && $c['operation_id'] === $operation['id']);
    }

    // ---------------------------------------------------------------
    // Access
    // ---------------------------------------------------------------

    public function testRequiresAuthentication()
    {
        $this->getJson(self::BASE)->assertStatus(401);
    }

    public function testEveryEndpointIsForAdministratorsOnly()
    {
        $headers = $this->userHeaders('Analyst', [$this->factoryId]);

        $this->getJson(self::BASE, $headers)->assertStatus(403);
        $this->postJson(self::BASE, [], $headers)->assertStatus(403);
        $this->putJson(self::BASE.'/1', [], $headers)->assertStatus(403);
        $this->deleteJson(self::BASE.'/1', [], $headers)->assertStatus(403);
        $this->postJson(self::BASE.'/preview', [], $headers)->assertStatus(403);
        $this->postJson(self::BASE.'/import', [], $headers)->assertStatus(403);
        $this->getJson(self::BASE.'/batches', $headers)->assertStatus(403);
        $this->deleteJson(self::BASE.'/batches/1', [], $headers)->assertStatus(403);
        $this->getJson(self::BASE.'/template', $headers)->assertStatus(403);
    }

    public function testTheScreenIsSeededForAdministratorsOnly()
    {
        $screenId = DB::table('screens')->where('screen_code', 'ts/imported-efficiencies')->value('id');

        $this->assertNotNull($screenId);
        $this->assertSame(0, DB::table('permissions')->join('roles', 'roles.id', '=', 'permissions.role_id')
            ->where('screen_id', $screenId)->where('role_code', '!=', 'Admin')->whereNotNull('grant')->count());
    }

    // ---------------------------------------------------------------
    // Upload
    // ---------------------------------------------------------------

    public function testPreviewSavesNothing()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];

        $this->upload([$this->sheetRow($employee, $operation)], 'preview')
            ->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.total', 1);

        $this->assertSame(0, DB::table('time_studies')->count());
        $this->assertSame(0, DB::table('time_study_import_batches')->count());
    }

    public function testImportSavesAnImportedRowWithoutInventingMeasurements()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];

        $batchId = $this->upload([$this->sheetRow($employee, $operation, 75.5)])
            ->assertOk()->assertJsonPath('data.created', 1)->json('data.batch_id');

        $saved = DB::table('time_studies')->first();
        $this->assertSame('imported', $saved->source);
        $this->assertEquals($batchId, $saved->import_batch_id);
        $this->assertEquals($this->factoryId, $saved->factory_id);
        $this->assertSame('2026-01-15', $saved->study_date);
        $this->assertEquals(75.5, $saved->efficiency_pct);
        $this->assertEquals($operation['product_category_id'], $saved->product_category_id);
        $this->assertEquals($operation['machine_type_id'], $saved->machine_type_id);
        $this->assertSame('approved', $saved->status);
        $this->assertEquals(1, $saved->counts_in_matrix);
        $this->assertNull($saved->avg_cycle_ms);
        $this->assertNull($saved->smv);
        $this->assertNull($saved->template_version_id);
        $this->assertNull($saved->conducted_by_id);
        $this->assertNotNull($saved->created_by_id);
        $this->assertSame(0, DB::table('time_study_laps')->count());
    }

    public function testMatchingIgnoresCaseAndSurroundingSpaces()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];

        $this->upload([$this->sheetRow($employee, $operation, 60, [
            'employee_no' => ' '.strtolower($employee['employee_no']).' ', 'operation_code' => strtolower($operation['code']),
        ])])->assertOk()->assertJsonPath('data.created', 1);
    }

    public function testUnknownEmployeesAndOperationsAreReportedAndTheRestSaved()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $unknown = ['employee_no' => 'EMP-NOPE'];

        $response = $this->upload([
            $this->sheetRow($employee, $operation, 75, ['_row' => 2]),
            $this->sheetRow($unknown, $operation, 75, ['_row' => 3]),
            $this->sheetRow($unknown, $operation, 75, ['_row' => 4, 'as_of_date' => '2026-01-16']),
            // The base operation code is not an Operation Code.
            $this->sheetRow($employee, ['code' => $operation['base_code']], 75, ['_row' => 5]),
        ])->assertOk();

        $response->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.unknown_employees', [['employee_no' => 'EMP-NOPE', 'rows' => [3, 4]]])
            ->assertJsonPath('data.unknown_operations', [['operation_code' => $operation['base_code'], 'rows' => [5]]]);
        $this->assertSame([3, 4, 5], array_column($response->json('data.failed'), 'row'));
        $this->assertSame(1, DB::table('time_studies')->count());

        // The report stays available on the upload afterwards.
        $this->getJson(self::BASE.'/batches', $this->headers)->assertOk()
            ->assertJsonPath('data.0.failed_count', 3)->assertJsonCount(3, 'data.0.failed_rows');
    }

    public function testAnEmployeeOfAnUnselectedFactoryIsNotFound()
    {
        $other = $this->employee($this->factory());

        $this->upload([$this->sheetRow($other, $this->operation())])
            ->assertOk()->assertJsonPath('data.created', 0)->assertJsonPath('data.batch_id', null)
            ->assertJsonPath('data.unknown_employees.0.employee_no', $other['employee_no']);
    }

    /** @dataProvider badValues */
    public function testBadValuesAreRejectedPerRow(array $override, string $expected)
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];

        $response = $this->upload([$this->sheetRow($employee, $operation, 75, $override)])->assertOk();

        $response->assertJsonPath('data.created', 0)->assertJsonPath('data.failed.0.reasons', ['invalid']);
        $this->assertStringContainsString($expected, $response->json('data.failed.0.error'));
    }

    public static function badValues(): array
    {
        return [
            'fraction' => [['efficiency_pct' => 0.75], 'Enter 75% as 75'],
            'at the fraction ceiling' => [['efficiency_pct' => 2], 'more than 2'],
            'too high' => [['efficiency_pct' => 200.01], 'more than 200'],
            'not a number' => [['efficiency_pct' => 'good'], 'number'],
            'missing efficiency' => [['efficiency_pct' => null], 'required'],
            'future date' => [['as_of_date' => '2999-01-01'], 'future'],
            'bad date' => [['as_of_date' => '15/01/2026'], 'As Of Date'],
            'zero smv' => [['smv' => 0], 'SMV'],
            'missing employee' => [['employee_no' => '  '], 'Employee No'],
            'missing operation' => [['operation_code' => null], 'Operation Code'],
        ];
    }

    public function testBoundaryValuesAreAccepted()
    {
        $employee = $this->employee();

        $this->upload([
            $this->sheetRow($employee, $this->operation(), 2.01, ['_row' => 2]),
            $this->sheetRow($employee, $this->operation(), 200, ['_row' => 3]),
        ])->assertOk()->assertJsonPath('data.created', 2);
    }

    public function testTheSameRowTwiceInOneFileIsSavedOnce()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];

        $this->upload([
            $this->sheetRow($employee, $operation, 75, ['_row' => 2]),
            $this->sheetRow($employee, $operation, 80, ['_row' => 3]),
        ])->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.failed.0.reasons', ['duplicate']);
    }

    public function testUploadingAgainUpdatesInsteadOfDuplicating()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $this->upload([$this->sheetRow($employee, $operation, 75, ['smv' => 0.5])])->assertOk();

        $this->upload([$this->sheetRow($employee, $operation, 75)])
            ->assertOk()->assertJsonPath('data.unchanged', 1)->assertJsonPath('data.batch_id', null);

        $second = $this->upload([$this->sheetRow($employee, $operation, 82)])
            ->assertOk()->assertJsonPath('data.updated', 1)->json('data.batch_id');

        $this->assertSame(1, DB::table('time_studies')->count());
        $saved = DB::table('time_studies')->first();
        $this->assertEquals(82, $saved->efficiency_pct);
        $this->assertEquals(0.5, $saved->smv, 'a blank SMV cell keeps the stored SMV');
        $this->assertEquals($second, $saved->import_batch_id);
    }

    public function testAnotherDateIsASeparateValue()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $this->upload([$this->sheetRow($employee, $operation, 70)])->assertOk();

        $this->upload([$this->sheetRow($employee, $operation, 80, ['as_of_date' => '2026-01-16'])])->assertOk();

        $this->assertSame(2, DB::table('time_studies')->count());
        $this->assertEquals(75.0, $this->matrixCell($employee, $operation)['avg_efficiency']);
    }

    public function testTheRequestItselfIsValidated()
    {
        $this->postJson(self::BASE.'/import', ['rows' => []], $this->headers)->assertStatus(400);
        $this->postJson(self::BASE.'/import', ['time_study_type' => 'other', 'rows' => [['x' => 1]]], $this->headers)->assertStatus(400);
    }

    public function testOnlyTypesThatCountInTheSkillMatrixCanBeImported()
    {
        $rows = [$this->sheetRow($this->employee(), $this->operation())];

        foreach (['tc_operation', 'yamazumi_study', 'interview_training'] as $type) {
            $this->postJson(self::BASE.'/import', ['time_study_type' => $type, 'rows' => $rows], $this->headers)->assertStatus(400);
        }
        $this->assertSame(0, DB::table('time_studies')->count());
        $this->postJson(self::BASE.'/import', ['time_study_type' => 'skill_dev_capacity_study', 'rows' => $rows], $this->headers)
            ->assertOk()->assertJsonPath('data.created', 1);
    }

    // ---------------------------------------------------------------
    // Undo
    // ---------------------------------------------------------------

    public function testUndoingAnUploadRemovesItsRowsOnly()
    {
        $employee = $this->employee();
        $keep = $this->operation();
        $drop = $this->operation();
        $this->upload([$this->sheetRow($employee, $keep)])->assertOk();
        $batchId = $this->upload([$this->sheetRow($employee, $drop)])->json('data.batch_id');
        $this->recordedStudy($employee, $drop, 50);

        $this->deleteJson(self::BASE."/batches/$batchId", [], $this->headers)
            ->assertOk()->assertJsonPath('data.removed_count', 1);

        $this->assertSame(2, DB::table('time_studies')->count());
        $this->assertNotNull(DB::table('time_study_import_batches')->where('id', $batchId)->value('reverted_at'));
        $this->deleteJson(self::BASE."/batches/$batchId", [], $this->headers)->assertStatus(400);
    }

    public function testAHandEditedRowSurvivesUndo()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $batchId = $this->upload([$this->sheetRow($employee, $operation)])->json('data.batch_id');
        $row = $this->getJson(self::BASE, $this->headers)->json('data.rows.0');

        $this->putJson(self::BASE.'/'.$row['id'], $this->manualPayload($employee, $operation, ['updated_at' => $row['updated_at']]), $this->headers)->assertOk();

        $this->deleteJson(self::BASE."/batches/$batchId", [], $this->headers)->assertOk()->assertJsonPath('data.removed_count', 0);
        $this->assertSame(1, DB::table('time_studies')->count());
    }

    public function testAnUploadForAnotherFactoryCannotBeSeenOrUndone()
    {
        // Saved directly: a test process keeps the first user it authenticates, so only the outsider
        // makes requests here.
        $employee = $this->employee();
        $operation = $this->operation();
        $batchId = $this->row('time_study_import_batches', [
            'time_study_type' => 'time_study', 'factory_ids' => json_encode([$this->factoryId]),
            'imported_by_id' => DB::table('users')->value('id'),
        ]);
        $this->recordedStudy($employee, $operation, 70, ['source' => 'imported', 'import_batch_id' => $batchId]);
        $outsider = $this->userHeaders('Admin', [$this->factory()]);

        $this->getJson(self::BASE.'/batches', $outsider)->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson(self::BASE."/batches/$batchId", [], $outsider)->assertStatus(400);
        $this->getJson(self::BASE, $outsider)->assertOk()->assertJsonPath('data.total', 0);
        $this->assertSame(1, DB::table('time_studies')->count());
    }

    // ---------------------------------------------------------------
    // Table: add, edit, delete, list
    // ---------------------------------------------------------------

    public function testAddingOneRow()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];

        $this->postJson(self::BASE, $this->manualPayload($employee, $operation, ['smv' => 0.4]), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.employee.employee_no', $employee['employee_no'])
            ->assertJsonPath('data.operation.code', $operation['code'])
            ->assertJsonPath('data.in_use', true)
            ->assertJsonPath('data.study_date', '2026-01-10');

        $this->postJson(self::BASE, $this->manualPayload($employee, $operation), $this->headers)
            ->assertStatus(400)->assertJsonPath('message', fn ($m) => str_contains($m, 'already has an imported efficiency'));
    }

    public function testAddingForAnotherFactorysEmployeeIsRefused()
    {
        $this->postJson(self::BASE, $this->manualPayload($this->employee($this->factory()), $this->operation()), $this->headers)
            ->assertStatus(400);
        $this->assertSame(0, DB::table('time_studies')->count());
    }

    public function testEditingChecksForConcurrentChanges()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $row = $this->postJson(self::BASE, $this->manualPayload($employee, $operation), $this->headers)->json('data');

        $this->putJson(self::BASE.'/'.$row['id'], $this->manualPayload($employee, $operation, ['updated_at' => '2020-01-01T00:00:00Z']), $this->headers)
            ->assertStatus(400);

        $this->putJson(self::BASE.'/'.$row['id'], $this->manualPayload($employee, $operation, ['efficiency_pct' => 91, 'updated_at' => $row['updated_at']]), $this->headers)
            ->assertOk()->assertJsonPath('data.efficiency_pct', 91);
    }

    public function testDeletingRemovesAnImportedRowButNeverARecordedStudy()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $recorded = $this->recordedStudy($employee, $operation, 55);
        $imported = $this->postJson(self::BASE, $this->manualPayload($employee, $operation), $this->headers)->json('data.id');

        $this->deleteJson(self::BASE."/$recorded", [], $this->headers)->assertStatus(404);
        $this->deleteJson(self::BASE."/$imported", [], $this->headers)->assertOk();

        $this->assertSame([$recorded], DB::table('time_studies')->pluck('id')->all());
    }

    public function testTheListSearchesAndPaginates()
    {
        $operation = $this->operation();
        $first = $this->employee();
        $second = $this->employee();
        $this->recordedStudy($first, $operation, 55);
        $this->upload([$this->sheetRow($first, $operation, 70, ['_row' => 2]), $this->sheetRow($second, $operation, 80, ['_row' => 3])]);

        $this->getJson(self::BASE.'?per_page=1', $this->headers)->assertOk()->assertJsonPath('data.total', 2)->assertJsonCount(1, 'data.rows');
        $this->getJson(self::BASE.'?search='.$first['employee_no'], $this->headers)
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.recorded_study_count', 1);
        $this->getJson(self::BASE.'?per_page=101', $this->headers)->assertStatus(400);
    }

    // ---------------------------------------------------------------
    // How imported values feed the rest of the system
    // ---------------------------------------------------------------

    public function testImportedValuesCountUntilThreeRecordedStudiesExist()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $this->upload([$this->sheetRow($employee, $operation, 80)]);
        $this->assertEquals(80.0, $this->matrixCell($employee, $operation)['avg_efficiency']);

        $this->recordedStudy($employee, $operation, 50);
        $this->recordedStudy($employee, $operation, 50);
        $cell = $this->matrixCell($employee, $operation);
        $this->assertEquals(60.0, $cell['avg_efficiency']);
        $this->assertSame(3, $cell['study_count']);

        $this->recordedStudy($employee, $operation, 50);
        $cell = $this->matrixCell($employee, $operation);
        $this->assertEquals(50.0, $cell['avg_efficiency']);
        $this->assertSame(3, $cell['study_count']);
        $this->getJson(self::BASE, $this->headers)->assertJsonPath('data.rows.0.in_use', false);
    }

    public function testStudiesThatDoNotCountDoNotReplaceImportedValues()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $this->upload([$this->sheetRow($employee, $operation, 80)]);
        $this->recordedStudy($employee, $operation, 50, ['status' => 'rejected']);
        $this->recordedStudy($employee, $operation, 50, ['status' => 'needs_review']);
        $this->recordedStudy($employee, $operation, 50, ['counts_in_matrix' => false]);
        $this->recordedStudy($employee, $operation, 50);
        $this->recordedStudy($employee, $operation, 50);

        $this->assertEquals(60.0, $this->matrixCell($employee, $operation)['avg_efficiency']);
    }

    public function testInsightsAndCellDetailUseImportedValues()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $this->upload([$this->sheetRow($employee, $operation, 80)]);

        $this->postJson('/api/v1/skillMatrixInsights/recalculate', [], $this->headers)->assertOk();

        $this->assertEquals(80, DB::table('skill_matrix_calculation_cells')->value('selected_efficiency'));
        $this->getJson("/api/v1/skillMatrixInsights/cell?employee_id={$employee['id']}&operation_id={$operation['id']}", $this->headers)
            ->assertOk()->assertJsonPath('data.studies.0.source', 'imported');
        $this->getJson("/api/v1/timeStudies/skillMatrix/cell?employee_id={$employee['id']}&operation_id={$operation['id']}", $this->headers)
            ->assertOk()->assertJsonPath('data.studies.0.source', 'imported');
    }

    public function testReportsLeaveImportedValuesOut()
    {
        [$employee, $operation] = [$this->employee(), $this->operation()];
        $this->upload([$this->sheetRow($employee, $operation, 80)]);
        $this->recordedStudy($employee, $operation, 50);

        $this->getJson('/api/v1/timeStudies/dashboard', $this->headers)->assertOk()
            ->assertJsonPath('data.kpis.total_studies', 1)
            ->assertJsonPath('data.kpis.avg_efficiency_pct', 50);
    }

    // ---------------------------------------------------------------
    // Excel downloads
    // ---------------------------------------------------------------

    private function workbook($export)
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, Excel::raw($export, ExcelFormat::XLSX));
        $book = IOFactory::createReader('Xlsx')->load($path);
        unlink($path);

        return $book;
    }

    public function testTheTemplateHoldsAnInputSheetAndBothLookupLists()
    {
        $mine = $this->employee();
        $other = $this->employee($this->factory());
        $operation = $this->operation();

        $response = $this->get(self::BASE.'/template', $this->headers)->assertOk();
        $this->assertStringContainsString('.xlsx', $response->headers->get('content-disposition'));

        // Inside the request above the factory scope was applied; apply it again for the direct export.
        \App\Support\FactoryContext::set([$this->factoryId]);
        $book = $this->workbook(new EfficiencyTemplateExport());
        \App\Support\FactoryContext::reset();

        $this->assertSame(['Efficiencies', 'Employees', 'Operations'], $book->getSheetNames());
        $input = $book->getSheet(0);
        $this->assertSame(['Employee No', 'Operation Code', 'Efficiency %', 'As Of Date', 'SMV'], $input->toArray()[0]);
        $this->assertSame(1, $input->getHighestDataRow());
        // The code columns are formatted as text as a whole, so rows typed later keep leading zeros.
        foreach (['A', 'B'] as $column) {
            $style = $book->getCellXfByIndex($input->getColumnDimension($column)->getXfIndex());
            $this->assertSame('@', $style->getNumberFormat()->getFormatCode());
        }

        $employees = $book->getSheetByName('Employees')->toArray();
        $this->assertContains($mine['employee_no'], array_column($employees, 3));
        $this->assertNotContains($other['employee_no'], array_column($employees, 3));

        $operations = collect($book->getSheetByName('Operations')->toArray());
        $this->assertSame(['Operation Description', 'Operation Code'], array_slice($operations->first(), 0, 2));
        $this->assertContains($operation['code'], $operations->pluck(1)->all());
    }

    public function testTheOperationsDownloadLabelsTheOperationCodeColumn()
    {
        $operation = $this->operation();
        $export = new OperationsExport();
        $record = array_combine($export->headings(), $export->map($export->collection()->first()));

        $this->assertSame($operation['code'], $record['Operation Code']);
        $this->assertSame($operation['base_code'], $record['Base Operation Code']);
    }
}

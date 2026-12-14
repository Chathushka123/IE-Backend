<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Repositories\TimeStudyRepository;
use App\Http\Repositories\TimeStudyReviewRepository;
use App\Http\Repositories\TimeStudyCycleReportRepository;
use App\Http\Repositories\TimeStudyCycleRepository;
use App\Http\Repositories\TimeStudyLineTimingRepository;
use App\Http\Repositories\TimeStudySkillProgressRepository;
use App\Http\Repositories\TimeStudySmvSessionRepository;
use App\Http\Repositories\OperationSmvRepository;
use App\Http\Repositories\TimeStudyDashboardRepository;
use App\Http\Repositories\SkillMatrixRepository;
use App\Exports\TimeStudyMultiSheetExport;
use App\TimeStudy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Exception;

class TimeStudyController extends Controller
{
    private function withRelations()
    {
        return [
            'factory',
            'operation.baseOperation',
            'operation.productCategory',
            'operation.machineType',
            'style',
            'employee.department',
            'team:id,name,code',
            // Column-restricted: never serialize password/token fields.
            'conductedBy:id,name,email',
            'productCategory',
            'machineType',
            'templateVersion.template',
            // Column-restricted like conductedBy: never serialize password/token fields.
            'reviewedBy:id,name,email',
            'baseSkills',
            'laps',
            'downtimes.reason',
        ];
    }

    public function index()
    {
        try {
            $records = TimeStudy::with($this->withRelations())
                ->orderByDesc('id')
                ->paginate(20);

            return response()->json(['status' => 'success', 'data' => $records], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function show($id)
    {
        try {
            $record = TimeStudy::with($this->withRelations())->findOrFail($id);

            return response()->json(['status' => 'success', 'data' => $record], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function getByOperator($employeeId)
    {
        try {
            $records = TimeStudy::with($this->withRelations())
                ->where('employee_id', $employeeId)
                ->orderByDesc('study_date')
                ->get();

            return response()->json(['status' => 'success', 'data' => $records], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function getByOperation($operationId)
    {
        try {
            $records = TimeStudy::with($this->withRelations())
                ->where('operation_id', $operationId)
                ->orderByDesc('study_date')
                ->get();

            return response()->json(['status' => 'success', 'data' => $records], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function export(Request $request)
    {
        return Excel::download(
            new TimeStudyMultiSheetExport($request->query()),
            'TimeStudies_' . date('Y_m_d_His') . '.xlsx',
            ExcelFormat::XLSX
        );
    }

    public function dashboard(Request $request)
    {
        try {
            $data = TimeStudyDashboardRepository::getDashboardData($request->query());

            return response()->json(['status' => 'success', 'data' => $data], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    /** Combined cycles: whole-cycle efficiency, switch time, and cycle versus single-operation performance. */
    public function cycleReport(Request $request)
    {
        try {
            return response()->json(['status' => 'success', 'data' => TimeStudyCycleReportRepository::report($request->query())], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    /** Line reports of one style (Yamazumi, QCO capacity): average observed time per operator and operation. */
    public function lineTimings(Request $request)
    {
        try {
            return response()->json(['status' => 'success', 'data' => TimeStudyLineTimingRepository::report($request->query())], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    /** Skill development: each operator's progress on each operation from one study day to the next. */
    public function skillProgress(Request $request)
    {
        try {
            return response()->json(['status' => 'success', 'data' => TimeStudySkillProgressRepository::report($request->query())], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function skillMatrix(Request $request)
    {
        try {
            $data = SkillMatrixRepository::getMatrix($request->query());

            return response()->json(['status' => 'success', 'data' => $data], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function skillMatrixCell(Request $request)
    {
        try {
            $data = SkillMatrixRepository::getCellDetail($request->query());

            return response()->json(['status' => 'success', 'data' => $data], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function review(Request $request, $id)
    {
        try {
            $record = TimeStudyReviewRepository::decide((int) $id, $request->input('decision'), $request->input('note'));

            return response()->json([
                'status' => 'success',
                'data'   => $record->load($this->withRelations()),
            ], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function storeSmvSession(Request $request)
    {
        try {
            DB::beginTransaction();
            $result = TimeStudySmvSessionRepository::create($request->all());
            DB::commit();

            return response()->json(['status' => 'success', 'data' => $result], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    /** A combined cycle: one operator on several operations in one pass, saved as one study per operation. */
    public function storeCycle(Request $request)
    {
        try {
            DB::beginTransaction();
            $result = TimeStudyCycleRepository::create($request->all());
            DB::commit();

            return response()->json(['status' => 'success', 'data' => $result], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function smvProposal($id)
    {
        try {
            return response()->json(['status' => 'success', 'data' => OperationSmvRepository::proposal((int) $id)], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function applySmv(Request $request, $id)
    {
        try {
            return response()->json(['status' => 'success', 'data' => OperationSmvRepository::apply((int) $id, $request->input('target'))], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function store(Request $request)
    {
        try {
            DB::beginTransaction();
            $record = TimeStudyRepository::createRec($request->all());
            DB::commit();

            return response()->json([
                'status' => 'success',
                'data'   => $record->load($this->withRelations()),
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }
}

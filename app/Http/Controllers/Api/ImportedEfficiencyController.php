<?php

namespace App\Http\Controllers\Api;

use App\Exports\EfficiencyTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Repositories\ImportedEfficiencyImportRepository;
use App\Http\Repositories\ImportedEfficiencyRepository;
use Closure;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/** Efficiencies calculated before the customer used this system. Routes are administrator-only. */
class ImportedEfficiencyController extends Controller
{
    public function index(Request $request)
    {
        return $this->respond(fn () => ImportedEfficiencyRepository::list($request->query()));
    }

    public function store(Request $request)
    {
        return $this->respond(fn () => ImportedEfficiencyRepository::create($request->all()));
    }

    public function update(Request $request, $id)
    {
        return $this->respond(fn () => ImportedEfficiencyRepository::update($id, $request->all()));
    }

    public function destroy($id)
    {
        return $this->respond(fn () => ImportedEfficiencyRepository::delete($id));
    }

    /** The upload workbook, with the employee and operation lists to look codes up in. */
    public function template()
    {
        return Excel::download(new EfficiencyTemplateExport(), 'EfficiencyUpload_' . date('Y_m_d_H_i_s') . '.xlsx');
    }

    /** The sheet is parsed client-side into row objects; this reports what an upload would do. */
    public function preview(Request $request)
    {
        return $this->respond(fn () => ImportedEfficiencyImportRepository::preview($request->all()));
    }

    public function import(Request $request)
    {
        return $this->respond(fn () => ImportedEfficiencyImportRepository::import($request->all()));
    }

    public function batches()
    {
        return $this->respond(fn () => ImportedEfficiencyImportRepository::batches());
    }

    public function revertBatch($id)
    {
        return $this->respond(fn () => ImportedEfficiencyImportRepository::revert($id));
    }

    /** Runs the action in a transaction and wraps it in the app's response envelope. */
    private function respond(Closure $action)
    {
        try {
            return response()->json(['status' => 'success', 'data' => DB::transaction($action)], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => 'error', 'message' => 'This record no longer exists. Refresh the page.'], 404);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }
}

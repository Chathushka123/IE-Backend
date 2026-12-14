<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Repositories\OperationSkillRepository;
use App\Operation;
use App\OperationSkill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Exception;

class OperationSkillController extends Controller
{
    public function index()
    {
        try {
            $records = OperationSkill::with('operation', 'baseSkill')
                ->orderBy('operation_id')
                ->get();
            return response()->json(['status' => 'success', 'data' => $records], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function show($id)
    {
        try {
            $record = OperationSkill::with('operation', 'baseSkill')->findOrFail($id);
            return response()->json(['status' => 'success', 'data' => $record], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function getByOperation($operationId)
    {
        try {
            $records = OperationSkill::with('baseSkill')
                ->where('operation_id', $operationId)
                ->get();
            return response()->json(['status' => 'success', 'data' => $records], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function getBySkill($skillId)
    {
        try {
            $records = OperationSkill::with('operation')
                ->where('base_skill_id', $skillId)
                ->get();
            return response()->json(['status' => 'success', 'data' => $records], 200);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function store(Request $request)
    {
        try {
            DB::beginTransaction();
            $record = OperationSkillRepository::createRec($request->all());
            DB::commit();
            return response()->json(['status' => 'success', 'data' => $record->load('operation', 'baseSkill')], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function copyFromBaseOperation($operationId)
    {
        try {
            DB::beginTransaction();
            $added = OperationSkillRepository::copyFromBaseOperation(Operation::findOrFail($operationId));
            DB::commit();
            return response()->json(['status' => 'success', 'data' => ['added' => $added]], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            DB::beginTransaction();
            $record = OperationSkillRepository::updateRec($id, $request->all());
            DB::commit();
            return response()->json(['status' => 'success', 'data' => $record->load('operation', 'baseSkill')], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Repositories\FactoryHolidayRepository;
use Closure;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Holiday Calendar: factory-wise holidays, bulk weekday marking and factory-to-factory copy. */
class FactoryHolidayController extends Controller
{
    public function index(Request $request)
    {
        return $this->respond(fn () => FactoryHolidayRepository::listForYear($request->query()));
    }

    public function store(Request $request)
    {
        return $this->respond(fn () => FactoryHolidayRepository::create($request->all()));
    }

    public function update(Request $request, $id)
    {
        return $this->respond(fn () => FactoryHolidayRepository::update($id, $request->all()));
    }

    public function destroy($id)
    {
        return $this->respond(fn () => FactoryHolidayRepository::delete($id));
    }

    public function bulkMark(Request $request)
    {
        return $this->respond(fn () => FactoryHolidayRepository::bulkMark($request->all()));
    }

    public function bulkRemove(Request $request)
    {
        return $this->respond(fn () => FactoryHolidayRepository::bulkRemove($request->all()));
    }

    public function copy(Request $request)
    {
        return $this->respond(fn () => FactoryHolidayRepository::copy($request->all()));
    }

    /** Runs the action in a transaction and wraps it in the app's response envelope. */
    private function respond(Closure $action)
    {
        try {
            return response()->json(['status' => 'success', 'data' => DB::transaction($action)], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => 'error', 'message' => 'This holiday no longer exists. Refresh the calendar.'], 404);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }
}

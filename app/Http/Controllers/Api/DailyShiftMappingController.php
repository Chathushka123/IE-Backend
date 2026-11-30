<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsInTransaction;
use App\Http\Controllers\Controller;
use App\Http\Repositories\DailyShiftMappingRepository;
use Illuminate\Http\Request;

/** Shift Management: which shifts work on which dates. */
class DailyShiftMappingController extends Controller
{
    use RespondsInTransaction;

    public function index(Request $request)
    {
        return $this->respond(fn () => DailyShiftMappingRepository::listForYear($request->query()));
    }

    public function store(Request $request)
    {
        return $this->respond(fn () => DailyShiftMappingRepository::create($request->all()));
    }

    public function update(Request $request, $id)
    {
        return $this->respond(fn () => DailyShiftMappingRepository::update($id, $request->all()));
    }

    public function destroy($id)
    {
        return $this->respond(fn () => DailyShiftMappingRepository::delete($id));
    }

    public function autoMap(Request $request)
    {
        return $this->respond(fn () => DailyShiftMappingRepository::autoMap($request->all()));
    }

    public function bulkRemove(Request $request)
    {
        return $this->respond(fn () => DailyShiftMappingRepository::bulkRemove($request->all()));
    }
}

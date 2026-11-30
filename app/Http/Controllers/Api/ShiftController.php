<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsInTransaction;
use App\Http\Controllers\Controller;
use App\Http\Repositories\ShiftRepository;
use Illuminate\Http\Request;

/** Shift Management: the shift master and each shift's days of the week. */
class ShiftController extends Controller
{
    use RespondsInTransaction;

    public function index(Request $request)
    {
        return $this->respond(fn () => ShiftRepository::listForFactory($request->query()));
    }

    public function store(Request $request)
    {
        return $this->respond(fn () => ShiftRepository::create($request->all()));
    }

    public function update(Request $request, $id)
    {
        return $this->respond(fn () => ShiftRepository::update($id, $request->all()));
    }

    public function destroy($id)
    {
        return $this->respond(fn () => ShiftRepository::delete($id));
    }

    public function saveDetails(Request $request, $id)
    {
        return $this->respond(fn () => ShiftRepository::saveDetails($id, $request->all()));
    }
}

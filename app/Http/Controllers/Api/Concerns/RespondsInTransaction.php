<?php

namespace App\Http\Controllers\Api\Concerns;

use Closure;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Runs a controller action in a transaction and wraps it in the app's response envelope. */
trait RespondsInTransaction
{
    private function respond(Closure $action)
    {
        try {
            return response()->json(['status' => 'success', 'data' => DB::transaction($action)], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => 'error', 'message' => 'This record no longer exists. Refresh the page.'], 404);
        } catch (QueryException $e) {
            // Usually someone else wrote the same row first. The SQL stays in the log, not the response.
            report($e);

            return response()->json(['status' => 'error', 'message' => 'The change could not be saved. Refresh the page and try again.'], 409);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }
}

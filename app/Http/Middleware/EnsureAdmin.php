<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Lets only administrators through. Must run after JwtAuthenticate. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next)
    {
        if (!Auth::user()?->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Only an administrator can do this.'], 403);
        }

        return $next($request);
    }
}

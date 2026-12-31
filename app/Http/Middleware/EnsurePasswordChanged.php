<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A temporary password opens nothing but the way to replace it. */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if (auth('api')->user()->must_change_password && ! $request->is('api/v1/change-password', 'api/v1/me', 'api/v1/logout')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Change your temporary password to continue',
                'code' => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A token alone is not enough: the account must still be usable on every request. */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $guard = auth('api');
        $stale = $guard->getToken() && (int) $guard->payload()->get('tv') !== (int) $user->token_version;

        if ($stale || ! $user->canLogin() || ! $user->roles()->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthenticated'], 401);
        }

        return $next($request);
    }
}

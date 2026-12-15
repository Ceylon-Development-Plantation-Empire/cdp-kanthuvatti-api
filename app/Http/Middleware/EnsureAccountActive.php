<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A valid token is not enough: it must be current, and the account still allowed in.
 *
 * Decision: the lockout after failed logins (`locked_until`) blocks new logins only. Tokens that
 * were already issued stay valid. Otherwise anyone who knows a username could end that user's
 * active sessions by failing logins on purpose. A compromised account is handled by deactivating
 * it (`is_active` / `can_login`) or by "logout everywhere", and both end existing tokens here.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('api')->user();

        if ((int) JWTAuth::parseToken()->getPayload()->get('tv') !== (int) $user->token_version
            || $user->can_login === false || $user->is_active === false || $user->employee?->is_active === false) {
            return response()->json(['status' => 'error', 'message' => 'Unauthenticated'], 401);
        }

        return $next($request);
    }
}

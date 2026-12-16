<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Around the kit's login: locks an account after repeated failures and stamps the token version. */
class LoginLockout
{
    public function handle(Request $request, Closure $next): Response
    {
        $login = $request->input('login');
        $user = is_string($login) ? User::where('username', $login)->orWhere('email', $login)->first() : null;

        if ($user?->locked_until && now()->lt($user->locked_until)) {
            return response()->json(['status' => 'error', 'message' => 'Account is locked. Try again later.'], 423);
        }

        auth('api')->claims(['tv' => (int) $user?->token_version]);
        $response = $next($request);

        if ($user && $response->getStatusCode() === 401) {
            $query = User::whereKey($user->id)->toBase();
            $query->increment('failed_login_attempts');
            if ($query->value('failed_login_attempts') >= Setting::get('auth.max_failed_attempts')) {
                $query->update(['failed_login_attempts' => 0, 'locked_until' => now()->addMinutes(Setting::get('auth.lock_minutes'))]);
            }
        } elseif ($user && $response->getStatusCode() === 200) {
            User::whereKey($user->id)->toBase()->update(['failed_login_attempts' => 0, 'locked_until' => null]);
        }

        return $response;
    }
}

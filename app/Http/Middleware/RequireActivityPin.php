<?php

namespace App\Http\Middleware;

use App\Services\ActivityPin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Once a PIN is set, the activity log opens only with a token from POST activity-log-pin/unlock. */
class RequireActivityPin
{
    public function handle(Request $request, Closure $next): Response
    {
        $pins = app(ActivityPin::class);
        if ($pins->configured() && ! $pins->accepts((string) $request->header('X-Activity-Pin'), $request->user()->id)) {
            return response()->json(['status' => 'error', 'message' => 'Enter the Activity Log PIN.', 'code' => 'activity_pin_required'], 423);
        }

        return $next($request);
    }
}

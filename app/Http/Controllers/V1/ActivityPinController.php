<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Services\ActivityPin;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class ActivityPinController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Activity Log Index', only: ['status', 'unlock']),
            new Middleware('permission:Setting Update', only: ['update']),
        ];
    }

    public function status(ActivityPin $pins)
    {
        return response()->json(['status' => 'success', 'message' => 'Activity Log PIN status', 'data' => ['configured' => $pins->configured()]], 200);
    }

    public function unlock(Request $request, ActivityPin $pins)
    {
        $data = $request->validate(['pin' => ['required', 'string', 'digits:6']]);
        if (! $pins->matches($data['pin'])) {
            $this->logActivity('PIN_FAILED', 'Activity Log', 'Wrong Activity Log PIN');

            return response()->json(['status' => 'error', 'message' => 'The PIN is not correct.'], 422);
        }

        return response()->json(['status' => 'success', 'message' => 'Activity Log unlocked', 'data' => $pins->token($request->user()->id)], 200);
    }

    public function update(Request $request, ActivityPin $pins)
    {
        if (! $request->user()->hasRole('Super Admin')) {
            return response()->json(['status' => 'error', 'message' => 'Only Super Admin can change system settings'], 403);
        }
        $data = $request->validate([
            'pin' => ['required', 'string', 'digits:6', 'confirmed'],
            'current_pin' => ['nullable', 'string'],
        ]);
        if ($pins->configured() && ! $pins->matches((string) ($data['current_pin'] ?? ''))) {
            return response()->json(['status' => 'error', 'message' => 'The current PIN is not correct.'], 422);
        }
        $pins->set($data['pin'], $request->user()->id);
        $this->logActivity('UPDATE', 'Activity Log', 'Changed the Activity Log PIN');

        return response()->json(['status' => 'success', 'message' => 'Activity Log PIN saved'], 200);
    }
}

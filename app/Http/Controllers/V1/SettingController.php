<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSettingRequest;
use App\Models\Setting;
use App\Support\SettingRegistry;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class SettingController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Setting Index', only: ['index']),
            new Middleware('permission:Setting Update', only: ['update']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $branchId = $request->filled('branch_id') ? $request->integer('branch_id') : null;
            // Company rows first, so a branch row overwrites them.
            $stored = Setting::whereNull('branch_id')->orWhere('branch_id', $branchId)
                ->orderByRaw('branch_id IS NOT NULL')->get()->keyBy('key');

            $settings = collect(SettingRegistry::definitions())->map(fn (array $definition, string $key) => [
                'key' => $key,
                'value' => $stored->has($key) ? $stored[$key]->value : $definition[0],
                'default' => $definition[0],
                'branch_id' => $stored->get($key)?->branch_id,
            ])->values();

            return response()->json(['status' => 'success', 'message' => 'Settings retrieved successfully', 'data' => $settings], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve settings',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateSettingRequest $request, string $key)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can change system settings'], 403);
            }

            $definition = SettingRegistry::definitions()[$key] ?? null;
            if (! $definition) {
                return response()->json(['status' => 'error', 'message' => 'Setting not found'], 404);
            }

            // Keep the type of the default: "5" is stored as 5.
            $value = $request->validated('value');
            $value = match (true) {
                is_bool($definition[0]) => filter_var($value, FILTER_VALIDATE_BOOL),
                is_int($definition[0]) => $value + 0,
                default => $value,
            };
            $branchId = $request->validated('branch_id') === null ? null : (int) $request->validated('branch_id');
            $setting = Setting::put($key, $value, $branchId, auth('api')->id());

            $this->logActivity('UPDATE', 'Setting', "Updated setting: {$key}", ['value' => $value, 'branch_id' => $branchId]);

            return response()->json(['status' => 'success', 'message' => 'Setting updated successfully', 'data' => $setting], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update setting',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}

<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChangePasswordRequest;
use App\Models\Setting;
use App\Models\User;
use App\Support\SensitiveValue;
use App\Traits\ActivityLogTrait;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Hash;

class AccountController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:User Logout Everywhere', only: ['logoutEverywhere']),
            new Middleware('permission:User View ID Number', only: ['idNumber']),
        ];
    }

    public function changePassword(ChangePasswordRequest $request)
    {
        try {
            $user = auth('api')->user();
            // Direct change is only for replacing a temporary password. Anything else is a request.
            if (! $user->must_change_password) {
                return response()->json(['status' => 'error', 'message' => 'Ask for a password change instead'], 403);
            }
            if (! Hash::check($request->validated('current_password'), $user->password)) {
                return response()->json(['status' => 'error', 'message' => 'Current password is incorrect'], 422);
            }

            $version = (int) $user->token_version + 1;
            $user->forceFill([
                'password' => Hash::make($request->validated('password')),
                'must_change_password' => false,
                'token_version' => $version,
            ])->save();
            $this->logActivity('PASSWORD_CHANGE', 'User', "Changed own password: {$user->username}");

            // Every older token is now refused, so this session gets a new one, in the kit's cookie.
            $token = auth('api')->claims(['tv' => $version])->login($user);

            return response()->json(['status' => 'success', 'message' => 'Password changed successfully'], 200)
                ->cookie(cookie('auth_token', $token, (int) Setting::get('auth.cookie_minutes'), '/', null, true, true, false, 'lax'));
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to change password',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function logoutEverywhere(string $id)
    {
        try {
            $user = User::find($id);
            if (! $user) {
                return response()->json(['status' => 'error', 'message' => 'User not found'], 404);
            }

            $user->forceFill(['token_version' => (int) $user->token_version + 1])->save();
            $this->logActivity('LOGOUT_EVERYWHERE', 'User', "Signed out everywhere: {$user->username}");

            return response()->json(['status' => 'success', 'message' => 'User signed out everywhere'], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to sign the user out',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function idNumber(string $id)
    {
        try {
            $employee = User::find($id)?->employee;
            if (! $employee?->id_number_enc) {
                return response()->json(['status' => 'error', 'message' => 'ID number not found'], 404);
            }

            $this->logActivity('VIEW_ID_NUMBER', 'User', "Viewed the ID number of employee {$employee->employee_code}");

            return response()->json([
                'status' => 'success',
                'message' => 'ID number retrieved successfully',
                'data' => ['id_type' => $employee->id_type, 'id_number' => SensitiveValue::decrypt($employee->id_number_enc)],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the ID number',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}

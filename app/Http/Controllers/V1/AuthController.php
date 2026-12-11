<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Settings\SettingResolver;
use App\Traits\ActivityLogTrait;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;

class AuthController extends Controller
{
    use ActivityLogTrait;

    /**
     * Admin Login
     * Only users with user_type = 'admin' can login here
     */
    public function login(Request $request, SettingResolver $settings)
    {
        $validator = Validator::make($request->all(), [
            'login' => 'required|string',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $loginVal = $request->input('login');
        $passwordVal = $request->input('password');

        // Find user by username or email
        $user = User::where('username', $loginVal)
            ->orWhere('email', $loginVal)
            ->first();

        $locked = (bool) $user?->locked_until?->isFuture();
        // Hash even for an unknown name, so the reply time does not give it away.
        $matches = $user ? Hash::check($passwordVal, $user->password) : ! Hash::make($passwordVal);

        if (! $user || $locked || ! $matches) {
            if ($user && ! $locked) {
                $this->recordFailure($user, $settings);
            }
            $this->logActivity('LOGIN_FAILED', 'Auth', "Failed login: {$loginVal}", ['login' => $loginVal], 'warning');

            // One message for unknown user, wrong password and locked account.
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid credentials',
            ], 401);
        }

        $refusal = match (true) {
            ! $user->canLogin() => ['Account is deactivated', 401],
            ! $user->roles()->exists() => ['No admin role assigned. Please contact Super Admin.', 403],
            default => null,
        };
        if ($refusal) {
            $this->logActivity('LOGIN_FAILED', 'Auth', "Refused login: {$loginVal}", ['login' => $loginVal, 'reason' => $refusal[0]], 'warning');

            return response()->json(['status' => 'error', 'message' => $refusal[0]], $refusal[1]);
        }

        $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null])->save();

        /** @var \PHPOpenSourceSaver\JWTAuth\JWTGuard $guard */
        $guard = Auth::guard('api');
        $token = $guard->login($user);
        $this->logActivity('LOGIN_SUCCESS', 'Auth', "Logged in: {$user->username}");

        $user->updateLastLogin($request->ip());

        $cookie = $this->authCookie($token);

        return response()->json([
            'status' => 'success',
            'message' => 'Login successful',
            'data' => [
                'user' => new \App\Http\Resources\AuthUserResource($user),
                'token_type' => 'bearer',
                'expires_in' => config('jwt.ttl') * 60,
            ],
        ], 200)->cookie($cookie);
    }

    /**
     * Admin Logout
     */
    public function logout(Request $request)
    {
        $this->logActivity('LOGOUT', 'Auth', "Logged out: {$request->user()->username}");

        // Logout the user (invalidates the token)
        Auth::guard('api')->logout();

        // Create an expired cookie to remove it from browser
        $cookie = Cookie::forget('auth_token');

        return response()->json([
            'status' => 'success',
            'message' => 'Logout successful',
        ], 200)->withCookie($cookie);
    }

    public function changePassword(\App\Http\Requests\ChangePasswordRequest $request)
    {
        $user = $request->user();
        // Saving a new password ends every token, including this one, so a fresh one is issued.
        $user->forceFill([
            'password' => $request->validated('password'),
            'must_change_password' => false,
        ])->save();
        $this->logActivity('PASSWORD_CHANGED', 'Auth', "Changed password: {$user->username}");

        return response()->json(['status' => 'success', 'message' => 'Password changed'], 200)
            ->cookie($this->authCookie(auth('api')->login($user)));
    }

    /**
     * Refresh JWT access token
     */
    public function refresh()
    {
        /** @var \PHPOpenSourceSaver\JWTAuth\JWTGuard $guard */
        $guard = Auth::guard('api');

        try {
            $token = $guard->refresh();
            $payload = $guard->setToken($token)->payload();
        } catch (JWTException $e) {
            $this->logActivity('TOKEN_REFRESH_FAILED', 'Auth', 'Token refresh refused', null, 'warning');

            throw $e;
        }

        $user = User::find($payload->get('sub'));
        if (! $user || (int) $payload->get('tv') !== (int) $user->token_version || ! $user->canLogin() || ! $user->roles()->exists()) {
            $guard->invalidate();
            $this->logActivity('TOKEN_REFRESH_FAILED', 'Auth', 'Token refresh refused', ['user_id' => $payload->get('sub')], 'warning');

            throw new AuthenticationException;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Token refreshed',
            'data' => [
                'token_type' => 'bearer',
                'expires_in' => config('jwt.ttl') * 60,
            ],
        ], 200)->cookie($this->authCookie($token));
    }

    /**
     * Get authenticated admin user
     */
    public function me()
    {
        $user = auth('api')->user();

        return response()->json([
            'status' => 'success',
            'message' => 'User details fetched successfully',
            'data' => [
                'user' => new \App\Http\Resources\AuthUserResource($user),
            ],
        ], 200);
    }

    private function recordFailure(User $user, SettingResolver $settings): void
    {
        $user->increment('failed_login_attempts');

        if ($user->failed_login_attempts >= $settings->get('auth.max_failed_attempts')) {
            $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => now()->addMinutes($settings->get('auth.lock_minutes'))])->save();
            $this->logActivity('ACCOUNT_LOCKED', 'Auth', "Account locked: {$user->username}", ['target_user_id' => $user->id], 'warning');
        }
    }

    private function authCookie(string $token): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie('auth_token', $token, 60 * 24 * 7, '/', null, true, true, false, 'lax');
    }
}

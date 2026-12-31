<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreatePasswordChangeRequest;
use App\Http\Requests\ReversePaymentRequest;
use App\Models\PasswordChangeRequest;
use App\Models\User;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PasswordChangeRequestController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Password Change Request Create|Password Change Request Index', only: ['index']),
            new Middleware('permission:Password Change Request Create', only: ['store']),
            new Middleware('permission:Password Change Request Approve', only: ['approve']),
            new Middleware('permission:Password Change Request Reject', only: ['reject']),
        ];
    }

    /** Everyone's requests with the Index permission, otherwise your own. */
    public function index(Request $request)
    {
        $user = $request->user();
        $requests = PasswordChangeRequest::query()->with(['user:id,name,username', 'decider:id,name'])
            ->when(! $user->can('Password Change Request Index') || $request->boolean('mine'), fn ($q) => $q->where('user_id', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('id')->paginate(min($request->integer('per_page', 15), 100));

        return response()->json(['status' => 'success', 'message' => 'Password change requests retrieved successfully', 'data' => $requests], 200);
    }

    public function store(CreatePasswordChangeRequest $request)
    {
        $data = $request->validated();
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['status' => 'error', 'message' => 'Current password is incorrect'], 422);
        }

        try {
            $made = DB::transaction(function () use ($data, $user) {
                // The user row first, so two requests at once cannot both be the open one.
                User::whereKey($user->id)->lockForUpdate()->first(['id']);
                if (PasswordChangeRequest::where('user_id', $user->id)->where('status', 'pending')->exists()) {
                    throw new RuleException('You already have a password change request waiting.');
                }

                return PasswordChangeRequest::create([
                    'user_id' => $user->id, 'password_hash' => Hash::make($data['password']),
                    'reason' => $data['reason'] ?? null, 'status' => 'pending', 'open_marker' => true,
                ]);
            });
        } catch (RuleException $e) {
            return $e->respond();
        }
        $this->logActivity('PASSWORD_CHANGE_REQUESTED', 'User', "Asked for a password change: {$user->username}");

        return response()->json(['status' => 'success', 'message' => 'Password change requested successfully', 'data' => $made->fresh()], 201);
    }

    public function approve(Request $request, string $id)
    {
        return $this->decide($request, $id, 'approved', null);
    }

    public function reject(ReversePaymentRequest $request, string $id)
    {
        return $this->decide($request, $id, 'rejected', $request->validated('reason'));
    }

    private function decide(Request $request, string $id, string $status, ?string $reason)
    {
        $decider = $request->user();
        try {
            $done = DB::transaction(function () use ($id, $status, $reason, $decider) {
                $row = PasswordChangeRequest::lockForUpdate()->find($id);
                if (! $row) {
                    throw new RuleException('Password change request not found', null, 404);
                }
                if ($row->status !== 'pending') {
                    throw new RuleException('This request has already been decided.');
                }
                if ($row->user_id === $decider->id) {
                    throw new RuleException('You cannot decide your own password change request.', null, 403);
                }
                if ($status === 'approved') {
                    $user = User::lockForUpdate()->findOrFail($row->user_id);
                    // Sessions opened with the old password end here.
                    $user->forceFill([
                        'password' => $row->password_hash, 'must_change_password' => false,
                        'token_version' => (int) $user->token_version + 1,
                    ])->save();
                }
                $row->update([
                    'status' => $status, 'open_marker' => null, 'password_hash' => null,
                    'decided_by' => $decider->id, 'decided_at' => now(), 'decision_reason' => $reason,
                ]);

                return $row;
            });
        } catch (RuleException $e) {
            return $e->respond();
        }
        $this->logActivity('PASSWORD_CHANGE_'.strtoupper($status), 'User', "Password change {$status} for: {$done->user->username}");

        return response()->json(['status' => 'success', 'message' => "Password change {$status}", 'data' => $done->fresh()], 200);
    }
}

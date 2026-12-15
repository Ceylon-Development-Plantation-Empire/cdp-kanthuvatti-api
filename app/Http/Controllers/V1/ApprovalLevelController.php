<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateApprovalLevelRequest;
use App\Http\Requests\UpdateApprovalLevelRequest;
use App\Models\ApprovalLevel;
use App\Models\LoanEvent;
use App\Models\MemberEvent;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class ApprovalLevelController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Approval Level Index', only: ['index', 'show', 'getApprovalLevelList']),
            new Middleware('permission:Approval Level Create', only: ['store']),
            new Middleware('permission:Approval Level Update', only: ['update']),
            new Middleware('permission:Approval Level Delete', only: ['destroy']),
            new Middleware('permission:Approval Level Toggle Status', only: ['toggleStatus']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = ApprovalLevel::query();
            if ($request->filled('applies_to')) {
                $query->where('applies_to', $request->applies_to);
            }
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where('name', 'like', "%{$request->search}%");
            }
            $approvalLevels = $query->with('permission:id,name')->orderBy('applies_to')->orderBy('level_no')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Approval levels retrieved successfully', 'data' => $approvalLevels], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve approval levels',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateApprovalLevelRequest $request)
    {
        try {
            $data = $request->validated();
            $approvalLevel = DB::transaction(fn () => ApprovalLevel::create($data + [
                'permission_id' => ApprovalLevel::permissionFor($data['applies_to'], (int) $data['level_no'])->id,
            ]))->load('permission:id,name');
            $this->logActivity('CREATE', 'Approval level', "Created approval level: {$approvalLevel->name}", $data);

            return response()->json(['status' => 'success', 'message' => 'Approval level created successfully', 'data' => $approvalLevel], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create approval level',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $approvalLevel = ApprovalLevel::find($id);
            if (! $approvalLevel) {
                return response()->json(['status' => 'error', 'message' => 'Approval level not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Approval level retrieved successfully', 'data' => $approvalLevel->load('permission:id,name')], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve approval level',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateApprovalLevelRequest $request, string $id)
    {
        try {
            $approvalLevel = ApprovalLevel::find($id);
            if (! $approvalLevel) {
                return response()->json(['status' => 'error', 'message' => 'Approval level not found'], 404);
            }

            $data = $request->validated();
            $approvalLevel->update($data);
            $this->logActivity('UPDATE', 'Approval level', "Updated approval level: {$approvalLevel->name}", $data);

            return response()->json(['status' => 'success', 'message' => 'Approval level updated successfully', 'data' => $approvalLevel], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update approval level',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete approval levels'], 403);
            }

            $approvalLevel = ApprovalLevel::find($id);
            if (! $approvalLevel) {
                return response()->json(['status' => 'error', 'message' => 'Approval level not found'], 404);
            }

            $events = ($approvalLevel->applies_to === 'member' ? MemberEvent::query() : LoanEvent::query())
                ->where('level_no', $approvalLevel->level_no)->count();
            if ($events) {
                return response()->json(['status' => 'error', 'message' => "Approval level has {$events} recorded steps; switch it off instead"], 422);
            }
            $approvalLevel->delete();
            $this->logActivity('DELETE', 'Approval level', "Deleted approval level: {$approvalLevel->name}");

            return response()->json(['status' => 'success', 'message' => 'Approval level deleted successfully'], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete approval level',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $approvalLevel = ApprovalLevel::find($id);
            if (! $approvalLevel) {
                return response()->json(['status' => 'error', 'message' => 'Approval level not found'], 404);
            }

            $approvalLevel->is_active = ! $approvalLevel->is_active;
            $approvalLevel->save();
            $this->logActivity('TOGGLE_STATUS', 'Approval level', "Toggled approval level status: {$approvalLevel->name}");

            return response()->json(['status' => 'success', 'message' => 'Approval level status updated successfully', 'data' => $approvalLevel->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle approval level status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function getApprovalLevelList(Request $request)
    {
        try {
            $approvalLevels = ApprovalLevel::where('is_active', true)
                ->when($request->filled('applies_to'), fn ($q) => $q->where('applies_to', $request->applies_to))
                ->orderBy('applies_to')->orderBy('level_no')
                ->get(['id', 'applies_to', 'level_no', 'name']);

            return response()->json(['status' => 'success', 'message' => 'Approval levels retrieved successfully', 'data' => $approvalLevels], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve approval levels',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}

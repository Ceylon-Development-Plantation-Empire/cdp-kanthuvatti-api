<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveMemberGroupCategoryRequest;
use App\Models\MemberGroupCategory;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class MemberGroupCategoryController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Member Group Category Index', only: ['index', 'show', 'getMemberGroupCategoryList']),
            new Middleware('permission:Member Group Category Create', only: ['store']),
            new Middleware('permission:Member Group Category Update', only: ['update']),
            new Middleware('permission:Member Group Category Delete', only: ['destroy']),
            new Middleware('permission:Member Group Category Toggle Status', only: ['toggleStatus']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = MemberGroupCategory::query();
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->whereAny(['code', 'name'], 'like', "%{$request->search}%"));
            }
            $rows = $query->withCount('memberGroups')->orderBy('name')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Member group categories retrieved successfully', 'data' => $rows], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve member group categories', $th);
        }
    }

    public function store(SaveMemberGroupCategoryRequest $request)
    {
        try {
            $data = $request->validated();
            $category = MemberGroupCategory::create($data);
            $this->logActivity('CREATE', 'Member group category', "Created member group category: {$category->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Member group category created successfully', 'data' => $category->fresh()], 201);
        } catch (\Throwable $th) {
            return $this->failed('Failed to create member group category', $th);
        }
    }

    public function show(string $id)
    {
        try {
            $category = MemberGroupCategory::withCount('memberGroups')->find($id);
            if (! $category) {
                return response()->json(['status' => 'error', 'message' => 'Member group category not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Member group category retrieved successfully', 'data' => $category], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve member group category', $th);
        }
    }

    public function update(SaveMemberGroupCategoryRequest $request, string $id)
    {
        try {
            if (! MemberGroupCategory::whereKey($id)->exists()) {
                return response()->json(['status' => 'error', 'message' => 'Member group category not found'], 404);
            }
            $data = $request->validated();
            $category = DB::transaction(function () use ($id, $data) {
                $category = MemberGroupCategory::lockForUpdate()->findOrFail($id);
                // A lower maximum never leaves an existing group over its limit. The groups are held, so
                // nobody can join one between the count and the save.
                $category->memberGroups()->orderBy('id')->lockForUpdate()->get(['id']);
                $largest = $category->largestGroup();
                if (isset($data['max_members']) && (int) $data['max_members'] < $largest) {
                    throw new RuleException('A group in this category already has :count members.', 'max_members', 422, ['count' => $largest]);
                }
                $category->update($data);

                return $category;
            });
            $this->logActivity('UPDATE', 'Member group category', "Updated member group category: {$category->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Member group category updated successfully', 'data' => $category], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to update member group category', $th);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): deleting master data.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete member group categories'], 403);
            }
            $category = MemberGroupCategory::find($id);
            if (! $category) {
                return response()->json(['status' => 'error', 'message' => 'Member group category not found'], 404);
            }
            if ($groups = $category->memberGroups()->count()) {
                return response()->json(['status' => 'error', 'message' => "Member group category has {$groups} member groups"], 422);
            }
            $category->delete();
            $this->logActivity('DELETE', 'Member group category', "Deleted member group category: {$category->code}");

            return response()->json(['status' => 'success', 'message' => 'Member group category deleted successfully'], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to delete member group category', $th);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $category = MemberGroupCategory::find($id);
            if (! $category) {
                return response()->json(['status' => 'error', 'message' => 'Member group category not found'], 404);
            }
            $category->update(['is_active' => ! $category->is_active]);
            $this->logActivity('TOGGLE_STATUS', 'Member group category', "Toggled member group category status: {$category->code}");

            return response()->json(['status' => 'success', 'message' => 'Member group category status updated successfully', 'data' => $category->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to toggle member group category status', $th);
        }
    }

    public function getMemberGroupCategoryList()
    {
        try {
            $rows = MemberGroupCategory::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'min_members', 'max_members']);

            return response()->json(['status' => 'success', 'message' => 'Member group categories retrieved successfully', 'data' => $rows], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve member group categories', $th);
        }
    }

    private function failed(string $message, \Throwable $th)
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
            'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
        ], 500);
    }
}

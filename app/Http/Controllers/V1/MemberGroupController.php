<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChangeLeaderRequest;
use App\Http\Requests\CreateMemberGroupRequest;
use App\Http\Requests\UpdateMemberGroupRequest;
use App\Models\Centre;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Services\CustomValues;
use App\Services\LeadershipService;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class MemberGroupController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Member Group Index', only: ['index', 'show', 'getMemberGroupList', 'leaders']),
            new Middleware('permission:Member Group Create', only: ['store', 'nextCode']),
            new Middleware('permission:Member Group Update', only: ['update']),
            new Middleware('permission:Member Group Delete', only: ['destroy']),
            new Middleware('permission:Member Group Toggle Status', only: ['toggleStatus']),
            new Middleware('permission:Member Group Change Leader', only: ['changeLeader']),
        ];
    }

    public function index(Request $request, CustomValues $custom)
    {
        try {
            $query = MemberGroup::query();
            foreach (['centre_id', 'gender_policy'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->whereAny(['code', 'name'], 'like', "%{$request->search}%"));
            }
            $custom->filter($query, 'member_group', $request->input('cf'));
            $memberGroups = $query->with(['centre:id,branch_id,code,name'])->withCount('members')->orderBy('code')->paginate(min($request->integer('per_page', 15), 100));
            $custom->presentList($memberGroups->getCollection());

            return response()->json(['status' => 'success', 'message' => 'Member groups retrieved successfully', 'data' => $memberGroups], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve member groups',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateMemberGroupRequest $request, CustomValues $custom)
    {
        try {
            $data = $request->validated();
            $memberGroup = DB::transaction(function () use ($data, $request, $custom) {
                $memberGroup = MemberGroup::create($data);
                $custom->save('member_group', $memberGroup, $request->input('custom_fields'), $request->user()->id);

                return $memberGroup;
            });
            $this->logActivity('CREATE', 'Member group', "Created member group: {$memberGroup->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Member group created successfully', 'data' => $this->present($memberGroup, $custom)], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create member group',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id, CustomValues $custom)
    {
        try {
            $memberGroup = MemberGroup::find($id);
            if (! $memberGroup) {
                return response()->json(['status' => 'error', 'message' => 'Member group not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Member group retrieved successfully', 'data' => $this->present($memberGroup, $custom)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve member group',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateMemberGroupRequest $request, string $id, CustomValues $custom)
    {
        try {
            $memberGroup = MemberGroup::find($id);
            if (! $memberGroup) {
                return response()->json(['status' => 'error', 'message' => 'Member group not found'], 404);
            }

            $data = $request->validated();
            $policy = $data['gender_policy'] ?? null;
            if ($policy && $policy !== 'mixed' && $memberGroup->members()->whereNotIn('status', Member::GONE)
                ->where('gender', '!=', $policy === 'female_only' ? 'female' : 'male')->exists()) {
                throw new RuleException('The group has members this policy does not allow.', 'gender_policy');
            }
            DB::transaction(function () use ($memberGroup, $data, $request, $custom) {
                $memberGroup = MemberGroup::lockForUpdate()->findOrFail($memberGroup->id);
                $memberGroup->update($data);
                $custom->save('member_group', $memberGroup, $request->input('custom_fields'), $request->user()->id);
            });
            $this->logActivity('UPDATE', 'Member group', "Updated member group: {$memberGroup->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Member group updated successfully', 'data' => $this->present($memberGroup, $custom)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update member group',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete member groups'], 403);
            }

            $memberGroup = MemberGroup::find($id);
            if (! $memberGroup) {
                return response()->json(['status' => 'error', 'message' => 'Member group not found'], 404);
            }

            if ($members = $memberGroup->members()->withTrashed()->count()) {
                return response()->json(['status' => 'error', 'message' => "Member group has {$members} members"], 422);
            }
            if ($terms = $memberGroup->memberships()->count()) {
                return response()->json(['status' => 'error', 'message' => "Member group has {$terms} membership records"], 422);
            }
            $memberGroup->delete();
            $this->logActivity('DELETE', 'Member group', "Deleted member group: {$memberGroup->code}");

            return response()->json(['status' => 'success', 'message' => 'Member group deleted successfully'], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete member group',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $memberGroup = MemberGroup::find($id);
            if (! $memberGroup) {
                return response()->json(['status' => 'error', 'message' => 'Member group not found'], 404);
            }

            // A transaction, so the row lock taken when the group is closed lasts until the save is committed.
            DB::transaction(function () use ($memberGroup) {
                $locked = MemberGroup::lockForUpdate()->findOrFail($memberGroup->id);
                $locked->is_active = ! $locked->is_active;
                $locked->save();
                $memberGroup->setRawAttributes($locked->getAttributes(), true);
            });
            $this->logActivity('TOGGLE_STATUS', 'Member group', "Toggled member group status: {$memberGroup->code}");

            return response()->json(['status' => 'success', 'message' => 'Member group status updated successfully', 'data' => $memberGroup->only('id', 'is_active')], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle member group status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function getMemberGroupList(Request $request)
    {
        try {
            $memberGroups = MemberGroup::where('is_active', true)
                ->when($request->filled('centre_id'), fn ($q) => $q->where('centre_id', $request->input('centre_id')))
                ->orderBy('code')->get(['id', 'centre_id', 'code', 'name', 'gender_policy']);

            return response()->json(['status' => 'success', 'message' => 'Member groups retrieved successfully', 'data' => $memberGroups], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve member groups',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function nextCode(Request $request)
    {
        try {
            $parent = Centre::find($request->input('centre_id'));
            if (! $parent) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }
            $n = 0;
            do {
                $code = sprintf('%sG%02d', $parent->code, ++$n);
            } while (MemberGroup::where('code', $code)->exists());

            return response()->json(['status' => 'success', 'message' => 'Code suggested successfully', 'data' => ['code' => $code]], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to suggest a member group code',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function leaders(string $id, LeadershipService $leadership)
    {
        try {
            $memberGroup = MemberGroup::find($id);
            if (! $memberGroup) {
                return response()->json(['status' => 'error', 'message' => 'Member group not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Leaders retrieved successfully', 'data' => $leadership->terms($memberGroup)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve leaders',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function changeLeader(ChangeLeaderRequest $request, string $id, LeadershipService $leadership)
    {
        try {
            $memberGroup = MemberGroup::find($id);
            if (! $memberGroup) {
                return response()->json(['status' => 'error', 'message' => 'Member group not found'], 404);
            }

            $data = $request->validated();
            $member = Member::findOrFail($data['member_id']);
            $leadership->change($memberGroup, $member, $data['role'], $data['from_date'], $data['reason'], $request->user()->id);
            $this->logActivity('UPDATE', 'Member group', "Changed {$data['role']} of member group: {$memberGroup->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Leader changed successfully', 'data' => $leadership->terms($memberGroup)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to change leader',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    private function present(MemberGroup $memberGroup, CustomValues $custom): MemberGroup
    {
        $memberGroup->load(['centre.branch:id,name,code'])->loadCount('members');
        $memberGroup->setAttribute('custom_fields', $custom->present($memberGroup));

        return $memberGroup;
    }
}

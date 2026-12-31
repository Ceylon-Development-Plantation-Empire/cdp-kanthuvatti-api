<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateMemberRequest;
use App\Http\Requests\ExitGroupRequest;
use App\Http\Requests\ReasonRequest;
use App\Http\Requests\RiskFlagRequest;
use App\Http\Requests\TransferMemberRequest;
use App\Http\Requests\UpdateMemberRequest;
use App\Models\ApprovalLevel;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Services\ApplicationHistory;
use App\Services\CustomValues;
use App\Services\LeadershipService;
use App\Services\LoanEligibility;
use App\Services\MemberCycle;
use App\Services\MemberRules;
use App\Services\NumberGenerator;
use App\Services\RepaymentRecord;
use App\Support\SensitiveValue;
use App\Support\Status;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MemberController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Member Transfer', only: ['transfer']),
            new Middleware('permission:Member Index', only: ['index', 'show', 'getMemberList', 'events', 'previousApplications', 'repaymentRecord']),
            new Middleware('permission:Member Create', only: ['store']),
            new Middleware('permission:Member Update', only: ['update', 'riskFlag']),
            new Middleware('permission:Member Delete', only: ['destroy']),
            new Middleware('permission:Member Toggle Status', only: ['toggleStatus']),
            new Middleware('permission:Member View Identity', only: ['identity']),
            new Middleware('permission:Member Restore', only: ['restore']),
            new Middleware('permission:Member View Bank Account', only: ['bankAccount']),
            new Middleware('permission:Member Exit Group', only: ['exitGroup']),
            new Middleware('permission:Member Submit', only: ['submit']),
            new Middleware('permission:Member Review', only: ['review']),
            new Middleware('permission:Member Put On Hold', only: ['hold']),
            new Middleware('permission:Member Reopen Request', only: ['reopenRequest']),
            new Middleware('permission:Member Reopen Approve', only: ['reopenAccept', 'reopenRefuse']),
            new Middleware('permission:Member Reject', only: ['reject']),
            new Middleware(function ($request, $next) {
                $levels = ApprovalLevel::with('permission')->where('applies_to', 'member')->where('is_active', true)->get();
                abort_unless($levels->contains(fn (ApprovalLevel $level) => $request->user()->can($level->permission->name)), 403, 'You may not approve members.');

                return $next($request);
            }, only: ['approve']),
        ];
    }

    public function index(Request $request, CustomValues $custom, MemberCycle $cycle)
    {
        try {
            // Deleted members are listed only for whoever may restore them.
            if ($request->boolean('trashed') && ! $request->user()->can('Member Restore')) {
                return response()->json(['status' => 'error', 'message' => 'You do not have permission to see deleted members'], 403);
            }
            $query = $request->boolean('trashed') ? Member::onlyTrashed() : Member::query();
            foreach (['status', 'member_group_id', 'risk_flag'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->filled('centre_id')) {
                $query->whereHas('memberGroup', fn ($q) => $q->where('centre_id', $request->centre_id));
            }
            if ($request->filled('branch_id')) {
                $query->whereHas('memberGroup.centre', fn ($q) => $q->where('branch_id', $request->branch_id));
            }
            if ($request->filled('search')) {
                $query->search($request->search);
            }
            $custom->filter($query, 'member', $request->input('cf'));
            $query->with(['memberGroup:id,centre_id,code,name', 'memberGroup.centre:id,branch_id,code,name', 'events.user'])->orderByDesc('id');
            $perPage = min($request->integer('per_page', 15), 100);
            // Only what this user can act on now: the step a record waits for is a permission the user holds.
            $members = $request->boolean('waiting_for_me')
                ? $this->waitingForMe($query->whereIn('status', Status::MEMBER_OPEN)->get(), $request, $cycle, $perPage)
                : $query->paginate($perPage);
            $custom->presentList($members->getCollection());
            $rejected = app(ApplicationHistory::class)->rejectedCounts($members->getCollection());
            $members->getCollection()->each(function (Member $member) use ($cycle, $rejected) {
                $member->setAttribute('previously_rejected', $rejected[$member->id] ?? 0);
                foreach ($cycle->summary($member) as $key => $value) {
                    $member->setAttribute($key, $value);
                }
                $member->unsetRelation('events');
            });

            return response()->json(['status' => 'success', 'message' => 'Members retrieved successfully', 'data' => $members], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve members',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** @return LengthAwarePaginator<int, Member> */
    private function waitingForMe($records, Request $request, MemberCycle $cycle, int $perPage)
    {
        $mine = $records->filter(fn (Member $member) => ($step = $cycle->summary($member)['waiting_for']) && $request->user()->can($step))->values();
        $page = max(1, $request->integer('page', 1));

        return new LengthAwarePaginator($mine->forPage($page, $perPage)->values(), $mine->count(), $perPage, $page, ['path' => $request->url()]);
    }

    public function store(CreateMemberRequest $request, CustomValues $custom, MemberCycle $cycle, NumberGenerator $numbers)
    {
        try {
            $data = $request->validated();
            $member = DB::transaction(function () use ($data, $request, $custom, $numbers) {
                MemberGroup::holdForJoin((int) $data['member_group_id']);
                $branchId = MemberGroup::with('centre')->findOrFail($data['member_group_id'])->centre->branch_id;
                do {
                    $memberNo = $numbers->next('member', $branchId);
                } while (Member::withTrashed()->where('member_no', $memberNo)->exists()); // an imported member may hold it
                $member = Member::create($data + ['member_no' => $memberNo]);
                $custom->save('member', $member, $request->input('custom_fields'), $request->user()->id);

                return $member;
            });
            $this->logActivity('CREATE', 'Member', "Created member: {$member->member_no}", $this->loggable($data));

            return response()->json(['status' => 'success', 'message' => 'Member created successfully', 'data' => $this->present($member, $custom, $cycle)], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create member',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id, CustomValues $custom, MemberCycle $cycle)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Member retrieved successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve member',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateMemberRequest $request, string $id, CustomValues $custom, MemberCycle $cycle)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            if (in_array($member->status, Member::GONE, true)) {
                throw new RuleException("A {$member->status} member cannot be changed.");
            }
            $data = $request->validated();
            // Moving an established member is its own permission-controlled action, with a reason.
            if (isset($data['member_group_id']) && (int) $data['member_group_id'] !== $member->member_group_id && $member->status !== 'forming') {
                throw new RuleException('Use Transfer to move this member to another group.', 'member_group_id');
            }
            DB::transaction(function () use ($member, $data, $request, $custom) {
                $member->update($data);
                $custom->save('member', $member, $request->input('custom_fields'), $request->user()->id);
                $member->events()->create([
                    'event' => 'updated', 'from_status' => $member->status, 'to_status' => $member->status,
                    'user_id' => $request->user()->id, 'occurred_at' => now(),
                ]);
            });
            $this->logActivity('UPDATE', 'Member', "Updated member: {$member->member_no}", $this->loggable($data));

            return response()->json(['status' => 'success', 'message' => 'Member updated successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update member',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id, LeadershipService $leadership)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete members'], 403);
            }

            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            DB::transaction(function () use ($member, $leadership) {
                // The member row first, as loan creation does: a loan cannot be made while this checks.
                $member = Member::lockForUpdate()->findOrFail($member->id);
                app(LoanEligibility::class)->assertCanLeaveService($member, 'delete');
                $leadership->endAll($member, now('Asia/Kolkata')->toDateString(), 'Member deleted');
                $member->delete();
            });
            $this->logActivity('DELETE', 'Member', "Deleted member: {$member->member_no}");

            return response()->json(['status' => 'success', 'message' => 'Member deleted successfully'], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete member',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            if (! in_array($member->status, Status::MEMBER_IN_GROUP, true)) {
                return response()->json(['status' => 'error', 'message' => "A {$member->status} member cannot be switched on or off"], 422);
            }
            DB::transaction(function () use ($member) {
                // The member row first, as loan creation does: the two cannot pass each other.
                $member = Member::lockForUpdate()->findOrFail($member->id);
                $from = $member->status;
                if (! in_array($from, Status::MEMBER_IN_GROUP, true)) {
                    throw new RuleException("A {$from} member cannot be switched on or off");
                }
                if ($from === Status::ACTIVE) {
                    app(LoanEligibility::class)->assertCanLeaveService($member, 'deactivate');
                    // A leader must be active: name someone else first, as before a transfer.
                    $leads = $member->memberships()->whereNull('to_date')->whereNotNull('member_group_id')
                        ->whereIn('role', ['leader', 'vice_leader'])->exists();
                    if ($leads) {
                        throw new RuleException('Replace this member as leader before deactivating them.');
                    }
                }
                $member->status = $from === Status::ACTIVE ? Status::INACTIVE : Status::ACTIVE;
                $member->save();
                $member->events()->create([
                    'event' => 'updated', 'from_status' => $from, 'to_status' => $member->status,
                    'user_id' => auth()->id(), 'occurred_at' => now(),
                ]);
            });
            $this->logActivity('TOGGLE_STATUS', 'Member', "Toggled member status: {$member->member_no}");

            return response()->json(['status' => 'success', 'message' => 'Member status updated successfully', 'data' => $member->fresh()->only('id', 'status')], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle member status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function getMemberList(Request $request)
    {
        try {
            $members = Member::where('status', Status::ACTIVE)
                ->when($request->filled('member_group_id'), fn ($q) => $q->where('member_group_id', $request->member_group_id))
                ->when($request->filled('centre_id'), fn ($q) => $q->whereHas('memberGroup', fn ($g) => $g->where('centre_id', $request->centre_id)))
                ->when($request->filled('search'), fn ($q) => $q->search($request->search))
                ->orderBy('member_no')->limit(500)->get(['id', 'member_group_id', 'member_no', 'name_ta', 'name_en']);
            $members->each->setAppends([]);

            return response()->json(['status' => 'success', 'message' => 'Members retrieved successfully', 'data' => $members], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve members',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function identity(string $id)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $this->logActivity('VIEW', 'Member', "Viewed the identity numbers of member: {$member->member_no}", ['member_id' => $member->id]);
            $clear = fn (?string $value) => $value ? SensitiveValue::decrypt($value) : null;

            return response()->json(['status' => 'success', 'message' => 'Identity retrieved successfully', 'data' => [
                'aadhaar' => $clear($member->aadhaar_enc), 'nominee_aadhaar' => $clear($member->nominee_aadhaar_enc), 'pan' => $clear($member->pan_enc),
                'foreign_id_type' => $member->foreign_id_type, 'foreign_id_number' => $clear($member->foreign_id_enc),
            ]], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve identity',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function previousApplications(string $id, ApplicationHistory $history)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Previous applications retrieved successfully', 'data' => $history->members($member)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve previous applications',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function repaymentRecord(string $id, RepaymentRecord $record)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Repayment record retrieved successfully', 'data' => $record->for($member)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the repayment record',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function restore(string $id, MemberRules $rules, CustomValues $custom, MemberCycle $cycle)
    {
        try {
            $member = Member::onlyTrashed()->find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Deleted member not found'], 404);
            }

            DB::transaction(function () use ($member, $rules) {
                MemberGroup::holdForJoin((int) $member->member_group_id);
                $member->restore();
                $rules->rejoin($member);
                $member->events()->create([
                    'event' => 'updated', 'from_status' => $member->status, 'to_status' => $member->status,
                    'reason' => 'Restored', 'user_id' => auth()->id(), 'occurred_at' => now(),
                ]);
            });
            $this->logActivity('RESTORE', 'Member', "Restored member: {$member->member_no}");

            return response()->json(['status' => 'success', 'message' => 'Member restored successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to restore member',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function bankAccount(string $id)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $this->logActivity('VIEW', 'Member', "Viewed the bank account of member: {$member->member_no}", ['member_id' => $member->id]);
            $account = $member->bank_account_enc ? SensitiveValue::decrypt($member->bank_account_enc) : null;

            return response()->json(['status' => 'success', 'message' => 'Bank account retrieved successfully', 'data' => ['bank_name' => $member->bank_name, 'bank_account' => $account, 'bank_ifsc' => $member->bank_ifsc]], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve bank account',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function exitGroup(ExitGroupRequest $request, string $id, LeadershipService $leadership)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            if (! in_array($member->status, Status::MEMBER_IN_GROUP, true)) {
                return response()->json(['status' => 'error', 'message' => "A {$member->status} member cannot leave a group"], 422);
            }
            $data = $request->validated();
            DB::transaction(function () use ($member, $data, $leadership) {
                $member = Member::lockForUpdate()->findOrFail($member->id);
                if (! in_array($member->status, Status::MEMBER_IN_GROUP, true)) {
                    throw new RuleException("A {$member->status} member cannot leave a group");
                }
                app(LoanEligibility::class)->assertCanLeaveService($member, 'exit');
                $from = $member->status;
                $leadership->endAll($member, $data['left_on'], $data['reason']);
                $member->status = 'exited';
                $member->save();
                $member->events()->create([
                    'event' => 'closed', 'from_status' => $from, 'to_status' => 'exited', 'reason' => $data['reason'],
                    'user_id' => auth()->id(), 'occurred_at' => now(),
                ]);
            });
            $this->logActivity('UPDATE', 'Member', "Member left the group: {$member->member_no}", $data);

            return response()->json(['status' => 'success', 'message' => 'Member left the group', 'data' => $member->fresh()->only('id', 'status')], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to exit member from group',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function transfer(TransferMemberRequest $request, string $id, CustomValues $custom, MemberCycle $cycle)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $data = $request->validated();
            DB::transaction(function () use ($member, $data) {
                $member = Member::lockForUpdate()->findOrFail($member->id);
                if ($member->status !== 'active') {
                    throw new RuleException('Only an active member can be transferred.');
                }
                if ((int) $data['member_group_id'] === $member->member_group_id) {
                    throw new RuleException('The member already belongs to this group.', 'member_group_id');
                }
                MemberGroup::holdForJoin((int) $data['member_group_id']);
                $leads = $member->memberships()->whereNull('to_date')->whereNotNull('member_group_id')
                    ->whereIn('role', ['leader', 'vice_leader'])->exists();
                if ($leads && $member->memberGroup->memberCount($member->id) > 0) {
                    throw new RuleException('Replace this member as leader before the transfer.', 'member_group_id');
                }
                $old = $member->memberGroup->code;
                $member->member_group_id = (int) $data['member_group_id'];
                $member->save();
                $member->memberships()->where('role', 'member')->whereNull('to_date')->update(['reason' => $data['reason']]);
                $member->events()->create([
                    'event' => 'updated', 'from_status' => $member->status, 'to_status' => $member->status,
                    'reason' => Str::limit("Transferred from {$old}: {$data['reason']}", 500, ''),
                    'user_id' => auth('api')->id(), 'occurred_at' => now(),
                ]);
            });
            $this->logActivity('UPDATE', 'Member', "Transferred member: {$member->member_no}", $data);

            return response()->json(['status' => 'success', 'message' => 'Member transferred successfully', 'data' => $this->present($member->fresh(), $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to transfer member',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function riskFlag(RiskFlagRequest $request, string $id)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $data = $request->validated();
            $old = $member->risk_flag;
            $member->risk_flag = $data['risk_flag'];
            $member->save();
            $this->logActivity('UPDATE', 'Member', "Set the risk flag of member: {$member->member_no}", ['old' => $old, 'new' => $data['risk_flag'], 'reason' => $data['reason']]);

            return response()->json(['status' => 'success', 'message' => 'Risk flag saved successfully', 'data' => $member->only('id', 'risk_flag')], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to set risk flag',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function submit(Request $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->submit($member, $request->user());
            $this->logActivity('SUBMITTED', 'Member', "Member submitted: {$member->member_no}");

            return response()->json(['status' => 'success', 'message' => 'Member submitted successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function review(Request $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->review($member, $request->user());
            $this->logActivity('REVIEWED', 'Member', "Member reviewed: {$member->member_no}");

            return response()->json(['status' => 'success', 'message' => 'Member reviewed successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function approve(Request $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->approve($member, $request->user());
            $this->logActivity('APPROVED', 'Member', "Member approved: {$member->member_no}");

            return response()->json(['status' => 'success', 'message' => 'Member approved successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function hold(ReasonRequest $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->hold($member, $request->user(), $request->validated('reason'));
            $this->logActivity('PUT_ON_HOLD', 'Member', "Member put on hold: {$member->member_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Member put on hold successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenRequest(ReasonRequest $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->requestReopen($member, $request->user(), $request->validated('reason'));
            $this->logActivity('REOPEN_REQUESTED', 'Member', "Member reopen requested: {$member->member_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Member reopen requested successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenAccept(ReasonRequest $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->acceptReopen($member, $request->user(), $request->validated('reason'));
            $this->logActivity('REOPENED', 'Member', "Member reopened: {$member->member_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Member reopened successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reopenRefuse(ReasonRequest $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->refuseReopen($member, $request->user(), $request->validated('reason'));
            $this->logActivity('REOPEN_REFUSED', 'Member', "Member reopen refused: {$member->member_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Member reopen refused successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reject(ReasonRequest $request, string $id, MemberCycle $cycle, CustomValues $custom)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            $member = $cycle->reject($member, $request->user(), $request->validated('reason'));
            $this->logActivity('REJECTED', 'Member', "Member rejected: {$member->member_no}", ['reason' => $request->validated('reason')]);

            return response()->json(['status' => 'success', 'message' => 'Member rejected successfully', 'data' => $this->present($member, $custom, $cycle)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to move member through the cycle',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function events(string $id)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Member events retrieved successfully', 'data' => $member->events()->with('user.employee')->get()->map->present()], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve member events',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    private function present(Member $member, CustomValues $custom, MemberCycle $cycle): Member
    {
        $member->load(['memberGroup.centre.branch:id,name,code', 'territory:id,name_en,name_ta', 'events.user']);
        foreach ($cycle->summary($member) as $key => $value) {
            $member->setAttribute($key, $value);
        }
        $member->setAttribute('custom_fields', $custom->present($member));
        $history = app(ApplicationHistory::class)->members($member);
        $member->setAttribute('previous_applications', $history);
        $member->setAttribute('previously_rejected', collect($history)->where('status', 'rejected')->count());

        return $member->load('nationality:id,name,code')->unsetRelation('events');
    }

    /** The clear Aadhaar (member and nominee) and bank account numbers never reach the activity log. */
    private function loggable(array $data): array
    {
        return array_diff_key($data, array_flip(['aadhaar', 'nominee_aadhaar', 'pan', 'foreign_id_number', 'bank_account']));
    }
}

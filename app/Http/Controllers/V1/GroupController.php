<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Centre;
use App\Models\Group;
use App\Models\Member;
use App\Services\Access\BranchScope;
use App\Services\MemberService;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

class GroupController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private BranchScope $scope) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:groups.view', only: ['index', 'show', 'repaymentSettingHistory', 'attendance']),
            new Middleware('permission:groups.create', only: ['store']),
            new Middleware('permission:groups.edit', only: ['update', 'updateRepaymentSettings']),
            new Middleware('permission:groups.delete', only: ['destroy']),
            new Middleware('permission:groups.members.manage', only: ['addMember', 'exitMember']),
        ];
    }

    public function index(Request $request)
    {
        $search = $request->string('search')->trim()->value();

        return $this->success(Group::with(['branch:id,name', 'centre:id,name'])->withCount('members')
            ->whereIn('branch_id', $this->scope->ids())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
            ->orderBy('code')
            ->paginate(min($request->integer('per_page', 15), 100)), 'Groups retrieved');
    }

    public function show(string $id)
    {
        return $this->success($this->find($id), 'Group retrieved');
    }

    public function store(Request $request)
    {
        $group = new Group;
        $this->fill($group, $this->validated($request));
        $this->logActivity('CREATE', 'Group', "Created group: {$group->code}");

        return $this->created($group, 'Group created');
    }

    public function update(Request $request, string $id)
    {
        $group = $this->find($id);
        $data = $this->validated($request, $group);
        abort_if((int) $data['centre_id'] !== (int) $group->centre_id && $group->members()->exists(), 409, 'A group with members cannot move to another centre.');
        $this->fill($group, $data);
        $this->logActivity('UPDATE', 'Group', "Updated group: {$group->code}");

        return $this->success($group, 'Group updated');
    }

    public function destroy(string $id)
    {
        $group = $this->find($id);
        abort_if($group->members()->withTrashed()->exists(), 409, 'This group has member records.');
        $group->delete();
        $this->logActivity('DELETE', 'Group', "Deleted group: {$group->code}");

        return $this->success(message: 'Group deleted');
    }

    public function updateRepaymentSettings(string $id)
    {
        return $this->error('Repayment settings are not built yet.', 501);
    }

    public function repaymentSettingHistory(string $id)
    {
        return $this->error('Repayment settings are not built yet.', 501);
    }

    /** Moves an existing member into this group; a member who had left comes back. */
    public function addMember(Request $request, string $id, MemberService $members)
    {
        $group = $this->find($id);
        $data = $request->validate([
            'member_id' => ['required', 'integer'],
            'joined_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $member = Member::findOrFail($data['member_id']);
        $members->join($member, $group, $data['joined_on'], $request->user()->id);
        $this->logActivity('ADD_MEMBER', 'Group', "Added member {$member->member_no} to group {$group->code}", $data);

        return $this->success(['member_id' => $member->id, 'group_id' => $group->id], 'Member added');
    }

    public function exitMember(Request $request, string $id, string $memberId, MemberService $members)
    {
        $group = $this->find($id);
        $data = $request->validate([
            'left_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $member = Member::where('group_id', $group->id)->findOrFail($memberId);
        $members->exit($member, $data['left_on'], $data['reason']);
        $this->logActivity('EXIT_MEMBER', 'Group', "Member {$member->member_no} left group {$group->code}", $data);

        return $this->success(['member_id' => $member->id], 'Member exited');
    }

    public function attendance(string $id)
    {
        return $this->error('Meeting attendance is not built yet.', 501);
    }

    private function fill(Group $group, array $data): void
    {
        $centre = Centre::findOrFail($data['centre_id']);
        $this->scope->ensure((int) $centre->branch_id);
        $group->forceFill([...$data, 'branch_id' => $centre->branch_id])->save();
    }

    private function validated(Request $request, ?Group $group = null): array
    {
        return $request->validate(self::rules($group));
    }

    /** Shared with the importer, so a row is held to the same rules as the screen. */
    public static function rules(?Group $group = null): array
    {
        return [
            'centre_id' => ['required', 'integer', 'exists:centres,id'],
            'code' => ['required', 'string', 'max:30', Rule::unique('groups', 'code')->ignore($group?->id)],
            'name' => ['nullable', 'string', 'max:120'],
            'gender_policy' => ['required', Rule::in(['female_only', 'male_only', 'mixed'])],
            'formed_on' => ['required', 'date', 'before_or_equal:today'],
            'status' => ['required', Rule::in(['forming', 'active', 'dissolved'])],
        ];
    }

    private function find(string $id): Group
    {
        $group = Group::findOrFail($id);
        $this->scope->ensure((int) $group->branch_id);

        return $group;
    }
}

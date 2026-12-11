<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveMemberRequest;
use App\Http\Resources\MemberResource;
use App\Models\Group;
use App\Models\Member;
use App\Services\Access\AccessContext;
use App\Services\Collection\RepaymentRecordService;
use Illuminate\Support\Facades\DB;
use App\Services\Access\BranchScope;
use App\Services\MemberService;
use App\Support\SensitiveValue;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

class MemberController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    private const RELATIONS = ['branch', 'group.centre', 'district', 'nominee.relationship'];

    public function __construct(private BranchScope $scope, private MemberService $members) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:members.view', only: ['index', 'show', 'photo', 'eligibility', 'scoreHistory', 'repaymentRecord']),
            new Middleware('permission:members.repayment_record.remark', only: ['remark']),
            new Middleware('permission:members.create', only: ['store']),
            new Middleware('permission:members.edit', only: ['update']),
            new Middleware('permission:members.delete', only: ['destroy']),
            new Middleware('permission:members.aadhaar.view_full|members.bank.view_full', only: ['sensitive']),
        ];
    }

    public function index(Request $request)
    {
        $search = $request->string('search')->trim()->value();

        $page = Member::with(self::RELATIONS)
            ->whereIn('branch_id', $this->scope->ids())
            ->when($request->filled('group_id'), fn ($q) => $q->where('group_id', $request->integer('group_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('member_no', 'like', "{$search}%")
                ->orWhere('name_ta', 'like', "%{$search}%")
                ->orWhere('name_en', 'like', "%{$search}%")
                ->orWhere('mobile1', 'like', "{$search}%")
                ->orWhere('aadhaar_last4', $search)))
            ->latest('id')
            ->paginate(min($request->integer('per_page', 15), 100));

        $page->through(fn (Member $member) => (new MemberResource($member))->resolve());

        return $this->success($page, 'Members retrieved');
    }

    public function show(string $id)
    {
        $member = $this->find($id);

        return $this->success([...(new MemberResource($member))->resolve(), 'repayment_record' => app(RepaymentRecordService::class)->for($member->id), 'leadership' => app(\App\Services\LeadershipService::class)->ofMember($member->id)], 'Member retrieved');
    }

    public function store(SaveMemberRequest $request)
    {
        $this->scope->ensure(Group::findOrFail($request->integer('group_id'))->branch_id);
        $member = $this->members->save(new Member, $request->validated(), $request->user()->id);
        $this->logActivity('CREATE', 'Member', "Registered member: {$member->member_no}");

        return $this->created((new MemberResource($member->load(self::RELATIONS)))->resolve(), 'Member registered');
    }

    public function update(SaveMemberRequest $request, string $id)
    {
        $member = $this->find($id);
        if ($request->filled('group_id')) {
            $this->scope->ensure(Group::findOrFail($request->integer('group_id'))->branch_id);
        }
        $member = $this->members->save($member, $request->validated(), $request->user()->id);
        $this->logActivity('UPDATE', 'Member', "Updated member: {$member->member_no}");

        return $this->success(new MemberResource($member->load(self::RELATIONS)), 'Member updated');
    }

    public function destroy(string $id)
    {
        $member = $this->find($id);
        $this->members->delete($member);
        $this->logActivity('DELETE', 'Member', "Deleted member: {$member->member_no}");

        return $this->success(message: 'Member deleted');
    }

    /** Full Aadhaar and bank account. Each part needs its own permission and every view is logged. */
    public function sensitive(Request $request, string $id)
    {
        $member = $this->find($id);
        $user = $request->user();
        $data = [];

        if ($user->can('members.aadhaar.view_full') && $member->aadhaar_enc) {
            $data['aadhaar'] = SensitiveValue::decrypt($member->aadhaar_enc);
        }
        if ($user->can('members.bank.view_full') && $member->bank_account_enc) {
            $data['bank_account'] = SensitiveValue::decrypt($member->bank_account_enc);
        }
        $this->logActivity('REVEAL_SENSITIVE', 'Member', "Viewed full numbers of member: {$member->member_no}", ['fields' => array_keys($data)]);

        return $this->success((object) $data, 'Numbers retrieved');
    }

    public function photo(string $id, string $type)
    {
        abort_unless(in_array($type, MemberService::PHOTOS, true), 404);
        $path = $this->members->photoPath($this->find($id), $type);
        abort_unless($path && Storage::disk('private')->exists($path), 404, 'Photo not found');

        return Storage::disk('private')->response($path);
    }

    public function repaymentRecord(string $id, RepaymentRecordService $records)
    {
        return $this->success($records->for($this->find($id)->id), 'Repayment record retrieved');
    }

    /** A manual remark, optionally with a flag. Remarks are only added, so the history stays. */
    public function remark(Request $request, string $id, RepaymentRecordService $records)
    {
        $member = $this->find($id);
        $data = $request->validate(['flag' => ['nullable', 'in:GOOD,WATCH,HIGH_RISK'], 'reason' => ['required', 'string', 'max:500']]);
        AccessContext::assertWritable((int) $member->branch_id);
        DB::table('member_remarks')->insert($data + ['member_id' => $member->id, 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->logActivity('REMARK', 'Member', "Added a repayment remark: {$member->member_no}", $data);

        return $this->created($records->for($member->id), 'Remark saved');
    }

    public function eligibility(string $id)
    {
        return $this->error('Eligibility scoring is not built yet.', 501);
    }

    public function scoreHistory(string $id)
    {
        return $this->error('Credit score history is not built yet.', 501);
    }

    private function find(string $id): Member
    {
        $member = Member::with(self::RELATIONS)->findOrFail($id);
        $this->scope->ensure($member->branch_id);

        return $member;
    }
}

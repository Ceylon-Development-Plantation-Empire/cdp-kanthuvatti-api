<?php

use App\Exceptions\RuleException;
use App\Models\Centre;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Membership;
use App\Models\Setting;
use Database\Seeders\ApprovalLevelSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CdpRepaymentPlanSeeder;

/**
 * Phase 1 (regression only): what the system does today for the rules the next phases build on. Nothing here
 * changes behaviour. A loan that was written off is deliberately not covered: Phase 2 changes that rule.
 */
const P1_PERMISSIONS = ['Loan Index', 'Loan Create', 'Loan Update', 'Group Loan Index', 'Group Loan Create', 'Member Index', 'Member Create', 'Member Update'];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00'); // a Monday
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $this->plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->user = actingAsWithPermissions(P1_PERMISSIONS, 'Phase1');
    $this->member = activeMember($this->place);
});

/** A second group in the same centre. */
function p1SecondGroup(): MemberGroup
{
    return MemberGroup::create([
        'centre_id' => test()->place['centre']->id, 'code' => 'B1C01G02', 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01',
    ]);
}

function p1Loan(?int $memberId = null): int
{
    return test()->postJson('/api/v1/loans', [
        'member_id' => $memberId ?? test()->member->id, 'repayment_plan_id' => test()->plan->id, 'principal' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
}

/** A second loan row for the member written straight into the table: no service, no model, no rule but the database's. */
function p1RawSecondLoan(int $loanId, string $status): void
{
    $row = (array) DB::table('loans')->where('id', $loanId)->first();
    unset($row['id'], $row['open_marker']);
    DB::table('loans')->insert(['loan_no' => "RAW-{$loanId}-{$status}", 'legacy_no' => null, 'status' => $status] + $row);
}

// ---------------------------------------------------------------- 1. an open loan keeps a member in the group

it('refuses to move a member with an open loan to another group, and leaves everything as it was', function () {
    $other = p1SecondGroup();
    $loan = p1Loan();
    $spells = Membership::where('member_id', $this->member->id)->count();

    $member = Member::findOrFail($this->member->id);
    $member->member_group_id = $other->id;

    expect(fn () => $member->save())->toThrow(RuleException::class, 'A member with an open loan cannot move to another group.')
        ->and(Member::find($this->member->id)->member_group_id)->toBe($this->place['group']->id)
        ->and(Membership::where('member_id', $this->member->id)->count())->toBe($spells)
        ->and(Loan::find($loan)->status)->toBe('forming');
});

it('lets the same member move once the loan is no longer open, closing the old spell and opening a new one', function () {
    $other = p1SecondGroup();
    $loan = p1Loan();
    DB::table('loans')->where('id', $loan)->update(['status' => 'cancelled']);

    $member = Member::findOrFail($this->member->id);
    $member->member_group_id = $other->id;
    $member->save();

    $spells = Membership::where('member_id', $this->member->id)->where('role', 'member')->orderBy('id')->get();
    expect($member->fresh()->member_group_id)->toBe($other->id)
        ->and($spells)->toHaveCount(2)
        ->and($spells[0]->to_date)->not->toBeNull()
        ->and($spells[1]->to_date)->toBeNull()
        ->and($spells[1]->member_group_id)->toBe($other->id);
});

// ---------------------------------------------------------------- 2. the database refuses a second open loan

it('refuses a second open loan for a member at the database, whatever status the first one has', function (string $status) {
    $loan = p1Loan();
    DB::table('loans')->where('id', $loan)->update(['status' => $status]);

    expect(fn () => p1RawSecondLoan($loan, 'forming'))->toThrow(QueryException::class);
    expect(DB::table('loans')->where('member_id', $this->member->id)->count())->toBe(1);
})->with(['forming', 'review', 'in_approval', 'approved', 'on_hold', 'disbursed']);

it('allows a new loan beside a loan that has ended', function (string $status) {
    $loan = p1Loan();
    DB::table('loans')->where('id', $loan)->update(['status' => $status]);

    p1RawSecondLoan($loan, 'forming');

    expect(DB::table('loans')->where('member_id', $this->member->id)->count())->toBe(2);
})->with(['closed', 'rejected', 'cancelled']);

it('refuses a second open loan through the API, with the member named', function () {
    p1Loan();

    $this->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertStatus(422)->assertJsonPath('errors.0.field', 'member_id');
    expect(Loan::where('member_id', $this->member->id)->count())->toBe(1);
});

// ---------------------------------------------------------------- 3. memberships: one open spell, one open holder

/** @return array<string, mixed> */
function p1Spell(int $memberId, ?int $groupId, string $role, ?string $to = null): array
{
    return [
        'member_id' => $memberId, 'member_group_id' => $groupId, 'centre_id' => null, 'role' => $role, 'from_date' => '2026-03-01',
        'to_date' => $to, 'changed_by' => test()->user->id, 'created_at' => now(), 'updated_at' => now(),
    ];
}

it('refuses a second open membership spell for one member at the database', function () {
    expect(Membership::where('member_id', $this->member->id)->where('role', 'member')->whereNull('to_date')->count())->toBe(1);

    expect(fn () => DB::table('memberships')->insert(p1Spell($this->member->id, $this->place['group']->id, 'member')))->toThrow(QueryException::class);

    // Once the old spell is closed a new one may open.
    DB::table('memberships')->where('member_id', $this->member->id)->where('role', 'member')->update(['to_date' => '2026-03-01']);
    DB::table('memberships')->insert(p1Spell($this->member->id, $this->place['group']->id, 'member'));
    expect(Membership::where('member_id', $this->member->id)->where('role', 'member')->whereNull('to_date')->count())->toBe(1);
});

it('refuses a second open holder of one leader role in a group at the database, and lets another role or a closed term through', function () {
    $second = activeMember($this->place, 2);
    $group = $this->place['group']->id;
    DB::table('memberships')->insert(p1Spell($this->member->id, $group, 'leader'));

    expect(fn () => DB::table('memberships')->insert(p1Spell($second->id, $group, 'leader')))->toThrow(QueryException::class);

    DB::table('memberships')->insert(p1Spell($second->id, $group, 'secretary'));          // a different role
    DB::table('memberships')->insert(p1Spell($second->id, $group, 'leader', '2026-04-01')); // a closed term keeps no key
    expect(Membership::where('member_group_id', $group)->where('role', 'leader')->count())->toBe(2)
        ->and(Membership::where('member_group_id', $group)->where('role', 'leader')->whereNull('to_date')->count())->toBe(1);
});

it('keeps one open holder of a role per group, so two groups can each have a leader', function () {
    $other = p1SecondGroup();
    $second = Member::create(memberPayload($this->place, ['member_group_id' => $other->id], 2) + ['member_no' => 'M-2']);
    DB::table('memberships')->insert(p1Spell($this->member->id, $this->place['group']->id, 'leader'));
    DB::table('memberships')->insert(p1Spell($second->id, $other->id, 'leader'));

    expect(Membership::where('role', 'leader')->whereNull('to_date')->count())->toBe(2);
});

// ---------------------------------------------------------------- 4. group and centre limits

it('takes members up to the group maximum and refuses the next, and a member who has left frees a place', function () {
    Setting::put('group.max_members', 3); // the member made in beforeEach is the first of three
    $this->postJson('/api/v1/members', memberPayload($this->place, n: 2))->assertCreated();
    $this->postJson('/api/v1/members', memberPayload($this->place, n: 3))->assertCreated();

    $this->postJson('/api/v1/members', memberPayload($this->place, n: 4))
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'member_group_id')->assertJsonPath('errors.0.messages.0', 'This group is full.');

    Member::whereKey($this->member->id)->update(['status' => 'exited']);
    $this->postJson('/api/v1/members', memberPayload($this->place, n: 4))->assertCreated();
});

it('refuses a member when the centre is full, although the group still has room', function () {
    Setting::put('centre.max_members', 2);
    $other = p1SecondGroup();
    Member::create(memberPayload($this->place, ['member_group_id' => $other->id], 2) + ['member_no' => 'M-2']);

    // The centre holds the member of the first group and the member of the second: that is its maximum.
    $this->postJson('/api/v1/members', memberPayload($this->place, n: 3))
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'member_group_id')->assertJsonPath('errors.0.messages.0', 'This centre is full.');
    expect(Centre::find($this->place['centre']->id)->memberCount())->toBe(2);
});

it('needs a group loan to name no fewer than the minimum and no more than the maximum members', function () {
    $members = collect([$this->member, activeMember($this->place, 2), activeMember($this->place, 3)]);
    Setting::put('group.min_members', 2);
    Setting::put('group.max_members', 2); // set after the three members exist: it limits loans, not the group's existing size
    $body = fn (array $ids) => [
        'member_group_id' => $this->place['group']->id, 'member_ids' => $ids, 'repayment_plan_id' => $this->plan->id,
        'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ];

    $this->postJson('/api/v1/group-loans', $body([$members[0]->id]))
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'member_ids')->assertJsonPath('errors.0.messages.0', 'A group loan needs 2 to 2 members.');
    $this->postJson('/api/v1/group-loans', $body($members->pluck('id')->all()))
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'member_ids');
    expect(Loan::count())->toBe(0);

    $this->postJson('/api/v1/group-loans', $body([$members[0]->id, $members[1]->id]))->assertCreated()->assertJsonCount(2, 'data.loans');
});

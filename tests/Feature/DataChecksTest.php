<?php

use App\Models\Loan;
use App\Models\MemberGroup;
use App\Models\Setting;
use Database\Seeders\ApprovalLevelSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\CdpRepaymentPlanSeeder;
use Tests\Support\Phase1DataChecks;

/**
 * The Phase 1 data-readiness queries, run on fixtures only. Each query must find exactly the rows planted for it
 * and none of the decoys, and none may be able to write.
 */
beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00');
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $this->plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->user = actingAsWithPermissions(['Loan Index', 'Loan Create', 'Group Loan Index', 'Group Loan Create'], 'Checks');
});

function dcRun(string $name, int $min = 5, int $max = 15): array
{
    expect(DB::connection()->getDatabaseName())->toBe('kanthuvatti_pest'); // every query of this file runs here only

    return DB::select(Phase1DataChecks::all()[$name]['sql'], Phase1DataChecks::bindings($name, $min, $max));
}

function dcLoan(int $memberId): int
{
    return test()->postJson('/api/v1/loans', [
        'member_id' => $memberId, 'repayment_plan_id' => test()->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
}

function dcStatus(int $loanId, string $status): void
{
    DB::table('loans')->where('id', $loanId)->update(['status' => $status]);
}

function dcInstalment(int $loanId, int $no, string $due, string $paid, string $status): void
{
    DB::table('loan_installments')->insert([
        'loan_id' => $loanId, 'installment_no' => $no, 'stage_no' => 1, 'due_date' => '2027-01-0'.$no, 'principal_due' => $due, 'interest_due' => '0',
        'fee_due' => '0', 'principal_paid' => $paid, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('holds only single SELECT statements, so no query can change anything', function () {
    foreach (Phase1DataChecks::all() as $name => $query) {
        $sql = trim($query['sql']);
        expect($sql)->toStartWith('SELECT')->and($sql)->not->toContain(';')
            ->and(preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|REPLACE|GRANT)\b/i', $sql))->toBe(0, "{$name} must not write");
    }
});

it('finds members with several loans that are not closed, rejected or cancelled', function () {
    $one = activeMember($this->place, 1);
    $two = activeMember($this->place, 2);
    $three = activeMember($this->place, 3);
    $first = dcLoan($one->id);
    dcStatus($first, 'written_off');
    $second = dcLoan($one->id); // possible only because a written-off loan frees the member today
    dcLoan($two->id);          // one open loan: not listed
    $ended = dcLoan($three->id);
    dcStatus($ended, 'closed');
    dcLoan($three->id);         // a closed loan and an open one: not listed

    $rows = dcRun('members_with_several_non_closed_loans');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->member_id)->toBe($one->id)->and((int) $rows[0]->loans)->toBe(2)
        ->and($rows[0]->loan_list)->toContain('(written_off)')->toContain('(forming)');
});

it('finds written-off loans that still have an unpaid amount, and whether the member has another open loan', function () {
    $owing = activeMember($this->place, 1);
    $settled = activeMember($this->place, 2);
    $waived = activeMember($this->place, 3);
    $open = dcLoan($owing->id);
    dcStatus($open, 'written_off');
    // The member borrowed again after the write-off. Made before the unpaid instalments exist: a member who owes on a
    // written-off loan can no longer be given a loan through the API, and this query is for data from before that rule.
    $second = dcLoan($owing->id);
    dcInstalment($open, 1, '500.00', '200.00', 'partial');
    dcInstalment($open, 2, '500.00', '0.00', 'due');
    $paid = dcLoan($settled->id);
    dcStatus($paid, 'written_off');
    dcInstalment($paid, 1, '500.00', '500.00', 'paid'); // written off with nothing left: not listed
    $gone = dcLoan($waived->id);
    dcStatus($gone, 'written_off');
    dcInstalment($gone, 1, '500.00', '0.00', 'waived'); // waived is not unpaid: not listed

    $rows = dcRun('written_off_loans_with_unpaid_instalments');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->loan_id)->toBe($open)->and((float) $rows[0]->unpaid)->toBe(800.0)
        ->and((int) $rows[0]->member_has_another_open_loan)->toBe(1)
        ->and(Loan::find($second)->status)->toBe('forming');
});

it('finds active groups with no current leader, and ignores groups that are closed or already led', function () {
    $led = $this->place['group'];
    $bare = MemberGroup::create(['centre_id' => $this->place['centre']->id, 'code' => 'B1C01G02', 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01']);
    MemberGroup::create(['centre_id' => $this->place['centre']->id, 'code' => 'B1C01G03', 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01', 'is_active' => false]);
    MemberGroup::create(['centre_id' => $this->place['centre']->id, 'code' => 'B1C01G04', 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01', 'dissolved_on' => '2026-06-01']);
    $leader = activeMember($this->place, 1);
    $former = activeMember($this->place, 2);
    $row = fn (int $memberId, int $groupId, ?string $to) => DB::table('memberships')->insert([
        'member_id' => $memberId, 'member_group_id' => $groupId, 'role' => 'leader', 'from_date' => '2026-03-01', 'to_date' => $to,
        'changed_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $row($leader->id, $led->id, null);
    $row($former->id, $bare->id, '2026-05-01'); // a term that has ended is not a current leader

    $rows = dcRun('active_groups_without_a_leader');

    expect(array_map(fn ($r) => $r->code, $rows))->toBe(['B1C01G02']);
});

it('finds members who hold more than one current leadership role', function () {
    $double = activeMember($this->place, 1);
    $single = activeMember($this->place, 2);
    $past = activeMember($this->place, 3);
    $group = $this->place['group']->id;
    $row = fn (int $memberId, string $role, ?string $to = null) => DB::table('memberships')->insert([
        'member_id' => $memberId, 'member_group_id' => $group, 'role' => $role, 'from_date' => '2026-03-01', 'to_date' => $to,
        'changed_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $row($double->id, 'leader');
    $row($double->id, 'secretary');
    $row($single->id, 'treasurer');
    $row($past->id, 'leader', '2026-04-01'); // ended
    $row($past->id, 'centre_leader'); // one current role only

    $rows = dcRun('members_holding_several_leadership_roles');

    expect($rows)->toHaveCount(1)->and($rows[0]->member_id)->toBe($double->id)->and((int) $rows[0]->roles)->toBe(2)
        ->and($rows[0]->role_list)->toContain('leader of group')->toContain('secretary of group');
});

it('finds active groups below the minimum or above the maximum size, counting only members who still belong', function () {
    $group = fn (string $code) => MemberGroup::create(['centre_id' => $this->place['centre']->id, 'code' => $code, 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01']);
    $small = $this->place['group'];  // 1 member: below 2
    $big = $group('B1C01G02');       // 4 members: above 3
    $fine = $group('B1C01G03');      // 2 members, one of them has left: 1 counts, so below 2 as well
    $right = $group('B1C01G04');     // 3 members: inside the limits
    $closed = $group('B1C01G05');
    $n = 0;
    $add = function (MemberGroup $g, int $count, string $status = 'active') use (&$n) {
        foreach (range(1, $count) as $_) {
            $n++;
            App\Models\Member::create(memberPayload($this->place, ['member_group_id' => $g->id], $n) + ['member_no' => "M-{$n}"]);
            App\Models\Member::where('member_no', "M-{$n}")->update(['status' => $status]);
        }
    };
    Setting::put('group.max_members', 20); // the limits under test are bound below; the members are made under this roomy one
    $add($small, 1);
    $add($big, 4);
    $add($fine, 1);
    $add($fine, 1, 'exited');
    $add($right, 3);
    $add($closed, 1);
    $closed->update(['is_active' => false]); // closed only after its member joined: it is out of scope, whatever its size

    $rows = collect(dcRun('active_groups_outside_the_size_limits', min: 2, max: 3))->keyBy('code');

    expect($rows->keys()->all())->toBe(['B1C01G01', 'B1C01G02', 'B1C01G03'])
        ->and($rows['B1C01G01']->problem)->toBe('below minimum')
        ->and($rows['B1C01G02']->problem)->toBe('above maximum')->and((int) $rows['B1C01G02']->members)->toBe(4)
        ->and($rows['B1C01G03']->problem)->toBe('below minimum')->and((int) $rows['B1C01G03']->members)->toBe(1);
});

it('finds members whose share of a group loan is not yet finished', function () {
    Setting::put('group.min_members', 2);
    $a = activeMember($this->place, 1);
    $b = activeMember($this->place, 2);
    $c = activeMember($this->place, 3);
    $id = $this->postJson('/api/v1/group-loans', [
        'member_group_id' => $this->place['group']->id, 'member_ids' => [$a->id, $b->id], 'repayment_plan_id' => $this->plan->id,
        'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
    dcLoan($c->id); // an individual loan has no group-loan share: not listed
    $shares = Loan::where('group_loan_id', $id)->orderBy('id')->get();
    dcStatus($shares[1]->id, 'cancelled'); // one share ended: not listed

    $rows = dcRun('members_with_an_unfinished_group_loan_share');

    expect($rows)->toHaveCount(1)->and($rows[0]->member_id)->toBe($shares[0]->member_id)->and((int) $rows[0]->group_loan_id)->toBe($id);
});

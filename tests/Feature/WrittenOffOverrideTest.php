<?php

use App\Models\ActivityLog;
use App\Models\Loan;
use App\Models\LoanEligibilityOverride;
use App\Models\LoanInstallment;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoanEligibility;
use App\Services\PaymentService;
use Database\Seeders\ApprovalLevelSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CdpRepaymentPlanSeeder;

/**
 * A member who still owes on a written-off loan can have a loan made, but it cannot go through the cycle
 * until someone who holds the override permission approves an exception, for that loan only.
 * Every user here has exactly the permissions the test names; a role name decides nothing.
 */
const WO_STAFF = [
    'Loan Index', 'Loan Create', 'Loan Update', 'Loan Submit', 'Loan Review', 'Loan Approve Level 1', 'Loan Approve Level 2', 'Loan Disburse', 'Loan Cancel',
    'Loan Put On Hold', 'Group Loan Index', 'Group Loan Create', 'Collection Direct Payment', 'Collection Reverse',
];
const WO_PERM = 'Loan Written Off Override';

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00'); // a Monday
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $this->plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->staff = actingAsWithPermissions(WO_STAFF, 'Staff');
    $this->member = activeMember($this->place, 1);
    // A loan of another member, with its events: written-off loans below are copies of it.
    $this->other = activeMember($this->place, 9);
    $this->template = woLoanFor($this->other->id);
    foreach (['submit', 'review', 'approve', 'approve'] as $step) {
        test()->postJson("/api/v1/loans/{$this->template}/{$step}")->assertOk();
    }
    test()->postJson("/api/v1/loans/{$this->template}/disburse", ['payout_mode' => 'cash'])->assertOk();
});

function woLoanFor(int $memberId, array $extra = []): int
{
    $id = test()->postJson('/api/v1/loans', $extra + [
        'member_id' => $memberId, 'repayment_plan_id' => test()->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
    signedForm($id);

    return $id;
}

/** A written-off loan of the member that still owes exactly $left rupees (a copy of the template, and its events). */
function woOwing(Member $member, string $left): int
{
    $row = (array) DB::table('loans')->find(test()->template);
    unset($row['id'], $row['open_marker']);
    $row['member_id'] = $member->id;
    $row['member_group_id'] = $member->member_group_id;
    $row['loan_no'] = 'WO-'.(DB::table('loans')->count() + 100).'-'.$member->id;
    $row['status'] = 'written_off';
    $id = DB::table('loans')->insertGetId($row);
    foreach (DB::table('loan_events')->where('loan_id', test()->template)->get() as $event) {
        $copy = (array) $event;
        unset($copy['id']);
        DB::table('loan_events')->insert(['loan_id' => $id] + $copy);
    }
    $remaining = \Brick\Math\BigDecimal::of($left);
    for ($no = 1; $no <= 40; $no++) {
        $principal = \Brick\Math\BigDecimal::of('800');
        $interest = \Brick\Math\BigDecimal::of('180');
        $due = $principal->plus($interest);
        if ($remaining->isLessThanOrEqualTo(0)) {
            $paidP = $principal;
            $paidI = $interest;
            $status = 'paid';
        } else {
            $out = $remaining->isGreaterThan($due) ? $due : $remaining;
            $remaining = $remaining->minus($out);
            $outP = $out->isGreaterThan($principal) ? $principal : $out;
            $outI = $out->minus($outP);
            $paidP = $principal->minus($outP);
            $paidI = $interest->minus($outI);
            $status = $out->isEqualTo($due) ? 'due' : 'partial';
        }
        DB::table('loan_installments')->insert([
            'loan_id' => $id, 'installment_no' => $no, 'stage_no' => 1, 'due_date' => now()->addWeeks($no)->toDateString(),
            'principal_due' => '800.00', 'interest_due' => '180.00', 'fee_due' => '0.00',
            'principal_paid' => (string) $paidP->toScale(2), 'interest_paid' => (string) $paidI->toScale(2), 'fee_paid' => '0.00',
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $id;
}

function woOwed(int $loanId): string
{
    return (string) PaymentService::total(LoanInstallment::where('loan_id', $loanId)->open()->get());
}

/** Reversing a payment is for a Super Admin (an existing rule); the signed-in user is put back afterwards. */
function woReverse(int $paymentId): void
{
    $back = $GLOBALS['signed_in_user'];
    $admin = actingAsWithPermissions(['Collection Reverse'], 'ReverseOnly');
    asSuperAdmin($admin);
    test()->postJson("/api/v1/loan-payments/{$paymentId}/reverse", ['reason' => 'Wrong entry'])->assertCreated();
    signIn($back->fresh());
}

function woSteps(int $id): void
{
    foreach (['submit', 'review', 'approve', 'approve'] as $step) {
        test()->postJson("/api/v1/loans/{$id}/{$step}")->assertOk();
    }
}

function woApprover(array $permissions = [WO_PERM], string $role = 'Cashier'): User
{
    return actingAsWithPermissions($permissions, $role);
}

function woOverride(int $loanId, ?string $reason = 'Management reviewed the case')
{
    return test()->postJson("/api/v1/loans/{$loanId}/written-off-override", $reason === null ? [] : ['reason' => $reason]);
}

// ---- eligibility -----------------------------------------------------------------------------

it('lets a member with no written-off loan borrow normally', function () {
    $id = woLoanFor($this->member->id);
    woSteps($id);
    $this->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'])->assertOk();
    expect(LoanEligibilityOverride::count())->toBe(0);
});

it('does not block a member whose written-off loan is paid in full, and leaves its status alone', function () {
    $old = woOwing($this->member, '0');
    $id = woLoanFor($this->member->id);
    $this->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.eligibility.requires_override', false);
    woSteps($id);
    expect(Loan::find($old)->status)->toBe('written_off');
});

it('lets the loan be made but stops it at the next step, for any balance above zero', function (string $left) {
    $old = woOwing($this->member, $left);
    $id = woLoanFor($this->member->id); // Option B: made, flagged, stopped at submit
    $this->getJson("/api/v1/loans/{$id}")
        ->assertJsonPath('data.eligibility.requires_override', true)
        ->assertJsonPath('data.eligibility.written_off_balance', number_format((float) $left, 2, '.', ''))
        ->assertJsonPath('data.eligibility.written_off_loans.0.id', $old)
        ->assertJsonPath('data.eligibility.can_override', false);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422)
        ->assertJsonPath('message', 'This member has an outstanding written-off loan balance of ₹'.number_format((float) $left, 2, '.', '').'. A new loan requires an authorised override.');
    expect(Loan::find($id)->status)->toBe('forming');
})->with(['1.00', '100.00', '5000.00', '25000.00']);

it('measures the balance with the existing figure, through recovery payments and their reversal', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    $blocked = fn (string $left) => $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422)->assertJsonFragment(['message' => "This member has an outstanding written-off loan balance of ₹{$left}. A new loan requires an authorised override."]);

    $first = $this->postJson("/api/v1/loans/{$old}/payments", ['amount' => '500'])->assertCreated()->json('data.id');
    expect(woOwed($old))->toBe('1000.00');
    $blocked('1000.00');
    $second = $this->postJson("/api/v1/loans/{$old}/payments", ['amount' => '1000'])->assertCreated()->json('data.id');
    expect(woOwed($old))->toBe('0.00')->and(Loan::find($old)->status)->toBe('written_off');
    $this->postJson("/api/v1/loans/{$id}/submit")->assertOk(); // fully recovered: no longer blocks
    woReverse($second);
    expect(woOwed($old))->toBe('1000.00');
    $this->postJson("/api/v1/loans/{$id}/review")->assertStatus(422); // a reversal brings the block back at the next step
    unset($first);
});

it('checks a loan that was already waiting at the next step, and never counts the loan against itself', function () {
    $id = woLoanFor($this->member->id);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertOk(); // no debt yet
    woOwing($this->member, '2500'); // a written-off balance turns up while the loan waits
    $this->postJson("/api/v1/loans/{$id}/review")->assertStatus(422)->assertJsonFragment(['message' => 'This member has an outstanding written-off loan balance of ₹2500.00. A new loan requires an authorised override.']);
    expect(Loan::find($id)->status)->toBe('review');
    expect(LoanEligibility::class)->toBeString();
    $this->postJson("/api/v1/loans/{$id}/hold", ['reason' => 'x'])->assertOk(); // other actions are not stopped
});

it('stops every step: submit, review, approve and disburse', function () {
    $old = woOwing($this->member, '3000');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertOk();
    woSteps($id);
    // A reversal-like rise after approval: another written-off loan appears before payout.
    woOwing($this->member, '10');
    $this->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'])->assertStatus(422)
        ->assertJsonFragment(['message' => "The override approved for this loan no longer covers the member's written-off balance of ₹3010.00. Approve the override again."]);
    expect(Loan::find($id)->status)->toBe('approved')->and(woOwed($old))->toBe('3000.00');
});

// ---- the exception ---------------------------------------------------------------------------

it('lets the permission holder approve once, lets the loan through, and leaves the old debt alone', function () {
    $old = woOwing($this->member, '25000');
    $id = woLoanFor($this->member->id);
    $debtBefore = DB::table('loan_installments')->where('loan_id', $old)->orderBy('id')->get()->toArray();
    $approver = woApprover(['Loan Written Off Override', ...WO_STAFF]);
    $this->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.eligibility.can_override', true);

    woOverride($id, '  Management approved after review  ')->assertOk()
        ->assertJsonPath('data.eligibility.requires_override', false)
        ->assertJsonPath('data.eligibility.override.approved', true)
        ->assertJsonPath('data.eligibility.override.reason', 'Management approved after review');
    woSteps($id);
    $this->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'])->assertOk();

    $row = LoanEligibilityOverride::sole();
    expect($row->only('loan_id', 'member_id', 'written_off_loan_id', 'approved_by', 'status', 'granted_at_status'))->toBe([
        'loan_id' => $id, 'member_id' => $this->member->id, 'written_off_loan_id' => $old, 'approved_by' => $approver->id, 'status' => 'valid', 'granted_at_status' => 'forming',
    ])->and($row->balance_at_approval)->toBe('25000.00')->and($row->reason)->toBe('Management approved after review')
        ->and($row->loan_no)->toBe(Loan::find($id)->loan_no)->and($row->approved_at)->not->toBeNull();
    expect(DB::table('loan_installments')->where('loan_id', $old)->orderBy('id')->get()->toArray())->toEqual($debtBefore)
        ->and(woOwed($old))->toBe('25000.00')->and(Loan::find($old)->status)->toBe('written_off');
    expect(ActivityLog::where('action', 'OVERRIDE')->where('module', 'Loan')->count())->toBe(1);
    $log = ActivityLog::where('action', 'OVERRIDE')->first();
    expect($log->user_id)->toBe($approver->id)->and($log->payload['reason'])->toBe('Management approved after review')->and($log->payload['member_id'])->toBe($this->member->id);
});

it('covers one loan only, not the next one of the same member', function () {
    woOwing($this->member, '4000');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertOk();
    $this->postJson("/api/v1/loans/{$id}/cancel", ['reason' => 'x'])->assertOk();
    $next = woLoanFor($this->member->id);
    $this->postJson("/api/v1/loans/{$next}/submit")->assertStatus(422);
    expect(LoanEligibilityOverride::where('loan_id', $next)->count())->toBe(0);
});

it('refuses a missing, empty or blank reason and one over 500 characters', function (?string $reason) {
    woOwing($this->member, '100');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id, $reason)->assertStatus(422);
    expect(LoanEligibilityOverride::count())->toBe(0);
})->with([null, '', '   ', "\t \n", str_repeat('x', 501)]);

it('answers a blank reason with the message the user sees', function () {
    woOwing($this->member, '100');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id, '   ')->assertStatus(422)->assertJsonFragment(['A reason is required to approve this loan eligibility override.']);
    woOverride($id, str_repeat('x', 500))->assertOk();
});

it('refuses an approval by someone without the permission, whatever the role is called', function () {
    woOwing($this->member, '100');
    $id = woLoanFor($this->member->id);
    foreach (['Staff', 'Super Admin', 'Admin', 'Manager'] as $role) {
        $user = actingAsWithPermissions(WO_STAFF, $role);
        woOverride($id)->assertForbidden();
    }
    expect(LoanEligibilityOverride::count())->toBe(0);
});

it('lets a Super Admin role holder through only when it holds the permission itself', function () {
    woOwing($this->member, '100');
    $id = woLoanFor($this->member->id);
    $admin = actingAsWithPermissions(WO_STAFF, 'Super Admin');
    asSuperAdmin($admin);
    woOverride($id)->assertForbidden();
    Role::where('name', 'Super Admin')->first()->givePermissionTo(Permission::where('name', WO_PERM)->first());
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    signIn($admin->fresh());
    woOverride($id)->assertOk();
});

it('lets anyone with the permission approve, through any role, and stops when the role no longer gives it', function () {
    woOwing($this->member, '100');
    $id = woLoanFor($this->member->id);
    // Two roles, one of which grants it.
    $user = actingAsWithPermissions(WO_STAFF, 'Staff');
    $giver = Role::firstOrCreate(['name' => 'Branch Auditor', 'guard_name' => 'api']);
    Permission::firstOrCreate(['name' => WO_PERM, 'guard_name' => 'api'], ['group_name' => 'Loan Management Permissions']);
    $giver->syncPermissions([WO_PERM]);
    $user->assignRole($giver);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    signIn($user->fresh());
    woOverride($id)->assertOk();

    // The same user, a second loan: the role is taken away.
    $this->postJson("/api/v1/loans/{$id}/cancel", ['reason' => 'x'])->assertOk();
    $next = woLoanFor($this->member->id);
    $user->removeRole($giver);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    signIn($user->fresh());
    woOverride($next)->assertForbidden();

    // A different role, the permission given to it afterwards, works at once.
    $other = actingAsWithPermissions(['Loan Index'], 'Teller');
    woOverride($next)->assertForbidden();
    Role::where('name', 'Teller')->first()->givePermissionTo(WO_PERM);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    signIn($other->fresh());
    woOverride($next)->assertOk();
});

it('is not given to Super Admin by the seeder, and keeps it where an administrator gave it', function () {
    DB::table('approval_levels')->delete();
    Permission::query()->delete();
    Role::query()->delete();
    $this->seed(Database\Seeders\PermissionsSeeder::class);
    $admin = Role::where('name', 'Super Admin')->first();
    expect($admin->permissions->pluck('name'))->not->toContain(WO_PERM)->and($admin->permissions->count())->toBeGreaterThan(50);
    expect(Permission::where('name', WO_PERM)->count())->toBe(1);
    $admin->givePermissionTo(WO_PERM);
    $this->seed(Database\Seeders\PermissionsSeeder::class);
    expect(Role::where('name', 'Super Admin')->first()->fresh()->permissions->pluck('name'))->toContain(WO_PERM);
});

it('does not trust the browser: the permission, member, balance and approval are read on the server', function () {
    $old = woOwing($this->member, '700');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertOk();
    $this->postJson("/api/v1/loans/{$id}/written-off-override", [
        'reason' => 'again', 'member_id' => 999, 'written_off_loan_id' => 1, 'balance' => '1', 'status' => 'valid', 'approved_by' => 1,
    ])->assertStatus(422); // already covered: nothing else is read from the request
    $row = LoanEligibilityOverride::sole();
    expect($row->balance_at_approval)->toBe('700.00')->and($row->member_id)->toBe($this->member->id)->and($row->written_off_loan_id)->toBe($old);
});

it('refuses a repeated approval, and a second at once finds the first', function () {
    woOwing($this->member, '700');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertOk();
    woOverride($id)->assertStatus(422)->assertJsonFragment(['message' => 'This loan already has a valid written-off override.']);
    expect(LoanEligibilityOverride::count())->toBe(1);
});

it('refuses an override where there is no written-off balance', function () {
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertStatus(422)->assertJsonFragment(['message' => 'This member has no written-off balance, so no override is needed.']);
});

it('approves in forming, review, in approval and approved, and not after payout', function () {
    $old = woOwing($this->member, '900');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    $stages = [];
    // Approve at each status in turn, on the same loan: each approval replaces the one before when the balance has changed.
    foreach (['forming', 'review', 'in_approval', 'approved'] as $i => $status) {
        DB::table('loans')->where('id', $id)->update(['status' => $status]);
        LoanEligibilityOverride::where('loan_id', $id)->where('status', 'valid')->count() ? null : null;
        // Make the previous approval not cover: owe a little more each time.
        DB::table('loan_installments')->where('loan_id', $old)->where('installment_no', 1)->update(['principal_paid' => (string) (700 - $i * 10).'.00']);
        woOverride($id)->assertOk();
        $stages[] = LoanEligibilityOverride::where('loan_id', $id)->where('status', 'valid')->first()->granted_at_status;
    }
    expect($stages)->toBe(['forming', 'review', 'in_approval', 'approved']);
    foreach (['disbursed', 'closed', 'written_off'] as $status) {
        DB::table('loans')->where('id', $id)->update(['status' => $status]);
        woOverride($id)->assertStatus(422)->assertJsonFragment(['message' => 'An override can be approved only for a loan that has not been disbursed.']);
    }
    foreach (['on_hold', 'rejected', 'cancelled'] as $status) {
        DB::table('loans')->where('id', $id)->update(['status' => $status]);
        woOverride($id)->assertStatus(422)->assertJsonFragment(['message' => 'An override can be approved only while the loan is forming, in review, in approval or approved.']);
    }
});

it('keeps an approval valid when money is recovered, and ends it when a reversal or a new write-off raises the debt', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    $payment = $this->postJson("/api/v1/loans/{$old}/payments", ['amount' => '500'])->assertCreated()->json('data.id');
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertOk(); // approved at 1,000
    expect(LoanEligibilityOverride::sole()->balance_at_approval)->toBe('1000.00');

    $this->postJson("/api/v1/loans/{$old}/payments", ['amount' => '200'])->assertCreated(); // recovery: down to 800
    $this->postJson("/api/v1/loans/{$id}/submit")->assertOk();

    woReverse($payment); // up to 1,300 (above 1,000)
    $this->postJson("/api/v1/loans/{$id}/review")->assertStatus(422)
        ->assertJsonFragment(['message' => "The override approved for this loan no longer covers the member's written-off balance of ₹1300.00. Approve the override again."]);
    // The reversal itself ended the approval, in its own transaction: the refused step did not have to.
    expect(LoanEligibilityOverride::count())->toBe(1)->and(LoanEligibilityOverride::first()->status)->toBe('invalidated');

    woOverride($id, 'Approved again at the higher balance')->assertOk();
    $rows = LoanEligibilityOverride::orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->status)->toBe('invalidated')->and($rows[0]->invalidation_reason)->not->toBeNull()->and($rows[0]->invalidated_at)->not->toBeNull()
        ->and($rows[0]->superseded_by_id)->toBe($rows[1]->id)->and($rows[0]->reason)->toBe('Management reviewed the case')
        ->and($rows[1]->status)->toBe('valid')->and($rows[1]->balance_at_approval)->toBe('1300.00')->and($rows[1]->reason)->toBe('Approved again at the higher balance');
    $this->postJson("/api/v1/loans/{$id}/review")->assertOk();

    woOwing($this->member, '50'); // a new written-off loan is judged on its own
    $this->postJson("/api/v1/loans/{$id}/approve")->assertStatus(422);
    woOverride($id, 'Both loans reviewed')->assertOk();
    expect(LoanEligibilityOverride::where('loan_id', $id)->where('status', 'valid')->count())->toBe(2);
    $this->postJson("/api/v1/loans/{$id}/approve")->assertOk();
});

it('keeps override records as history: they cannot be edited or deleted', function () {
    woOwing($this->member, '100');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertOk();
    $row = LoanEligibilityOverride::sole();
    expect(fn () => $row->update(['reason' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $row->update(['balance_at_approval' => '1.00']))->toThrow(LogicException::class)
        ->and(fn () => $row->update(['approved_by' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $row->delete())->toThrow(LogicException::class)
        ->and(LoanEligibilityOverride::sole()->reason)->toBe('Management reviewed the case');
    // No ordinary request reaches the table: nothing in app/ updates or deletes it except through the model.
    $this->putJson("/api/v1/loans/{$id}", ['written_off_override' => true, 'reason' => 'x'])->assertStatus(422);
    $this->deleteJson("/api/v1/loan-eligibility-overrides/{$row->id}")->assertNotFound();
    $writers = collect(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')))))
        ->filter(fn ($f) => $f->getExtension() === 'php' && preg_match('/table\([\'"]loan_eligibility_overrides[\'"]\)/', file_get_contents($f->getPathname())));
    expect($writers->count())->toBe(0);
});

it('lets the permission holder approve while making the loan, and refuses a creator without it', function () {
    woOwing($this->member, '600');
    $this->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14',
        'purpose' => 'Dairy', 'written_off_override_reason' => 'At creation',
    ])->assertForbidden()->assertJsonFragment(['message' => 'You do not have permission to override written-off loan eligibility.']);
    expect(Loan::where('member_id', $this->member->id)->where('status', 'forming')->count())->toBe(0)->and(LoanEligibilityOverride::count())->toBe(0);

    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    $id = $this->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14',
        'purpose' => 'Dairy', 'written_off_override_reason' => 'At creation',
    ])->assertCreated()->json('data.id');
    signedForm($id);
    woSteps($id);
    expect(LoanEligibilityOverride::sole()->only('loan_id', 'reason'))->toBe(['loan_id' => $id, 'reason' => 'At creation']);
});

it('does not let the override pass anything else: the open-loan rule, an inactive member, a closed group', function () {
    woOwing($this->member, '600');
    $id = woLoanFor($this->member->id);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    woOverride($id)->assertOk();
    // One open loan: a second is refused even beside an approved exception.
    $this->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14',
        'purpose' => 'x', 'written_off_override_reason' => 'again',
    ])->assertStatus(422)->assertJsonPath('errors.0.messages.0', "Member {$this->member->member_no} already has an open loan.");
    // An inactive member.
    Member::whereKey($this->member->id)->update(['status' => 'inactive']);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422)->assertJsonPath('errors.0.messages.0', 'Only an active member can have a loan.');
    Member::whereKey($this->member->id)->update(['status' => 'active']);
    // A closed group.
    DB::table('member_groups')->where('id', $this->place['group']->id)->update(['is_active' => false]);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422)->assertJsonFragment(['message' => 'This loan cannot go further because its group is closed.']);
    // A permitted user without the loan permissions still cannot do the loan's steps.
    woApprover(['Loan Written Off Override'], 'OverrideOnly');
    $this->postJson("/api/v1/loans/{$id}/submit")->assertForbidden();
});

it('refuses new loans through a closed or dissolved group, and still takes recovery money there', function () {
    $old = woOwing($this->member, '600');
    DB::table('member_groups')->where('id', $this->place['group']->id)->update(['dissolved_on' => '2026-12-01']);
    $this->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'x',
    ])->assertStatus(422)->assertJsonPath('errors.0.messages.0', 'New loans cannot be created through a closed group.');
    DB::table('member_groups')->where('id', $this->place['group']->id)->update(['dissolved_on' => null, 'is_active' => false]);
    Setting::put('group.min_members', 1);
    $this->postJson('/api/v1/group-loans', [
        'member_group_id' => $this->place['group']->id, 'member_ids' => [$this->member->id], 'repayment_plan_id' => $this->plan->id,
        'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'x',
    ])->assertStatus(422)->assertJsonPath('errors.0.messages.0', 'New loans cannot be created through a closed group.');
    $this->postJson("/api/v1/loans/{$old}/payments", ['amount' => '100'])->assertCreated();
    expect(woOwed($old))->toBe('500.00');
});

it('adds to the loan form and the approval screen what the backend knows, for the eligibility check', function () {
    woOwing($this->member, '125');
    $this->getJson('/api/v1/loans/eligibility?member_ids[]='.$this->member->id.'&member_ids[]='.$this->other->id)->assertOk()
        ->assertJsonPath('data.0.written_off_balance', '125.00')->assertJsonPath('data.0.group_open', true)->assertJsonPath('data.0.can_override', false)
        ->assertJsonPath('data.1.written_off_balance', '0.00');
    actingAsWithPermissions(['Loan Index'], 'Viewer');
    $this->getJson('/api/v1/loans/eligibility?member_ids[]='.$this->member->id)->assertForbidden();
});

// ---- group loans ---------------------------------------------------------------------------

function woGroupLoan(array $members): int
{
    Setting::put('group.min_members', 2);
    $id = test()->postJson('/api/v1/group-loans', [
        'member_group_id' => test()->place['group']->id, 'member_ids' => array_map(fn ($m) => $m->id, $members),
        'repayment_plan_id' => test()->plan->id, 'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
    Loan::where('group_loan_id', $id)->pluck('id')->each(fn ($l) => signedForm($l));

    return $id;
}

it('checks every member of a group loan, and approves them all with one reason and a record each', function () {
    $second = activeMember($this->place, 2);
    $third = activeMember($this->place, 3);
    $oldA = woOwing($this->member, '300');
    $oldB1 = woOwing($second, '40');
    $oldB2 = woOwing($second, '60');
    $id = woGroupLoan([$this->member, $second, $third]);
    $this->postJson("/api/v1/group-loans/{$id}/submit")->assertStatus(422); // two members are ineligible
    expect(Loan::where('group_loan_id', $id)->where('status', 'forming')->count())->toBe(3);
    $this->getJson("/api/v1/group-loans/{$id}")->assertJsonPath('data.loans.0.eligibility.requires_override', true)
        ->assertJsonPath('data.loans.2.eligibility.requires_override', false);

    // Without the permission.
    $this->postJson("/api/v1/group-loans/{$id}/written-off-override", ['reason' => 'x'])->assertForbidden();

    $approver = woApprover(['Loan Written Off Override', ...WO_STAFF]);
    $this->postJson("/api/v1/group-loans/{$id}/written-off-override", [])->assertStatus(422);
    $this->postJson("/api/v1/group-loans/{$id}/written-off-override", ['reason' => 'Group reviewed'])->assertOk();
    $rows = LoanEligibilityOverride::orderBy('id')->get();
    expect($rows)->toHaveCount(3) // member A one earlier loan, member B two
        ->and($rows->pluck('written_off_loan_id')->all())->toBe([$oldA, $oldB1, $oldB2])
        ->and($rows->pluck('member_id')->unique()->count())->toBe(2)
        ->and($rows->pluck('reason')->unique()->all())->toBe(['Group reviewed'])
        ->and($rows->pluck('approved_by')->unique()->all())->toBe([$approver->id])
        ->and($rows->pluck('group_loan_id')->unique()->all())->toBe([$id])
        ->and($rows->pluck('approval_ref')->unique()->count())->toBe(1);
    foreach ($rows as $row) {
        expect($row->loan_id)->toBe(Loan::where('group_loan_id', $id)->where('member_id', $row->member_id)->value('id'));
    }
    $this->postJson("/api/v1/group-loans/{$id}/written-off-override", ['reason' => 'again'])->assertStatus(422)
        ->assertJsonFragment(['message' => 'This loan already has a valid written-off override.']);
    $this->postJson("/api/v1/group-loans/{$id}/submit")->assertOk();

    // One member's debt grows: the whole group loan stops at its next step.
    DB::table('loan_installments')->where('loan_id', $oldA)->where('installment_no', 1)->update(['principal_paid' => '400.00']);
    $this->postJson("/api/v1/group-loans/{$id}/review")->assertStatus(422);
    expect(Loan::where('group_loan_id', $id)->where('status', 'review')->count())->toBe(3);
});

it('lets a group loan be created with the exception, and numbers the loans as before', function () {
    $second = activeMember($this->place, 2);
    woOwing($this->member, '300');
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    Setting::put('group.min_members', 2);
    $before = Loan::max('id');
    $id = $this->postJson('/api/v1/group-loans', [
        'member_group_id' => $this->place['group']->id, 'member_ids' => [$second->id, $this->member->id], // chosen order, not id order
        'repayment_plan_id' => $this->plan->id, 'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'x',
        'written_off_override_reason' => 'At creation',
    ])->assertCreated()->json('data.id');
    $loans = Loan::where('group_loan_id', $id)->orderBy('id')->get();
    expect($loans->pluck('member_id')->all())->toBe([$second->id, $this->member->id]) // made in the order chosen
        ->and($loans->first()->id)->toBeGreaterThan($before)
        ->and(LoanEligibilityOverride::sole()->member_id)->toBe($this->member->id);
    $numbers = $loans->pluck('loan_no')->all();
    expect($numbers[0] < $numbers[1])->toBeTrue();
});

it('refuses a group loan override once the loans are paid out', function () {
    $second = activeMember($this->place, 2);
    woOwing($this->member, '300');
    $id = woGroupLoan([$this->member, $second]);
    woApprover(['Loan Written Off Override', ...WO_STAFF]);
    DB::table('loans')->where('group_loan_id', $id)->update(['status' => 'disbursed']);
    $this->postJson("/api/v1/group-loans/{$id}/written-off-override", ['reason' => 'x'])->assertStatus(422)
        ->assertJsonFragment(['message' => 'An override can be approved only for a loan that has not been disbursed.']);
});

// ---- permission assignment, through the screen's own API -------------------------------------------

it('lets an administrator give the permission to roles through the roles API, for several roles, and take it away again', function () {
    $id = woLoanFor(woMemberOwing('400'));
    $permissionId = Permission::firstOrCreate(['name' => WO_PERM, 'guard_name' => 'api'], ['group_name' => 'Loan Management Permissions'])->id;

    // An administrator who is not a Super Admin and does not hold the permission: only the role-management permissions.
    actingAsWithPermissions(['Role Index', 'Role Create', 'Role Update', 'Permission Index'], 'Role Manager');
    $this->getJson('/api/v1/permissions/list')->assertOk()->assertJsonFragment(['name' => WO_PERM, 'group_name' => 'Loan Management Permissions']);

    $roleA = $this->postJson('/api/v1/roles', ['name' => 'Credit Head', 'permissions' => [$permissionId]])->assertCreated()->json('data.id');
    $roleB = $this->postJson('/api/v1/roles', ['name' => 'Regional Head', 'permissions' => [$permissionId]])->assertCreated()->json('data.id');
    $roleC = $this->postJson('/api/v1/roles', ['name' => 'Clerk', 'permissions' => [Permission::where('name', 'Role Index')->value('id')]])->assertCreated()->json('data.id');

    $makeUser = function (int $roleId) {
        $user = User::factory()->create();
        $user->assignRole(Role::findById($roleId, 'api'));
        foreach (WO_STAFF as $name) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Test']));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    };
    [$a, $b, $c] = [$makeUser($roleA), $makeUser($roleB), $makeUser($roleC)];

    signIn($c);
    woOverride($id)->assertForbidden();
    signIn($b);
    woOverride($id)->assertOk(); // a second role grants it as well

    // Taken away from one role through the same API: that role's holders lose it at once, the other role keeps it.
    $other = woLoanFor(woMemberOwing('450'));
    actingAsWithPermissions(['Role Index', 'Role Update'], 'Role Manager');
    $this->putJson("/api/v1/roles/{$roleA}", ['permissions' => []])->assertOk();
    signIn($a->fresh());
    woOverride($other)->assertForbidden();
    signIn($b->fresh());
    woOverride($other)->assertOk();
    expect(Role::where('name', 'Super Admin')->first()?->hasPermissionTo(WO_PERM))->not->toBeTrue();
});

function woMemberOwing(string $left): int
{
    static $n = 20;
    $member = activeMember(test()->place, ++$n);
    woOwing($member, $left);

    return $member->id;
}

it('keeps role names out of the override rule', function () {
    foreach (['app/Services/LoanEligibility.php', 'app/Http/Requests/WrittenOffOverrideRequest.php'] as $file) {
        $source = file_get_contents(base_path($file));
        expect($source)->not->toContain('hasRole')->not->toContain('isSuperAdmin')->not->toContain("'Super Admin'")->not->toContain('role_id');
    }
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'written-off-override'));
    expect($routes)->toHaveCount(2);
    foreach ($routes as $route) {
        expect(implode(' ', $route->gatherMiddleware()))->not->toContain('role:');
    }
});

// ---- the same person may not both make and approve, when the setting is on --------------------------------

it('follows workflow.separate_users: the maker of a loan cannot approve its exception, and another holder can', function () {
    woOwing($this->member, '700');
    Setting::put('workflow.separate_users', true);
    $maker = woApprover([WO_PERM, ...WO_STAFF], 'Maker');
    $id = woLoanFor($this->member->id);
    woOverride($id)->assertForbidden()->assertJsonFragment(['message' => 'Each step needs a different person.']);
    expect(LoanEligibilityOverride::count())->toBe(0);

    woApprover([WO_PERM, ...WO_STAFF], 'Checker');
    woOverride($id)->assertOk();
    expect(LoanEligibilityOverride::sole()->approved_by)->not->toBe($maker->id);

    // With the setting off the maker may approve it too (a different loan).
    Setting::put('workflow.separate_users', false);
    $next = woOwing(activeMember($this->place, 30), '90');
    signIn($maker->fresh());
    $loan = woLoanFor(Loan::find($next)->member_id);
    woOverride($loan)->assertOk();
});

it('lets the normal approval cycle carry on after the exception, with nothing skipped', function () {
    woOwing($this->member, '1200');
    $id = woLoanFor($this->member->id);
    $approver = woApprover([WO_PERM, ...WO_STAFF]);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422); // stops at the first step without it
    expect(Loan::find($id)->status)->toBe('forming');
    woOverride($id)->assertOk();
    foreach (['submit', 'review', 'approve', 'approve'] as $step) {
        $this->postJson("/api/v1/loans/{$id}/{$step}")->assertOk();
    }
    expect(Loan::find($id)->status)->toBe('approved');
    $this->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'])->assertOk();
    expect(Loan::find($id)->status)->toBe('disbursed')->and($approver->id)->toBeInt();
});

it('applies workflow.separate_users to approval at creation too: the maker cannot approve their own new loan, and nothing is saved', function () {
    woOwing($this->member, '300');
    Setting::put('workflow.separate_users', true);
    woApprover([WO_PERM, ...WO_STAFF], 'Maker');
    $this->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14',
        'purpose' => 'Dairy', 'written_off_override_reason' => 'At creation',
    ])->assertForbidden()->assertJsonFragment(['message' => 'Each step needs a different person.']);
    expect(Loan::where('member_id', $this->member->id)->where('status', 'forming')->count())->toBe(0)->and(LoanEligibilityOverride::count())->toBe(0);
});

// ---- an approval that was ended stays ended ----------------------------------------------------------------

function woPay(int $loanId, string $amount): int
{
    return test()->postJson("/api/v1/loans/{$loanId}/payments", ['amount' => $amount])->assertCreated()->json('data.id');
}

function woRow(int $loanId, int $writtenOffId): LoanEligibilityOverride
{
    return LoanEligibilityOverride::where('loan_id', $loanId)->where('written_off_loan_id', $writtenOffId)->orderBy('id')->firstOrFail();
}

/** The columns that say who approved, when, why and for how much: they never change. */
function woApproval(LoanEligibilityOverride $row): array
{
    return $row->only('approval_ref', 'loan_id', 'loan_no', 'member_id', 'written_off_loan_id', 'granted_at_status', 'balance_at_approval', 'reason', 'approved_by')
        + ['approved_at' => (string) $row->approved_at];
}

it('keeps an approval valid when money is recovered, and records nothing against it', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    woPay($old, '500');
    woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk(); // approved at 1,000
    $before = woApproval(woRow($id, $old));

    woPay($old, '200');
    woPay($old, '100');
    $row = woRow($id, $old)->fresh();
    expect($row->status)->toBe('valid')->and($row->invalidated_at)->toBeNull()->and($row->invalidation_event)->toBeNull()
        ->and(woApproval($row))->toBe($before)->and(LoanEligibilityOverride::count())->toBe(1);
    woSteps($id);
});

it('ends an approval for good when a reversal raises the debt above what was approved, and records exactly what happened', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    $payment = woPay($old, '500');
    $approver = woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id, 'Approved at 1,000')->assertOk();
    $before = woApproval(woRow($id, $old));
    $this->postJson("/api/v1/loans/{$id}/submit")->assertOk();

    $this->travelTo('2026-12-15 09:30:00');
    woReverse($payment); // back to 1,500, above the 1,000 approved
    $reversal = App\Models\LoanPayment::where('reversal_of_id', $payment)->firstOrFail();
    $row = woRow($id, $old)->fresh();
    expect($row->status)->toBe('invalidated')
        ->and($row->invalidation_event)->toBe('payment_reversed')
        ->and((string) $row->invalidated_at)->toBe('2026-12-15 09:30:00')
        ->and($row->invalidating_payment_id)->toBe($reversal->id)->and($row->invalidating_receipt_no)->toBe($reversal->receipt_no)
        ->and($row->invalidating_loan_id)->toBeNull()
        ->and($row->balance_at_invalidation)->toBe('1500.00')
        ->and($row->invalidated_by)->not->toBeNull()
        ->and($row->invalidation_reason)->toContain($reversal->receipt_no)->toContain('1500.00')->toContain('1000.00')
        ->and(woApproval($row))->toBe($before) // who approved, when, why and for how much: untouched
        ->and($row->superseded_by_id)->toBeNull();
    $log = ActivityLog::where('action', 'OVERRIDE_INVALIDATED')->sole();
    expect($log->payload['event'])->toBe('payment_reversed')->and($log->payload['payment_id'])->toBe($reversal->id);

    // The loan stops at its next step, with the message for an approval that no longer covers.
    signIn($approver->fresh());
    $this->postJson("/api/v1/loans/{$id}/review")->assertStatus(422)
        ->assertJsonFragment(['message' => "The override approved for this loan no longer covers the member's written-off balance of ₹1500.00. Approve the override again."]);
    $this->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.eligibility.requires_override', true)->assertJsonPath('data.eligibility.override_ended', true)
        ->assertJsonPath('data.eligibility.override', null);
});

it('never lets an ended approval become valid again: not by recovery, not by a lower balance, not by an edit', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    $payment = woPay($old, '500');
    woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk();
    woReverse($payment);
    expect(woRow($id, $old)->fresh()->status)->toBe('invalidated');

    // Money comes in until the debt is far below the 1,000 once approved.
    woPay($old, '900');
    woPay($old, '100');
    expect(woOwed($old))->toBe('500.00');
    $row = woRow($id, $old)->fresh();
    expect($row->status)->toBe('invalidated');
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422);
    $this->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.eligibility.requires_override', true);
    expect(fn () => $row->update(['status' => 'valid']))->toThrow(LogicException::class)
        ->and(fn () => $row->update(['invalidation_reason' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $row->delete())->toThrow(LogicException::class)
        ->and($row->fresh()->status)->toBe('invalidated');

    // A fresh approval is a separate record, with its own reason; the ended one is only linked to it.
    $ended = woApproval($row->fresh());
    woOverride($id, 'Approved again after the reversal')->assertOk();
    $rows = LoanEligibilityOverride::where('loan_id', $id)->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->status)->toBe('invalidated')->and($rows[0]->superseded_by_id)->toBe($rows[1]->id)->and(woApproval($rows[0]))->toBe($ended)
        ->and($rows[1]->status)->toBe('valid')->and($rows[1]->reason)->toBe('Approved again after the reversal')->and($rows[1]->balance_at_approval)->toBe('500.00')
        ->and($rows[1]->invalidation_event)->toBeNull();
    woSteps($id);
});

it('leaves an approval alone when a reversal still stays within what was approved', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    woPay($old, '300'); // 1,200
    woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk(); // approved at 1,200
    $payment = woPay($old, '200'); // 1,000
    woReverse($payment); // back to 1,200: equal to what was approved, not above it
    expect(woRow($id, $old)->fresh()->status)->toBe('valid')->and(ActivityLog::where('action', 'OVERRIDE_INVALIDATED')->count())->toBe(0);
    woSteps($id);
});

it('does not touch the approval of another member', function () {
    $fifth = activeMember($this->place, 5);
    $old = woOwing($this->member, '1000');
    $otherOld = woOwing($fifth, '1000');
    $id = woLoanFor($this->member->id);
    $otherId = woLoanFor($fifth->id);
    $payment = woPay($old, '100');
    $otherPayment = woPay($otherOld, '100');
    woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk();
    woOverride($otherId)->assertOk();
    woReverse($payment);
    expect(woRow($id, $old)->fresh()->status)->toBe('invalidated')->and(woRow($otherId, $otherOld)->fresh()->status)->toBe('valid');
    expect($otherPayment)->toBeInt();
});

it('ends only the affected member of a group loan, and keeps the others', function () {
    $second = activeMember($this->place, 2);
    $oldA = woOwing($this->member, '300');
    $oldB = woOwing($second, '40');
    $payment = woPay($oldA, '100'); // A owes 200
    $id = woGroupLoan([$this->member, $second]);
    woApprover([WO_PERM, ...WO_STAFF]);
    $this->postJson("/api/v1/group-loans/{$id}/written-off-override", ['reason' => 'Group reviewed'])->assertOk();
    $loanA = Loan::where('group_loan_id', $id)->where('member_id', $this->member->id)->value('id');
    $loanB = Loan::where('group_loan_id', $id)->where('member_id', $second->id)->value('id');
    expect(woRow($loanA, $oldA)->balance_at_approval)->toBe('200.00');

    woReverse($payment); // A owes 300 again: above the 200 approved
    expect(woRow($loanA, $oldA)->fresh()->status)->toBe('invalidated')->and(woRow($loanA, $oldA)->fresh()->group_loan_id)->toBe($id)
        ->and(woRow($loanB, $oldB)->fresh()->status)->toBe('valid')->and(woRow($loanB, $oldB)->fresh()->invalidation_event)->toBeNull();
    $this->postJson("/api/v1/group-loans/{$id}/submit")->assertStatus(422);

    // One new approval for the group loan: it asks again only for the member whose approval ended.
    $this->postJson("/api/v1/group-loans/{$id}/written-off-override", ['reason' => 'A again'])->assertOk();
    expect(LoanEligibilityOverride::where('loan_id', $loanB)->count())->toBe(1)
        ->and(LoanEligibilityOverride::where('loan_id', $loanA)->where('status', 'valid')->count())->toBe(1)
        ->and(woRow($loanA, $oldA)->fresh()->superseded_by_id)->not->toBeNull();
    $this->postJson("/api/v1/group-loans/{$id}/submit")->assertOk();
});

it('ends the approvals of a member when another loan of theirs is written off, and records which loan', function () {
    $old = woOwing($this->member, '600');
    $id = woLoanFor($this->member->id);
    $approver = woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk();
    $paidOut = woLoanFor(activeMember($this->place, 7)->id); // another member's loan: its approval must not be touched
    $newlyWrittenOff = Loan::find(woOwing($this->member, '250'));

    $this->travelTo('2026-12-16 11:00:00');
    signIn($approver->fresh());
    DB::transaction(fn () => app(LoanEligibility::class)->invalidateAfterWriteOff($newlyWrittenOff, $approver));
    $row = woRow($id, $old)->fresh();
    expect($row->status)->toBe('invalidated')->and($row->invalidation_event)->toBe('loan_written_off')
        ->and($row->invalidating_loan_id)->toBe($newlyWrittenOff->id)->and($row->invalidating_loan_no)->toBe($newlyWrittenOff->loan_no)
        ->and($row->invalidating_payment_id)->toBeNull()->and($row->balance_at_invalidation)->toBe('250.00')
        ->and((string) $row->invalidated_at)->toBe('2026-12-16 11:00:00')->and($row->invalidated_by)->toBe($approver->id)
        ->and($row->invalidation_reason)->toContain($newlyWrittenOff->loan_no);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422);

    // A fresh approval names both loans.
    woOverride($id, 'Both reviewed')->assertOk();
    expect(LoanEligibilityOverride::where('loan_id', $id)->where('status', 'valid')->count())->toBe(2)->and($paidOut)->toBeInt();
    woSteps($id);
});

it('runs the ending of approvals inside a real write-off, and leaves other members\' approvals alone', function () {
    // The open-loan rule means a member with a loan still to be paid out has no loan that can be written off, so the
    // write-off here is the template loan of another member; the approval of this member must stay as it was.
    $old = woOwing($this->member, '600');
    $id = woLoanFor($this->member->id);
    woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk();
    $admin = actingAsWithPermissions(['Loan Write Off'], 'WriteOff');
    asSuperAdmin($admin);
    $this->postJson("/api/v1/loans/{$this->template}/write-off", ['reason' => 'Uncollectable'])->assertOk();
    expect(Loan::find($this->template)->status)->toBe('written_off')
        ->and(woRow($id, $old)->fresh()->status)->toBe('valid')->and(ActivityLog::where('action', 'OVERRIDE_INVALIDATED')->count())->toBe(0);
});

it('rolls the ending of an approval back with the reversal that caused it', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    $payment = woPay($old, '500');
    $admin = woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk();

    expect(fn () => DB::transaction(function () use ($payment, $admin) {
        app(PaymentService::class)->reverse(App\Models\LoanPayment::findOrFail($payment), 'Wrong entry', $admin);
        expect(woRow(Loan::where('member_id', $this->member->id)->where('status', 'forming')->value('id'), Loan::where('status', 'written_off')->where('member_id', $this->member->id)->value('id'))->fresh()->status)->toBe('invalidated');
        throw new RuntimeException('the reversal failed after that');
    }))->toThrow(RuntimeException::class);

    expect(woRow($id, $old)->fresh()->status)->toBe('valid')->and(woRow($id, $old)->fresh()->invalidated_at)->toBeNull()
        ->and(woOwed($old))->toBe('1000.00')->and(App\Models\LoanPayment::where('reversal_of_id', $payment)->exists())->toBeFalse()
        ->and(ActivityLog::where('action', 'OVERRIDE_INVALIDATED')->count())->toBe(0);
});

it('keeps the approval of a loan that was already paid out as it was, when the debt later rises', function () {
    $old = woOwing($this->member, '1500');
    $id = woLoanFor($this->member->id);
    $payment = woPay($old, '500');
    woApprover([WO_PERM, ...WO_STAFF]);
    woOverride($id)->assertOk();
    woSteps($id);
    $this->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'])->assertOk();
    woReverse($payment);
    $row = woRow($id, $old)->fresh();
    expect($row->status)->toBe('valid')->and($row->invalidation_event)->toBeNull()->and(Loan::find($id)->status)->toBe('disbursed');
});

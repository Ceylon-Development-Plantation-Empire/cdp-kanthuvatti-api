<?php

use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\Setting;
use Database\Seeders\ApprovalLevelSeeder;
use Tests\Support\CdpRepaymentPlanSeeder;

const LOAN_ALL = [
    'Loan Index', 'Loan Create', 'Loan Update', 'Loan Delete', 'Loan Submit', 'Loan Review', 'Loan Approve Level 1', 'Loan Approve Level 2',
    'Loan Put On Hold', 'Loan Reopen Request', 'Loan Reopen Approve', 'Loan Reject', 'Loan Cancel', 'Loan Collect Fee', 'Loan Disburse',
    'Group Loan Index', 'Group Loan Create', 'Group Loan Delete', 'Repayment Plan Delete', 'Member Delete', 'Member Exit Group',
];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00'); // a Monday
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $this->plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->user = actingAsWithPermissions(LOAN_ALL, 'Everything');
    $this->member = activeMember($this->place);
});

function loanPayload(array $extra = []): array
{
    return $extra + [
        'member_id' => test()->member->id, 'repayment_plan_id' => test()->plan->id, 'principal' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ];
}

function newLoan(array $extra = []): int
{
    $id = test()->postJson('/api/v1/loans', loanPayload($extra))->assertCreated()->json('data.id');
    signedForm($id);

    return $id;
}

function act(int $id, string $action, array $body = [], string $what = 'loans')
{
    return test()->postJson("/api/v1/{$what}/{$id}/{$action}", $body);
}

/** Submit, review and both approvals. */
function approveLoan(int $id): void
{
    foreach (['submit', 'review', 'approve', 'approve'] as $action) {
        act($id, $action)->assertOk();
    }
}

it('runs the whole path with one user holding every permission', function () {
    $id = newLoan(['witnesses' => [['name' => 'First'], ['name' => 'Second']]]);
    approveLoan($id);
    act($id, 'disburse', ['payout_mode' => 'bank'])->assertStatus(422); // a bank payout needs a reference
    act($id, 'disburse', ['payout_mode' => 'cash'])->assertOk()->assertJsonPath('data.status', 'disbursed');

    $events = $this->getJson("/api/v1/loans/{$id}/events")->json('data');
    expect(array_column($events, 'event'))->toBe(['created', 'submitted', 'reviewed', 'approved', 'approved', 'disbursed'])
        ->and(array_unique(array_column($events, 'user_name')))->toBe([$this->user->name]);

    $loan = Loan::find($id);
    expect($loan->installments()->count())->toBe(40)
        ->and($loan->installments()->first()->only('principal_due', 'interest_due'))->toBe(['principal_due' => '800.00', 'interest_due' => '180.00'])
        // Centre meets on Wednesday: the first one at least seven days after Monday the 14th.
        ->and($loan->installments()->first()->due_date->toDateString())->toBe('2026-12-23')
        ->and(LoanPayment::sole()->only('payment_type', 'amount'))->toBe(['payment_type' => 'fee', 'amount' => '1180.00']);
    act($id, 'reject', ['reason' => 'x'])->assertStatus(422);
    $this->getJson("/api/v1/loans/{$id}/schedule")->assertJsonPath('data.dated', true)->assertJsonCount(40, 'data.rows');
});

it('runs the whole path with a different user at each step, and only permission decides', function () {
    $id = newLoan();
    $steps = [
        ['submit', 'Loan Submit', 'review'], ['review', 'Loan Review', 'in_approval'], ['approve', 'Loan Approve Level 1', 'in_approval'],
        ['approve', 'Loan Approve Level 2', 'approved'], ['disburse', 'Loan Disburse', 'disbursed'],
    ];
    $names = [$this->user->name];
    $nobody = actingAsWithPermissions(['Loan Index'], 'Nobody');
    foreach ($steps as $i => [$action, $permission, $status]) {
        signIn($nobody);
        act($id, $action, ['payout_mode' => 'cash'])->assertForbidden();
        $holder = actingAsWithPermissions([$permission, 'Loan Index'], "Step {$i}");
        if ($action === 'approve') { // the other level's holder may not take this one
            $other = $permission === 'Loan Approve Level 1' ? 'Loan Approve Level 2' : 'Loan Approve Level 1';
            actingAsWithPermissions([$other], "Other {$i}");
            act($id, $action)->assertForbidden();
            signIn($holder);
        }
        act($id, $action, ['payout_mode' => 'cash'])->assertOk()->assertJsonPath('data.status', $status);
        $names[] = $holder->name;
    }
    expect(array_column($this->getJson("/api/v1/loans/{$id}/events")->json('data'), 'user_name'))->toBe($names);
});

it('resumes at approver 2 after a hold and reopen', function () {
    $id = newLoan();
    foreach (['submit', 'review', 'approve'] as $action) {
        act($id, $action)->assertOk();
    }
    act($id, 'hold', ['reason' => 'Check'])->assertOk();
    act($id, 'reopen-request', ['reason' => 'Checked'])->assertOk();
    act($id, 'reopen-accept', ['reason' => 'Agreed'])->assertOk()
        ->assertJsonPath('data.status', 'in_approval')->assertJsonPath('data.waiting_for', 'Loan Approve Level 2');
    act($id, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    act($id, 'hold', ['reason' => 'Money short'])->assertOk();
    act($id, 'reopen-request', ['reason' => 'x'])->assertOk();
    act($id, 'reopen-accept', ['reason' => 'x'])->assertOk()->assertJsonPath('data.status', 'approved');
});

it('closes the window after 14 days and rejects by System', function () {
    $id = newLoan();
    act($id, 'hold', ['reason' => 'Waiting'])->assertOk();
    $this->travel(15)->days();
    signIn($this->user);
    act($id, 'reopen-request', ['reason' => 'Late'])->assertStatus(422);
    Setting::put('workflow.auto_reject_after_window', false);
    $this->artisan('workflow:auto-reject')->assertSuccessful();
    expect(Loan::find($id)->status)->toBe('on_hold');
    Setting::put('workflow.auto_reject_after_window', true);
    $this->artisan('workflow:auto-reject')->assertSuccessful();
    signIn($this->user);
    expect(collect($this->getJson("/api/v1/loans/{$id}/events")->json('data'))->last())->toMatchArray(['event' => 'auto_rejected', 'user_name' => 'System']);
});

it('keeps a rejected loan closed and shows it on the next one', function () {
    asSuperAdmin();
    $first = newLoan();
    act($first, 'submit')->assertOk();
    act($first, 'reject', ['reason' => 'Too much debt'])->assertOk();
    foreach (['reopen-request', 'reopen-accept'] as $action) {
        act($first, $action, ['reason' => 'x'])->assertStatus(422);
    }
    act($first, 'approve')->assertStatus(422);
    act($first, 'disburse', ['payout_mode' => 'cash'])->assertStatus(422);
    $this->putJson("/api/v1/loans/{$first}", ['purpose' => 'x'])->assertStatus(422);
    $this->deleteJson("/api/v1/loans/{$first}")->assertStatus(422);

    $second = newLoan();
    $this->getJson("/api/v1/loans/{$second}")->assertJsonPath('data.status', 'forming')
        ->assertJsonPath('data.previous_rejected_loans.0.loan_id', $first)
        ->assertJsonPath('data.previous_rejected_loans.0.rejection.reason', 'Too much debt')
        ->assertJsonPath('data.previous_rejected_loans.0.rejection.step', 'review')
        ->assertJsonPath('data.previous_rejected_loans.0.rejection.rejected_by', $this->user->name);
});

it('lends only to an active member with no open loan', function () {
    asSuperAdmin();
    Member::whereKey($this->member->id)->update(['status' => 'forming']);
    $this->postJson('/api/v1/loans', loanPayload())->assertStatus(422)->assertJsonPath('errors.0.field', 'member_id');
    Member::whereKey($this->member->id)->update(['status' => 'active']);
    $id = newLoan();
    $this->postJson('/api/v1/loans', loanPayload())->assertStatus(422);
    $this->deleteJson("/api/v1/members/{$this->member->id}")->assertStatus(422);
    $this->postJson("/api/v1/members/{$this->member->id}/exit-group", ['left_on' => '2026-12-14', 'reason' => 'x'])->assertStatus(422);
    $this->deleteJson("/api/v1/repayment-plans/{$this->plan->id}")->assertStatus(422);
    act($id, 'cancel', ['reason' => 'Changed mind'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    newLoan();
});

it('honours a loan agreed with the fee collected upfront', function () {
    $id = newLoan();
    // No new plan collects upfront; only terms agreed before that option went can say so.
    $row = Illuminate\Support\Facades\DB::table('loans')->where('id', $id);
    $row->update(['terms_snapshot' => json_encode(['fee_collect' => 'upfront'] + json_decode($row->value('terms_snapshot'), true))]);
    approveLoan($id);
    act($id, 'disburse', ['payout_mode' => 'cash'])->assertStatus(422);
    act($id, 'collect-fee')->assertCreated()->assertJsonPath('data.amount', '1180.00');
    act($id, 'collect-fee')->assertStatus(422);
    act($id, 'disburse', ['payout_mode' => 'upi', 'payout_reference' => 'U1'])->assertOk();
    expect(LoanPayment::count())->toBe(1);
});

it('needs the risk of a flagged member acknowledged', function () {
    Member::whereKey($this->member->id)->update(['risk_flag' => 'watch']);
    $id = newLoan();
    act($id, 'submit')->assertOk();
    act($id, 'review')->assertOk();
    act($id, 'approve')->assertStatus(422)->assertJsonPath('errors.0.field', 'risk_acknowledged');
    act($id, 'approve', ['risk_acknowledged' => true])->assertOk();
});

it('asks for loan custom fields and locks them after review', function () {
    App\Models\CustomField::create(['applies_to' => 'loan', 'code' => 'asset', 'label_ta' => 'சொத்து', 'label_en' => 'Asset', 'field_type' => 'text', 'is_required' => true, 'is_searchable' => true, 'created_by' => $this->user->id]);
    $this->postJson('/api/v1/loans', loanPayload())->assertStatus(422)->assertJsonPath('errors.0.field', 'custom_fields.asset');
    $id = newLoan(['custom_fields' => ['asset' => 'Cow']]);
    $this->getJson('/api/v1/loans?cf[asset]=cow')->assertJsonPath('data.total', 1);
    act($id, 'submit')->assertOk();
    $this->putJson("/api/v1/loans/{$id}", ['custom_fields' => ['asset' => 'Goat']])->assertOk()->assertJsonPath('data.custom_fields.asset.value', 'Goat');
    $this->putJson("/api/v1/loans/{$id}", ['principal' => '20000'])->assertStatus(422);
    act($id, 'review')->assertOk();
    $this->putJson("/api/v1/loans/{$id}", ['custom_fields' => ['asset' => 'Hen']])->assertStatus(422);
});

it('saves a group loan and moves all its member loans together', function () {
    Setting::put('group.min_members', 2);
    $second = activeMember($this->place, 2);
    $payload = [
        'member_group_id' => $this->place['group']->id, 'member_ids' => [$this->member->id, $second->id],
        'repayment_plan_id' => $this->plan->id, 'amount_per_member' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ];
    $this->postJson('/api/v1/group-loans/preview', $payload)->assertOk()
        ->assertJsonPath('data.totals.total_interest', '14400.00')->assertJsonPath('data.totals.fee', '2360.00')
        ->assertJsonPath('data.totals.net_disbursement', '57640.00');
    $this->postJson('/api/v1/group-loans', ['member_ids' => [$this->member->id]] + $payload)->assertStatus(422);
    $id = $this->postJson('/api/v1/group-loans', $payload)->assertCreated()->assertJsonCount(2, 'data.loans')->json('data.id');
    $loans = Loan::where('group_loan_id', $id)->get();
    $loans->each(fn (Loan $l) => signedForm($l->id));
    expect($loans->map(fn (Loan $l) => [(float) $l->interest_rate, (float) $l->fee_rate])->all())->toBe([[24.0, 3.9333], [24.0, 3.9333]]);

    act($loans[0]->id, 'submit')->assertStatus(422); // only with the group
    act($id, 'submit', [], 'group-loans')->assertOk()->assertJsonPath('data.current_stage', 'review');
    act($id, 'hold', ['reason' => 'x'], 'group-loans')->assertOk();
    expect($loans->map->fresh()->pluck('status')->all())->toBe(['on_hold', 'on_hold']);
    act($id, 'reopen-request', ['reason' => 'x'], 'group-loans')->assertOk();
    act($id, 'reopen-accept', ['reason' => 'x'], 'group-loans')->assertOk();

    act($id, 'review', [], 'group-loans')->assertOk();
    // All or none: one member who is no longer active stops every loan.
    Member::whereKey($second->id)->update(['status' => 'inactive']);
    act($id, 'approve', [], 'group-loans')->assertStatus(422);
    expect($this->getJson("/api/v1/loans/{$loans[0]->id}/events")->json('data.*.event'))->not->toContain('approved');
    Member::whereKey($second->id)->update(['status' => 'active']);

    act($id, 'approve', [], 'group-loans')->assertOk();
    act($id, 'approve', [], 'group-loans')->assertOk();
    act($id, 'disburse', ['payout_mode' => 'cash'], 'group-loans')->assertOk()->assertJsonPath('data.current_stage', 'disbursed');
    expect(LoanPayment::sum('amount'))->toBe('2360.00')->and(App\Models\LoanInstallment::count())->toBe(80)
        // One fee per member loan, none on the group.
        ->and(LoanPayment::where('payment_type', 'fee')->count())->toBe(2)
        ->and(LoanPayment::where('payment_type', 'fee')->distinct()->count('loan_id'))->toBe(2)
        ->and(App\Models\LoanInstallment::sum('fee_due'))->toBe('0.00');
});

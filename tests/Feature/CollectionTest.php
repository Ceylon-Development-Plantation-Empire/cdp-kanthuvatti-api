<?php

use App\Models\CollectionSheet;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Setting;
use Database\Seeders\ApprovalLevelSeeder;
use Tests\Support\CdpRepaymentPlanSeeder;

const PAY_ALL = [
    'Loan Index', 'Loan Create', 'Loan Submit', 'Loan Review', 'Loan Approve Level 1', 'Loan Approve Level 2', 'Loan Reject',
    'Loan Collect Fee', 'Loan Disburse', 'Loan Reschedule', 'Loan Write Off', 'Loan Close', 'Member Index',
    'Collection Index', 'Collection Create', 'Collection Submit', 'Collection Verify', 'Collection Send Back',
    'Collection Direct Payment', 'Collection Reverse',
];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00'); // a Monday
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $this->plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->user = actingAsWithPermissions(PAY_ALL, 'Everything');
    $this->member = activeMember($this->place);
});

function approved(?int $memberId = null): int
{
    $id = test()->postJson('/api/v1/loans', [
        'member_id' => $memberId ?? test()->member->id, 'repayment_plan_id' => test()->plan->id, 'principal' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
    signedForm($id);
    foreach (['submit', 'review', 'approve', 'approve'] as $action) {
        test()->postJson("/api/v1/loans/{$id}/{$action}")->assertOk();
    }

    return $id;
}

/** The CDP loan: 30,000 over 40 weeks, 25 x 980 + 10 x 880 + 5 x 780, first due Wednesday 23 December. */
function running(?int $memberId = null): int
{
    $id = approved($memberId);
    test()->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'])->assertOk();

    return $id;
}

function onDay(string $date): void
{
    test()->travelTo("{$date} 06:00:00");
    signIn(test()->user);
}

function grant(string ...$permissions): void
{
    foreach ($permissions as $name) {
        test()->user->roles->first()->givePermissionTo(
            Spatie\Permission\Models\Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Test']),
        );
    }
    signIn(test()->user);
}

function pay(int $loanId, string $amount, array $extra = [])
{
    return test()->postJson("/api/v1/loans/{$loanId}/payments", ['amount' => $amount] + $extra);
}

function reverse(int $paymentId)
{
    return test()->postJson("/api/v1/loan-payments/{$paymentId}/reverse", ['reason' => 'Wrong entry']);
}

function openSheet(?string $date = null): array
{
    $centre = test()->place['centre']->id;

    return test()->postJson("/api/v1/centres/{$centre}/collection-sheets", $date ? ['collection_date' => $date] : [])
        ->assertCreated()->json('data');
}

function submitSheet(int $sheetId, array $lines, array $extra = [])
{
    return test()->postJson("/api/v1/collection-sheets/{$sheetId}/submit", ['lines' => $lines] + $extra);
}

/** The line of one loan's instalment on an opened sheet. */
function lineOf(array $sheet, int $loanId, int $installmentNo = 1): array
{
    return collect($sheet['lines'])->first(fn ($l) => $l['loan_id'] === $loanId && $l['installment_no'] === $installmentNo);
}

/** Every amount and state of a loan's instalments, to compare before and after. */
function balances(int $loanId): array
{
    return DB::table('loan_installments')->where('loan_id', $loanId)->orderBy('installment_no')
        ->get(['installment_no', 'principal_due', 'interest_due', 'principal_paid', 'interest_paid', 'fee_paid', 'status', 'settled_on'])
        ->map(fn ($row) => (array) $row)->all();
}

function owed(int $loanId): string
{
    return (string) App\Services\PaymentService::total(LoanInstallment::where('loan_id', $loanId)->open()->get());
}

it('closes the 30,000 loan when 40 weekly sheets have paid it in full', function () {
    $id = running();
    expect(owed($id))->toBe('37200.00');

    foreach (LoanInstallment::where('loan_id', $id)->orderBy('installment_no')->get() as $row) {
        onDay($row->due_date->toDateString());
        $sheet = openSheet();
        $line = lineOf($sheet, $id, $row->installment_no);
        expect($sheet['lines'])->toHaveCount(1);
        submitSheet($sheet['id'], [['line_id' => $line['id'], 'received' => $line['expected_amount']]])->assertOk();
        $this->postJson("/api/v1/collection-sheets/{$sheet['id']}/verify")->assertOk()->assertJsonPath('data.status', 'verified');
    }

    expect(Loan::find($id)->status)->toBe('closed')
        ->and(owed($id))->toBe('0.00')
        ->and(LoanInstallment::where('loan_id', $id)->where('status', 'paid')->count())->toBe(40)
        ->and(LoanPayment::where('payment_type', 'repayment')->sum('amount'))->toBe('37200.00')
        ->and(CollectionSheet::count())->toBe(40)
        ->and(LoanPayment::distinct()->count('receipt_no'))->toBe(41);
    $events = $this->getJson("/api/v1/loans/{$id}/events")->json('data');
    expect(end($events)['event'])->toBe('closed');
    pay($id, '980')->assertStatus(422);
});

it('takes whole instalments only, in advance and oldest first, unless part payments are on', function () {
    $id = running();
    pay($id, '500')->assertStatus(422)->assertJsonPath('errors.0.field', 'amount');
    pay($id, '37200.01')->assertStatus(422);
    // Paise alone are the reason here: 980.50 is far below what is owed.
    pay($id, '980.50')->assertStatus(422)->assertJsonPath('errors.0.field', 'amount');
    pay($id, '1960', ['idempotency_key' => 'k1'])->assertCreated()->assertJsonCount(2, 'data.allocations');
    pay($id, '1960', ['idempotency_key' => 'k1'])->assertCreated(); // sent twice, taken once
    expect(LoanPayment::where('payment_type', 'repayment')->count())->toBe(1)
        ->and(LoanInstallment::where('loan_id', $id)->where('status', 'paid')->count())->toBe(2);

    Setting::put('collection.allow_partial', true);
    pay($id, '100')->assertCreated();
    $third = LoanInstallment::where('loan_id', $id)->where('installment_no', 3)->first();
    expect($third->only('status', 'interest_paid', 'principal_paid'))->toBe(['status' => 'partial', 'interest_paid' => '100.00', 'principal_paid' => '0.00']);

    // The third week (6 January) has passed: what is left of it is overdue.
    onDay('2027-01-07');
    $this->getJson("/api/v1/members/{$this->member->id}/repayment-record")->assertOk()
        ->assertJsonPath('data.overdue_installments', 1)->assertJsonPath('data.overdue_amount', '880.00')
        ->assertJsonPath('data.weeks_paid_self', 3)->assertJsonPath('data.loans.0.outstanding', '35140.00');
});

it('restores the balances exactly on a reversal', function () {
    asSuperAdmin();
    Setting::put('collection.allow_partial', true);
    $id = running();
    pay($id, '1500')->assertCreated();
    $before = balances($id);
    $payment = pay($id, '2000')->assertCreated()->json('data.id');
    expect(balances($id))->not->toBe($before);

    $reversal = reverse($payment)->assertCreated()->assertJsonPath('data.amount', '-2000.00')->json('data.id');
    expect(balances($id))->toBe($before)
        ->and(LoanPayment::where('payment_type', '!=', 'fee')->sum('amount'))->toBe('1500.00');
    reverse($payment)->assertStatus(422);
    reverse($reversal)->assertStatus(422);
    reverse(LoanPayment::where('payment_type', 'fee')->value('id'))->assertStatus(422); // it stays with a paid out loan
});

it('closes early with the interest waived, and reopens exactly when that money is reversed', function () {
    asSuperAdmin();
    $id = running();
    pay($id, '1960')->assertCreated();
    $before = balances($id);
    $this->postJson("/api/v1/loans/{$id}/close", ['reason' => 'Settling'])->assertStatus(422);
    $this->postJson("/api/v1/loans/{$id}/close", ['reason' => 'Settling', 'amount' => '28399'])->assertStatus(422);
    expect(balances($id))->toBe($before);

    $this->postJson("/api/v1/loans/{$id}/close", ['reason' => 'Settling', 'amount' => '28400'])->assertOk()->assertJsonPath('data.status', 'closed');
    expect(owed($id))->toBe('0.00')->and(LoanInstallment::where('loan_id', $id)->where('status', 'waived')->count())->toBe(38);

    reverse(LoanPayment::latest('id')->value('id'))->assertCreated();
    expect(balances($id))->toBe($before)->and(Loan::find($id)->status)->toBe('disbursed');
});

it('posts a sheet all or nothing, with one member covering another', function () {
    $second = activeMember($this->place, 2);
    $first = running();
    $other = running($second->id);
    onDay('2026-12-23');
    $sheet = openSheet();
    $a = lineOf($sheet, $first)['id'];
    $b = lineOf($sheet, $other)['id'];

    // The second line is too much, so the first, already posted, goes too. No receipt number is used up.
    submitSheet($sheet['id'], [['line_id' => $a, 'received' => '980'], ['line_id' => $b, 'received' => '981']])->assertStatus(422);
    submitSheet($sheet['id'], [['line_id' => $a, 'received' => '500']])->assertStatus(422); // part payment
    expect(LoanPayment::where('payment_type', '!=', 'fee')->count())->toBe(0)
        ->and(owed($first))->toBe('37200.00')
        ->and(CollectionSheet::find($sheet['id'])->status)->toBe('draft')
        ->and((int) DB::table('number_sequences')->where('sequence_key', 'receipt')->value('last_value'))->toBe(2);

    $lines = [['line_id' => $a, 'received' => '980'], ['line_id' => $b, 'received' => '480', 'covers' => [['member_id' => $this->member->id, 'amount' => '500']]]];
    submitSheet($sheet['id'], $lines)->assertOk()->assertJsonPath('data.status', 'submitted');
    submitSheet($sheet['id'], $lines)->assertStatus(422);
    $shown = lineOf($this->getJson("/api/v1/collection-sheets/{$sheet['id']}")->json('data'), $other);
    expect([$shown['received'], $shown['covered']])->toBe(['480.00', '500.00']);
    $this->getJson("/api/v1/members/{$second->id}/repayment-record")
        ->assertJsonPath('data.weeks_covered_by_others', 1)->assertJsonPath('data.amount_covered_by_others', '500.00');
    $this->getJson("/api/v1/members/{$this->member->id}/repayment-record")->assertJsonPath('data.amount_covered_for_others', '500.00');

    $this->postJson("/api/v1/collection-sheets/{$sheet['id']}/send-back", ['reason' => 'Recount'])->assertOk()->assertJsonPath('data.status', 'draft');
    expect(owed($first))->toBe('37200.00')->and(owed($other))->toBe('37200.00')
        ->and(LoanPayment::where('payment_type', 'reversal')->count())->toBe(3);

    submitSheet($sheet['id'], $lines)->assertOk();
    $this->postJson("/api/v1/collection-sheets/{$sheet['id']}/verify")->assertOk();
    $this->postJson("/api/v1/collection-sheets/{$sheet['id']}/send-back", ['reason' => 'x'])->assertStatus(422);
    expect(owed($other))->toBe('36220.00');
});

it('needs a permission and a reason for a sheet entered after the window', function () {
    asSuperAdmin();
    $id = running();
    onDay('2027-01-04');
    $sheet = openSheet('2026-12-23');
    $lines = [['line_id' => lineOf($sheet, $id)['id'], 'received' => '980']];
    submitSheet($sheet['id'], $lines)->assertForbidden();
    grant('Collection Backdate');
    submitSheet($sheet['id'], $lines)->assertStatus(422)->assertJsonPath('errors.0.field', 'backdate_reason');
    submitSheet($sheet['id'], $lines, ['backdate_reason' => 'Officer was ill'])->assertOk();
    $this->postJson("/api/v1/centres/{$this->place['centre']->id}/collection-sheets", ['collection_date' => '2027-01-05'])->assertStatus(422);
});

it('reschedules by moving the dates, changing the number of weeks, or both', function () {
    asSuperAdmin();
    Setting::put('collection.allow_partial', true);
    $id = running();
    $payment = pay($id, '1000')->assertCreated()->json('data.id'); // week 1 paid, 20 on week 2
    $reschedule = fn (array $body) => $this->postJson("/api/v1/loans/{$id}/reschedule", $body + ['reason' => 'Harvest is late']);
    $reschedule([])->assertStatus(422);
    $reschedule(['first_due_date' => '2026-12-01'])->assertStatus(422);

    $reschedule(['first_due_date' => '2027-01-13'])->assertOk();
    $rows = LoanInstallment::where('loan_id', $id)->orderBy('installment_no')->get();
    expect($rows)->toHaveCount(40)
        ->and($rows[1]->due_date->toDateString())->toBe('2027-01-13')
        ->and($rows[2]->due_date->toDateString())->toBe('2027-01-20')
        ->and(owed($id))->toBe('36200.00');

    $reschedule(['installments' => 50])->assertOk();
    expect(LoanInstallment::where('loan_id', $id)->count())->toBe(51)->and(owed($id))->toBe('36200.00');
    $reschedule(['installments' => 10, 'first_due_date' => '2027-02-03'])->assertOk();
    expect(LoanInstallment::where('loan_id', $id)->open()->count())->toBe(10)->and(owed($id))->toBe('36200.00');

    reverse($payment)->assertCreated();
    expect(owed($id))->toBe('37200.00');
    expect(collect($this->getJson("/api/v1/loans/{$id}/events")->json('data'))->where('event', 'rescheduled'))->toHaveCount(3);
});

it('keeps taking recovery money on a written off loan, but drops it from sheets', function () {
    asSuperAdmin();
    $id = running();
    $this->postJson("/api/v1/loans/{$id}/write-off", [])->assertStatus(422);
    $this->postJson("/api/v1/loans/{$id}/write-off", ['reason' => 'Moved away'])->assertOk()->assertJsonPath('data.status', 'written_off');
    onDay('2026-12-30');
    expect(openSheet()['lines'])->toBe([]);
    pay($id, '500')->assertCreated(); // any amount
    expect(Loan::find($id)->status)->toBe('written_off')->and(owed($id))->toBe('36700.00');
    $this->postJson("/api/v1/loans/{$id}/close", ['reason' => 'x'])->assertStatus(422);
});

it('backdates a disbursement and a payment only as far as permission and settings allow', function () {
    asSuperAdmin();
    $id = approved();
    onDay('2026-12-18');
    $disburse = fn (array $body) => $this->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'] + $body);
    $disburse(['disbursed_on' => '2026-12-15'])->assertForbidden();
    grant('Loan Backdate');
    $disburse(['disbursed_on' => '2026-12-15', 'backdate_reason' => 'Paid at the meeting'])->assertStatus(422); // switched off
    Setting::put('loan.backdate_max_days', 5);
    $disburse(['disbursed_on' => '2026-12-19'])->assertStatus(422); // the future
    $disburse(['disbursed_on' => '2026-12-12', 'backdate_reason' => 'x'])->assertStatus(422); // six days back
    $disburse(['disbursed_on' => '2026-12-13', 'backdate_reason' => 'x'])->assertStatus(422); // before the approval
    $disburse(['disbursed_on' => '2026-12-15'])->assertStatus(422)->assertJsonPath('errors.0.field', 'backdate_reason');
    $disburse(['disbursed_on' => '2026-12-15', 'backdate_reason' => 'Paid at the meeting'])->assertOk();

    $events = $this->getJson("/api/v1/loans/{$id}/events")->json('data');
    expect(end($events))->toMatchArray(['event' => 'disbursed', 'effective_on' => '2026-12-15', 'reason' => 'Paid at the meeting'])
        ->and(LoanPayment::sole()->collected_on->toDateString())->toBe('2026-12-15')
        ->and(LoanInstallment::where('loan_id', $id)->min('due_date'))->toBe('2026-12-23');

    pay($id, '980', ['collected_on' => '2026-12-14', 'backdate_reason' => 'x'])->assertStatus(422); // before the payout
    pay($id, '980', ['collected_on' => '2026-12-16'])->assertStatus(422);
    pay($id, '980', ['collected_on' => '2026-12-16', 'backdate_reason' => 'Book entry missed'])->assertCreated()
        ->assertJsonPath('data.collected_on', '2026-12-16')->assertJsonPath('data.reason', 'Book entry missed');
    expect(App\Models\ActivityLog::where('description', 'like', 'Payment%')->exists())->toBeTrue();
});

it('hands back an upfront fee when the loan is rejected', function () {
    asSuperAdmin();
    $id = approved();
    // Only terms agreed before upfront collection was removed can ask for it.
    $row = Illuminate\Support\Facades\DB::table('loans')->where('id', $id);
    $row->update(['terms_snapshot' => json_encode(['fee_collect' => 'upfront'] + json_decode($row->value('terms_snapshot'), true))]);
    $fee = $this->postJson("/api/v1/loans/{$id}/collect-fee")->assertCreated()->json('data.id');
    $this->postJson("/api/v1/loans/{$id}/reject", ['reason' => 'Debt found'])->assertOk()->assertJsonPath('data.fee_refund_due', true);
    reverse($fee)->assertCreated()->assertJsonPath('data.amount', '-1180.00');
    $this->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.fee_refund_due', false);
    expect(LoanPayment::sum('amount'))->toBe('0.00');
});

it('checks the number of witnesses when the loan is submitted', function () {
    Setting::put('loan.witnesses_min', 2);
    $body = [
        'member_id' => $this->member->id, 'repayment_plan_id' => $this->plan->id, 'principal' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy', 'witnesses' => [['name' => 'One']],
    ];
    $id = $this->postJson('/api/v1/loans', $body)->assertCreated()->json('data.id');
    signedForm($id);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422)->assertJsonPath('errors.0.field', 'witnesses');
    Setting::put('loan.witnesses_min', 0);
    Setting::put('loan.witnesses_max', 0);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertStatus(422);
    Setting::put('loan.witnesses_max', 2);
    $this->postJson("/api/v1/loans/{$id}/submit")->assertOk();
});

it('sending a payment twice with the same key makes one payment and returns the first', function () {
    $loan = running();
    onDay('2026-12-23');

    $first = pay($loan, '980', ['idempotency_key' => 'pay-1'])->assertCreated()->json('data.id');
    $second = pay($loan, '980', ['idempotency_key' => 'pay-1'])->assertCreated()->json('data.id');

    expect($second)->toBe($first);
    expect(LoanPayment::where('loan_id', $loan)->where('payment_type', 'repayment')->count())->toBe(1);
    expect(LoanInstallment::where('loan_id', $loan)->where('status', 'paid')->count())->toBe(1);
});

it('a key from another loan is refused', function () {
    $loan = running();
    $other = running(activeMember($this->place, 2)->id);
    onDay('2026-12-23');

    pay($loan, '980', ['idempotency_key' => 'shared'])->assertCreated();
    pay($other, '980', ['idempotency_key' => 'shared'])->assertUnprocessable();
});

it('reversing twice with the same key makes one reversal', function () {
    asSuperAdmin();
    $loan = running();
    onDay('2026-12-23');
    $payment = pay($loan, '980')->assertCreated()->json('data.id');

    $body = ['reason' => 'Wrong entry', 'idempotency_key' => 'rev-1'];
    $first = $this->postJson("/api/v1/loan-payments/{$payment}/reverse", $body)->assertCreated()->json('data.id');
    $second = $this->postJson("/api/v1/loan-payments/{$payment}/reverse", $body)->assertCreated()->json('data.id');

    expect($second)->toBe($first);
    expect(LoanPayment::where('payment_type', 'reversal')->count())->toBe(1);
    // Without the key the second try is the old error.
    $this->postJson("/api/v1/loan-payments/{$payment}/reverse", ['reason' => 'Again'])->assertUnprocessable();
});

it('disbursing twice with the same key makes one disbursement', function () {
    $loan = approved();
    $body = ['payout_mode' => 'cash', 'idempotency_key' => 'out-1'];

    $this->postJson("/api/v1/loans/{$loan}/disburse", $body)->assertOk();
    $this->postJson("/api/v1/loans/{$loan}/disburse", $body)->assertOk()->assertJsonPath('data.status', 'disbursed');

    expect(App\Models\LoanEvent::where('loan_id', $loan)->where('event', 'disbursed')->count())->toBe(1);
    expect(LoanInstallment::where('loan_id', $loan)->count())->toBe(40);
    expect(LoanPayment::where('loan_id', $loan)->where('payment_type', 'fee')->count())->toBe(1);
    // Without the key a second disbursement is refused.
    $this->postJson("/api/v1/loans/{$loan}/disburse", ['payout_mode' => 'cash'])->assertUnprocessable();
});

it('collecting the fee twice with the same key makes one fee', function () {
    $plan = $this->plan;
    $id = test()->postJson('/api/v1/loans', [
        'member_id' => $this->member->id, 'repayment_plan_id' => $plan->id, 'principal' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
    // No new plan collects upfront; only terms agreed before that option went can say so.
    $row = Illuminate\Support\Facades\DB::table('loans')->where('id', $id);
    $row->update(['terms_snapshot' => json_encode(['fee_collect' => 'upfront'] + json_decode($row->value('terms_snapshot'), true))]);
    signedForm($id);
    foreach (['submit', 'review', 'approve', 'approve'] as $action) {
        $this->postJson("/api/v1/loans/{$id}/{$action}")->assertOk();
    }

    $first = $this->postJson("/api/v1/loans/{$id}/collect-fee", ['idempotency_key' => 'fee-1'])->assertCreated()->json('data.id');
    $second = $this->postJson("/api/v1/loans/{$id}/collect-fee", ['idempotency_key' => 'fee-1'])->assertCreated()->json('data.id');

    expect($second)->toBe($first);
    expect(LoanPayment::where('loan_id', $id)->where('payment_type', 'fee')->count())->toBe(1);
});

it('says per payment whether it can be reversed, and refuses the fee of a paid out loan', function () {
    asSuperAdmin();
    $loan = running();
    onDay('2026-12-23');
    $repayment = pay($loan, '980')->assertCreated()->json('data.id');

    $rows = collect($this->getJson("/api/v1/loans/{$loan}/payments")->assertOk()->json('data'))->keyBy('payment_type');
    expect($rows['fee']['can_reverse'])->toBeFalse();
    expect($rows['repayment']['can_reverse'])->toBeTrue();

    // The deducted fee of a disbursed loan stays with it, and the endpoint agrees with the flag.
    $this->postJson("/api/v1/loan-payments/{$rows['fee']['id']}/reverse", ['reason' => 'Mistake'])->assertUnprocessable();

    reverse($repayment)->assertCreated();
    $after = collect($this->getJson("/api/v1/loans/{$loan}/payments")->json('data'));
    expect($after->firstWhere('id', $repayment)['can_reverse'])->toBeFalse();      // already reversed
    expect($after->firstWhere('payment_type', 'reversal')['can_reverse'])->toBeFalse();
});

it('computes the summary of a loan from its instalments, before and after payout and payments', function () {
    $loan = approved();

    // Before payout: the agreed terms, nothing paid.
    $before = $this->getJson("/api/v1/loans/{$loan}")->assertOk()->json('data.summary');
    expect($before['due']['total'])->toBe('37200.00')->and($before['paid']['total'])->toBe('0.00')
        ->and($before['outstanding']['principal'])->toBe('30000.00')->and($before['outstanding']['interest'])->toBe('7200.00')
        ->and($before['next_due_date'])->toBeNull();

    $this->postJson("/api/v1/loans/{$loan}/disburse", ['payout_mode' => 'cash'])->assertOk();
    $running = $this->getJson("/api/v1/loans/{$loan}/schedule")->assertOk()->json('data.summary');
    expect($running['outstanding']['total'])->toBe('37200.00')->and($running['overdue_amount'])->toBe('0.00')
        ->and($running['next_due_date'])->toBe('2026-12-23')->and($running['next_due_amount'])->toBe('980.00');

    onDay('2026-12-23');
    pay($loan, '980')->assertCreated();
    $paid = $this->getJson("/api/v1/loans/{$loan}")->json('data.summary');
    expect($paid['paid']['total'])->toBe('980.00')->and($paid['paid']['principal'])->toBe('800.00')
        ->and($paid['outstanding']['total'])->toBe('36220.00')
        ->and($paid['next_due_date'])->toBe('2026-12-30')->and($paid['next_due_amount'])->toBe('980.00');

    // Two weeks later two instalments have been missed.
    onDay('2027-01-07');
    $late = $this->getJson("/api/v1/loans/{$loan}")->json('data.summary');
    expect($late['overdue_installments'])->toBe(2)->and($late['overdue_amount'])->toBe('1960.00')
        ->and($late['next_due_date'])->toBe('2027-01-13');
});

it('refuses a payment in paise, through the endpoint and in the service, even on a loan that once rounded to the paisa', function () {
    $id = running();
    $before = LoanPayment::where('loan_id', $id)->count(); // the fee taken at payout

    $response = pay($id, '980.50');
    $response->assertStatus(422)->assertJsonPath('errors.0.field', 'amount')->assertJsonPath('errors.0.messages.0', 'Enter the amount in whole rupees.');
    expect(LoanPayment::where('loan_id', $id)->count())->toBe($before);

    // The service refuses on its own, whatever the loan's rounding unit says.
    Loan::whereKey($id)->update(['rounding_unit' => '0.01']);
    $loan = Loan::findOrFail($id);
    expect(fn () => app(App\Services\PaymentService::class)->record($loan, Brick\Math\BigDecimal::of('980.50'), [
        'payment_type' => 'repayment', 'payer_member_id' => $loan->member_id, 'collected_on' => '2026-12-14',
        'collected_by' => $this->user->id, 'entered_by' => $this->user->id,
    ]))->toThrow(App\Exceptions\RuleException::class, 'Enter the amount in whole rupees.');
    expect(LoanPayment::where('loan_id', $id)->count())->toBe($before);
});

it('sends a sheet back whole: every payment reversed, or none when one of them fails', function () {
    $second = activeMember($this->place, 2);
    $first = running();
    $other = running($second->id);
    onDay('2026-12-23');
    $sheet = openSheet();
    $lines = [['line_id' => lineOf($sheet, $first)['id'], 'received' => '980'], ['line_id' => lineOf($sheet, $other)['id'], 'received' => '980']];
    submitSheet($sheet['id'], $lines)->assertOk();
    $paid = [balances($first), balances($other)];
    $sequence = (int) DB::table('number_sequences')->where('sequence_key', 'receipt')->value('last_value');

    // The second reversal fails: the first one, the sheet and the receipt numbers are all as they were.
    $seen = 0;
    LoanPayment::creating(function (LoanPayment $payment) use (&$seen) {
        if ($payment->payment_type === 'reversal' && ++$seen === 2) {
            throw new RuntimeException('the second reversal failed');
        }
    });
    expect(fn () => app(App\Services\CollectionSheetService::class)->sendBack(CollectionSheet::find($sheet['id']), 'Recount', $this->user))
        ->toThrow(RuntimeException::class);
    LoanPayment::flushEventListeners();
    expect(CollectionSheet::find($sheet['id'])->status)->toBe('submitted')
        ->and(LoanPayment::where('payment_type', 'reversal')->count())->toBe(0)
        ->and([balances($first), balances($other)])->toBe($paid)
        ->and((int) DB::table('number_sequences')->where('sequence_key', 'receipt')->value('last_value'))->toBe($sequence);

    // Then it goes through: both reversed once, the sheet open again, and a second send-back is refused.
    $this->postJson("/api/v1/collection-sheets/{$sheet['id']}/send-back", ['reason' => 'Recount'])->assertOk()->assertJsonPath('data.status', 'draft');
    expect(LoanPayment::where('payment_type', 'reversal')->count())->toBe(2)
        ->and((int) DB::table('number_sequences')->where('sequence_key', 'receipt')->value('last_value'))->toBe($sequence + 2)
        ->and(owed($first))->toBe('37200.00')->and(owed($other))->toBe('37200.00');
    $this->postJson("/api/v1/collection-sheets/{$sheet['id']}/send-back", ['reason' => 'Again'])->assertStatus(422);
    expect(LoanPayment::where('payment_type', 'reversal')->count())->toBe(2);
});

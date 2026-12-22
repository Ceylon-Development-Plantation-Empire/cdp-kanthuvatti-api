<?php

use App\Models\ActivityLog;
use App\Models\Loan;
use App\Models\LoanEligibilityOverride;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\GroupLoanService;
use App\Services\LoanCycle;
use App\Services\LoanEligibility;
use App\Services\LoanService;
use App\Services\PaymentService;
use Database\Seeders\ApprovalLevelSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\CdpRepaymentPlanSeeder;

// Not wrapped in a transaction: the processes must really see and lock each other's rows.
uses(Tests\TestCase::class);

/** Runs the given workers at the same moment. Each prints its database first; the rest of its output is returned. */
function raceRun(array $jobs): array
{
    $results = Process::pool(function ($pool) use ($jobs) {
        foreach ($jobs as $job) {
            $pool->path(base_path())->timeout(180)->env(['DB_DATABASE' => 'kanthuvatti_pest', 'APP_ENV' => 'testing'])
                ->command([PHP_BINARY, 'tests/Concurrency/race.php', ...array_map('strval', $job)]);
        }
    })->start()->wait();

    return $results->collect()->map(function ($result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
        $out = preg_split('/\R/', trim($result->output()));
        expect($out[0])->toBe('DB:kanthuvatti_pest'); // each worker proved its own database

        return $out[1] ?? '';
    })->all();
}

function raceWorld(): array
{
    expect(DB::connection()->getDatabaseName())->toBe('kanthuvatti_pest'); // this process, before anything is written
    Artisan::call('migrate:fresh', ['--force' => true]);
    $place = makePlace();
    test()->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $user = User::factory()->create();
    $role = Role::create(['name' => 'Everything', 'guard_name' => 'api']);
    $role->syncPermissions(Permission::all());
    $user->assignRole($role);
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    signIn($user);
    Setting::put('group.min_members', 2);
    Setting::put('group.max_members', 15);
    test()->travelTo('2026-12-14 06:00:00');

    return [$place, $user, App\Models\RepaymentPlan::where('code', 'CDP-40W')->firstOrFail()];
}

function raceMember(array $place, int $n): Member
{
    return activeMember($place, $n);
}

function raceLoan(Member $member, User $user, $plan): Loan
{
    $loan = app(LoanService::class)->create([
        'member_id' => $member->id, 'repayment_plan_id' => $plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ], $user);
    signedForm($loan->id);

    return $loan;
}

/** A written-off loan of the member with a recovery payment on it (a real loan, paid out, then written off). */
function raceDebt(Member $member, User $user, $plan): array
{
    $loan = raceLoan($member, $user, $plan);
    $cycle = app(LoanCycle::class);
    foreach (['submit', 'review', 'approve', 'approve'] as $step) {
        $cycle->{$step}(Loan::find($loan->id), $user);
    }
    app(LoanService::class)->disburse(Loan::find($loan->id), $user, 'cash', null);
    DB::table('loans')->where('id', $loan->id)->update(['status' => 'written_off']);
    $payment = app(PaymentService::class)->direct(Loan::find($loan->id), ['amount' => '980'], $user);

    return [Loan::find($loan->id), $payment];
}

it('cannot give a member an open loan and deactivate them at the same time', function () {
    [$place, $user, $plan] = raceWorld();
    $seen = [];
    foreach (range(1, 6) as $round) {
        $member = raceMember($place, $round);
        $out = raceRun([
            ...array_fill(0, 3, ['create', $user->id, $member->id, $plan->id]),
            ...array_fill(0, 3, ['deactivate', $user->id, $member->id]),
        ]);
        $open = DB::table('loans')->where('member_id', $member->id)->whereNotNull('open_marker')->count();
        $status = $member->fresh()->status;
        expect($open)->toBeLessThanOrEqual(1)
            ->and($open > 0 && $status !== 'active')->toBeFalse("round {$round}: an {$status} member holds an open loan")
            ->and(collect($out)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0);
        $seen[] = $open ? 'loan' : 'deactivated';
    }
    expect($seen)->not->toBeEmpty();
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('cannot make a loan through a group and close the group at the same time', function () {
    [$place, $user, $plan] = raceWorld();
    foreach (range(1, 6) as $round) {
        $group = MemberGroup::create(['centre_id' => $place['centre']->id, 'code' => "B1C01G1{$round}", 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01']);
        $member = activeMember(['group' => $group] + $place, 20 + $round);
        $out = raceRun([
            ...array_fill(0, 3, ['create', $user->id, $member->id, $plan->id]),
            ...array_fill(0, 3, ['close_group', $user->id, $group->id]),
        ]);
        $group = $group->fresh();
        $open = Loan::where('member_group_id', $group->id)->whereNotNull('open_marker')->count();
        expect($open > 0 && ! $group->is_active)->toBeFalse("round {$round}: a closed group holds an open loan")
            ->and(collect($out)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0);
    }
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('records one approval when several people approve the same loan at once', function () {
    [$place, $user, $plan] = raceWorld();
    $debtor = raceMember($place, 1);
    [$old] = raceDebt($debtor, $user, $plan);
    $loan = raceLoan($debtor, $user, $plan);

    $out = raceRun(array_fill(0, 6, ['grant', $user->id, $loan->id]));

    expect(collect($out)->filter(fn ($l) => $l === 'GRANTED'))->toHaveCount(1)
        ->and(collect($out)->filter(fn ($l) => str_starts_with($l, 'REFUSED:rule:This loan already has a valid written-off override.')))->toHaveCount(5)
        ->and(LoanEligibilityOverride::where('loan_id', $loan->id)->count())->toBe(1)
        ->and(LoanEligibilityOverride::where('loan_id', $loan->id)->where('status', 'valid')->count())->toBe(1);
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('reads the balance consistently when a payment is reversed while a loan is approved or stepped on', function () {
    [$place, $user, $plan] = raceWorld();
    foreach (range(1, 4) as $round) {
        $debtor = raceMember($place, $round);
        [$old, $payment] = raceDebt($debtor, $user, $plan);
        $loan = raceLoan($debtor, $user, $plan);
        $before = (string) PaymentService::total($old->installments()->open()->get());

        // The approval and the reversal together.
        $out = raceRun([['grant', $user->id, $loan->id], ['reverse', $user->id, $payment->id]]);
        $row = LoanEligibilityOverride::where('loan_id', $loan->id)->sole();
        $now = (string) PaymentService::total($old->installments()->open()->get());
        expect($out)->toContain('GRANTED')->toContain('REVERSED')
            ->and($now)->toBe((string) \Brick\Math\BigDecimal::of($before)->plus('500')->toScale(2))
            // What was approved is a balance that really existed: before the reversal or after it, nothing in between.
            ->and([$before, $now])->toContain((string) $row->balance_at_approval)
            ->and(app(LoanEligibility::class)->assess($loan->fresh())['covered'])->toBe((string) $row->balance_at_approval === $now);

        // A step and a reversal together, on a loan that was approved at the lower balance.
        $debtor2 = raceMember($place, 10 + $round);
        [$old2, $payment2] = raceDebt($debtor2, $user, $plan);
        $loan2 = raceLoan($debtor2, $user, $plan);
        DB::transaction(fn () => app(LoanEligibility::class)->grant($loan2, $user, 'Approved'));
        $out2 = raceRun([['submit', $user->id, $loan2->id], ['reverse', $user->id, $payment2->id]]);
        $status = Loan::find($loan2->id)->status;
        expect($out2)->toContain('REVERSED')
            ->and(collect($out2)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0);
        // Either the step came first and saw the approved balance, or the reversal came first and the step was refused.
        if (in_array('SUBMITTED', $out2, true)) {
            expect($status)->toBe('review');
        } else {
            expect($status)->toBe('forming')
                ->and(collect($out2)->first(fn ($l) => str_starts_with($l, 'REFUSED:rule:The override approved for this loan no longer covers')))->not->toBeNull();
        }
    }
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('does not deadlock two group loans that name the same members in opposite order, and numbers loans in the order chosen', function () {
    [$place, $user, $plan] = raceWorld();
    foreach (range(1, 6) as $round) {
        $group = MemberGroup::create(['centre_id' => $place['centre']->id, 'code' => "B1C01G2{$round}", 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01']);
        $ids = collect(range(1, 3))->map(fn ($i) => activeMember(['group' => $group] + $place, $round * 10 + $i)->id)->all();
        $out = raceRun([
            ['group_loan', $user->id, $group->id, $plan->id, implode(',', $ids)],
            ['group_loan', $user->id, $group->id, $plan->id, implode(',', array_reverse($ids))],
        ]);
        expect(collect($out)->filter(fn ($l) => str_starts_with($l, 'CREATED:')))->toHaveCount(1)
            ->and(collect($out)->filter(fn ($l) => str_starts_with($l, 'REFUSED:rule:')))->toHaveCount(1)
            ->and(collect($out)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0);
        $created = (int) substr(collect($out)->first(fn ($l) => str_starts_with($l, 'CREATED:')), 8);
        $loans = Loan::where('group_loan_id', $created)->orderBy('id')->get();
        $chosen = in_array($loans->first()->member_id, [$ids[0]], true) ? $ids : array_reverse($ids);
        expect($loans->pluck('member_id')->all())->toBe($chosen)
            ->and($loans->pluck('loan_no')->all())->toBe($loans->pluck('loan_no')->sort()->values()->all());
    }
    Artisan::call('migrate:fresh', ['--force' => true]);
});

/** Starts one worker now and returns it, without waiting. */
function raceStart(array $job): Illuminate\Contracts\Process\InvokedProcess
{
    return Process::path(base_path())->timeout(120)->env(['DB_DATABASE' => 'kanthuvatti_pest', 'APP_ENV' => 'testing'])
        ->start([PHP_BINARY, 'tests/Concurrency/race.php', ...array_map('strval', $job)]);
}

function raceFinish(Illuminate\Contracts\Process\InvokedProcess $process): string
{
    $result = $process->wait();
    expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
    $out = preg_split('/\R/', trim($result->output()));
    expect($out[0])->toBe('DB:kanthuvatti_pest');

    return $out[1] ?? '';
}

// The three tests below fix the order instead of hoping for it: this process holds the locks of a loan that is
// half made, starts the other action, checks that it is waiting, and only then lets the first one commit.

it('makes a deactivation wait for a loan that is being made, and then refuses it', function () {
    [$place, $user, $plan] = raceWorld();
    $member = raceMember($place, 1);
    DB::beginTransaction();
    Member::lockForUpdate()->findOrFail($member->id);
    app(LoanService::class)->create(['member_id' => $member->id, 'repayment_plan_id' => $plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy'], $user);
    $worker = raceStart(['deactivate', $user->id, $member->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('the deactivation did not wait for the loan');
    DB::commit();

    expect(raceFinish($worker))->toStartWith('REFUSED:rule:')->and($member->fresh()->status)->toBe('active');
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('makes closing a group wait for a loan that is being made through it, and then refuses it', function () {
    [$place, $user, $plan] = raceWorld();
    $member = raceMember($place, 1);
    DB::beginTransaction();
    app(LoanService::class)->create(['member_id' => $member->id, 'repayment_plan_id' => $plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy'], $user);
    $worker = raceStart(['close_group', $user->id, $place['group']->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('closing the group did not wait for the loan');
    DB::commit();

    expect(raceFinish($worker))->toStartWith('REFUSED:rule:')->and($place['group']->fresh()->is_active)->toBeTrue();
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('makes an approval wait for a payment reversal that is in progress, and then reads the balance it left', function () {
    [$place, $user, $plan] = raceWorld();
    $debtor = raceMember($place, 1);
    [$old, $payment] = raceDebt($debtor, $user, $plan);
    $loan = raceLoan($debtor, $user, $plan);
    $before = (string) PaymentService::total($old->installments()->open()->get());

    DB::beginTransaction();
    app(PaymentService::class)->reverse($payment, 'Race', $user); // holds the written-off loan and its instalments
    $worker = raceStart(['grant', $user->id, $loan->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('the approval did not wait for the reversal');
    DB::commit();

    expect(raceFinish($worker))->toBe('GRANTED');
    $now = (string) PaymentService::total($old->installments()->open()->get());
    expect($now)->not->toBe($before)->and((string) LoanEligibilityOverride::where('loan_id', $loan->id)->sole()->balance_at_approval)->toBe($now);
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('makes a reversal wait for an approval in progress, and then ends that approval', function () {
    [$place, $user, $plan] = raceWorld();
    $debtor = raceMember($place, 1);
    [$old, $payment] = raceDebt($debtor, $user, $plan);
    $loan = raceLoan($debtor, $user, $plan);

    DB::beginTransaction();
    app(LoanEligibility::class)->grant($loan, $user, 'Race'); // holds the loan and reads the debt; not yet committed
    $worker = raceStart(['reverse', $user->id, $payment->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('the reversal did not wait for the approval');
    DB::commit();

    expect(raceFinish($worker))->toBe('REVERSED');
    $row = LoanEligibilityOverride::where('loan_id', $loan->id)->sole();
    expect($row->status)->toBe('invalidated')->and($row->invalidation_event)->toBe('payment_reversed')
        ->and($row->invalidating_payment_id)->toBe(LoanPayment::where('reversal_of_id', $payment->id)->value('id'))
        ->and($row->reason)->toBe('Race');
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('never accepts a stale approval: a step waits for a reversal in progress, is refused, and stays refused after money is recovered', function () {
    [$place, $user, $plan] = raceWorld();
    $debtor = raceMember($place, 1);
    [$old, $payment] = raceDebt($debtor, $user, $plan);
    $loan = raceLoan($debtor, $user, $plan);
    DB::transaction(fn () => app(LoanEligibility::class)->grant($loan, $user, 'Approved before the reversal'));

    DB::beginTransaction();
    app(PaymentService::class)->reverse($payment, 'Race', $user); // raises the debt and ends the approval, not yet committed
    $worker = raceStart(['submit', $user->id, $loan->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('the step did not wait for the reversal');
    DB::commit();

    expect(raceFinish($worker))->toStartWith('REFUSED:rule:The override approved for this loan no longer covers')
        ->and(Loan::find($loan->id)->status)->toBe('forming')
        ->and(LoanEligibilityOverride::where('loan_id', $loan->id)->sole()->status)->toBe('invalidated');

    // Money is recovered until the debt is below what was once approved: the approval stays ended.
    app(PaymentService::class)->direct(Loan::find($old->id), ['amount' => '980'], $user);
    app(PaymentService::class)->direct(Loan::find($old->id), ['amount' => '980'], $user);
    expect(LoanEligibilityOverride::where('loan_id', $loan->id)->sole()->status)->toBe('invalidated')
        ->and(fn () => app(LoanCycle::class)->submit(Loan::find($loan->id), $user))->toThrow(App\Exceptions\RuleException::class);
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('never leaves a valid approval below the debt, whichever of an approval and a reversal wins', function () {
    [$place, $user, $plan] = raceWorld();
    $outcomes = [];
    foreach (range(1, 6) as $round) {
        $debtor = raceMember($place, $round);
        [$old, $payment] = raceDebt($debtor, $user, $plan);
        $loan = raceLoan($debtor, $user, $plan);
        $out = raceRun([['grant', $user->id, $loan->id], ['reverse', $user->id, $payment->id]]);
        expect($out)->toContain('GRANTED')->toContain('REVERSED')->and(collect($out)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0);

        $debt = PaymentService::total($old->installments()->open()->get());
        foreach (LoanEligibilityOverride::where('loan_id', $loan->id)->get() as $row) {
            if ($row->status === 'valid') {
                expect(\Brick\Math\BigDecimal::of((string) $row->balance_at_approval)->isGreaterThanOrEqualTo($debt))->toBeTrue("round {$round}: a valid approval of {$row->balance_at_approval} is below the debt {$debt}");
            }
        }
        $row = LoanEligibilityOverride::where('loan_id', $loan->id)->sole();
        // Approved before the reversal: ended by it. Approved after it: valid at the higher debt.
        $outcomes[] = $row->status;
        expect($row->status === 'invalidated' ? $row->invalidation_event : 'valid')->toBe($row->status === 'invalidated' ? 'payment_reversed' : 'valid');
        // Whatever happened, money recovered afterwards does not make an ended approval valid again.
        app(PaymentService::class)->direct(Loan::find($old->id), ['amount' => '980'], $user);
        expect(LoanEligibilityOverride::where('loan_id', $loan->id)->sole()->status)->toBe($row->status);
    }
    expect($outcomes)->not->toBeEmpty();
    Artisan::call('migrate:fresh', ['--force' => true]);
});

// ---- lock order: the loans holding an approval first, the written-off loan after them -----------------------

it('locks the loan holding an approval before the written-off loan, so a step and a reversal cannot deadlock', function () {
    [$place, $user, $plan] = raceWorld();
    $debtor = raceMember($place, 1);
    [$old, $payment] = raceDebt($debtor, $user, $plan);
    $loan = raceLoan($debtor, $user, $plan);
    DB::transaction(fn () => app(LoanEligibility::class)->grant($loan, $user, 'Approved before the reversal'));

    // A step starts the way every step does: it locks the new loan, and only then reads the written-off one.
    DB::beginTransaction();
    Loan::whereKey($loan->id)->lockForUpdate()->first();
    $worker = raceStart(['reverse', $user->id, $payment->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('the reversal did not wait for the new loan');
    // The reversal is waiting for the new loan, so it must not hold the written-off loan yet: taking it without waiting works.
    $taken = true;
    try {
        Loan::whereKey($old->id)->lock('for update nowait')->first();
    } catch (Illuminate\Database\QueryException) {
        $taken = false;
    }
    expect($taken)->toBeTrue('the reversal locked the written-off loan before the new loan');
    // The step goes on to read the written-off loan. Before the fix this was the deadlock.
    expect(app(LoanEligibility::class)->assess(Loan::find($loan->id))['covered'])->toBeTrue();
    DB::commit();

    expect(raceFinish($worker))->toBe('REVERSED');
    expect(LoanEligibilityOverride::where('loan_id', $loan->id)->sole()->status)->toBe('invalidated');
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('locks the loans holding an approval before the loan being written off', function () {
    [$place, $user, $plan] = raceWorld();
    // The member's loan that is paid out and will be written off.
    $member = raceMember($place, 1);
    $paidOut = raceLoan($member, $user, $plan);
    foreach (['submit', 'review', 'approve', 'approve'] as $step) {
        app(LoanCycle::class)->{$step}(Loan::find($paidOut->id), $user);
    }
    app(LoanService::class)->disburse(Loan::find($paidOut->id), $user, 'cash', null);
    // A pending loan with an approval that was made for this member (the open-loan rule would not allow it in practice,
    // so the approval is written directly: only the order of the locks is being tested).
    $other = raceMember($place, 2);
    $pending = raceLoan($other, $user, $plan);
    [$earlier] = raceDebt(raceMember($place, 3), $user, $plan);
    LoanEligibilityOverride::create([
        'approval_ref' => (string) Illuminate\Support\Str::uuid(), 'loan_id' => $pending->id, 'loan_no' => $pending->loan_no, 'member_id' => $member->id,
        'written_off_loan_id' => $earlier->id, 'written_off_loan_no' => $earlier->loan_no, 'granted_at_status' => 'forming',
        'balance_at_approval' => '100.00', 'reason' => 'Test', 'approved_by' => $user->id, 'approved_at' => now(), 'status' => 'valid',
    ]);

    DB::beginTransaction();
    Loan::whereKey($pending->id)->lockForUpdate()->first();
    $worker = raceStart(['writeoff', $user->id, $paidOut->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('the write-off did not wait for the pending loan');
    $taken = true;
    try {
        Loan::whereKey($paidOut->id)->lock('for update nowait')->first();
    } catch (Illuminate\Database\QueryException) {
        $taken = false;
    }
    expect($taken)->toBeTrue('the write-off locked the loan being written off before the pending loan');
    DB::commit();

    expect(raceFinish($worker))->toBe('WRITTEN_OFF');
    $row = LoanEligibilityOverride::where('loan_id', $pending->id)->sole();
    expect(Loan::find($paidOut->id)->status)->toBe('written_off')->and($row->status)->toBe('invalidated')
        ->and($row->invalidation_event)->toBe('loan_written_off')->and($row->invalidating_loan_id)->toBe($paidOut->id);
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('lets two payments of one written-off loan be reversed at once, and ends the approval once', function () {
    [$place, $user, $plan] = raceWorld();
    foreach (range(1, 3) as $round) {
        $debtor = raceMember($place, $round);
        [$old, $first] = raceDebt($debtor, $user, $plan);
        $second = app(PaymentService::class)->direct(Loan::find($old->id), ['amount' => '300'], $user);
        $loan = raceLoan($debtor, $user, $plan);
        DB::transaction(fn () => app(LoanEligibility::class)->grant($loan, $user, 'Approved'));

        $out = raceRun([['reverse', $user->id, $first->id], ['reverse', $user->id, $second->id], ['submit', $user->id, $loan->id]]);
        expect(collect($out)->filter(fn ($l) => $l === 'REVERSED'))->toHaveCount(2)
            ->and(collect($out)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0);
        $row = LoanEligibilityOverride::where('loan_id', $loan->id)->sole();
        // The step either came first (and the loan moved on) or met the ended approval and was refused: never a database error.
        expect($row->status)->toBe('invalidated')->and($row->invalidation_event)->toBe('payment_reversed')
            ->and(ActivityLog::where('action', 'OVERRIDE_INVALIDATED')->where('payload->override_id', $row->id)->count())->toBe(1);
    }
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('lets a group loan step and a reversal for one of its members run together without a deadlock', function () {
    [$place, $user, $plan] = raceWorld();
    foreach (range(1, 3) as $round) {
        $group = MemberGroup::create(['centre_id' => $place['centre']->id, 'code' => "B1C01G3{$round}", 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01']);
        $members = collect(range(1, 2))->map(fn ($i) => activeMember(['group' => $group] + $place, $round * 10 + $i));
        [$oldA, $paymentA] = raceDebt($members[0], $user, $plan);
        [$oldB] = raceDebt($members[1], $user, $plan);
        $groupLoan = app(GroupLoanService::class)->create([
            'member_group_id' => $group->id, 'member_ids' => $members->pluck('id')->all(), 'repayment_plan_id' => $plan->id,
            'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
        ], $user);
        Loan::where('group_loan_id', $groupLoan->id)->pluck('id')->each(fn ($id) => signedForm($id));
        DB::transaction(fn () => app(LoanEligibility::class)->grantGroup($groupLoan, $user, 'Group approved'));

        $out = raceRun([['group_submit', $user->id, $groupLoan->id], ['reverse', $user->id, $paymentA->id]]);
        expect($out)->toContain('REVERSED')->and(collect($out)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0);
        $loans = Loan::where('group_loan_id', $groupLoan->id)->get();
        $loanA = $loans->firstWhere('member_id', $members[0]->id);
        $loanB = $loans->firstWhere('member_id', $members[1]->id);
        // All or none moved; the affected member's approval is ended, the other member's is untouched.
        expect($loans->pluck('status')->unique())->toHaveCount(1)
            ->and(LoanEligibilityOverride::where('loan_id', $loanA->id)->sole()->status)->toBe('invalidated')
            ->and(LoanEligibilityOverride::where('loan_id', $loanB->id)->sole()->status)->toBe('valid');
        if (in_array('GROUP_SUBMITTED', $out, true)) {
            expect($loans->pluck('status')->first())->toBe('review');
        } else {
            expect($loans->pluck('status')->first())->toBe('forming');
        }
    }
    Artisan::call('migrate:fresh', ['--force' => true]);
});

// ---- collection-sheet send-back: many reversals in one outer transaction -------------------------------------

/** A running loan of the member, paid out on 14 December. */
function racePaidOut(Member $member, User $user, $plan): Loan
{
    $loan = raceLoan($member, $user, $plan);
    foreach (['submit', 'review', 'approve', 'approve'] as $step) {
        app(LoanCycle::class)->{$step}(Loan::find($loan->id), $user);
    }
    app(LoanService::class)->disburse(Loan::find($loan->id), $user, 'cash', null);

    return Loan::find($loan->id);
}

/** The sheet of the centre for 23 December, submitted with the first week of every loan paid (980 each). */
function raceSheet(array $place, User $user): App\Models\CollectionSheet
{
    test()->travelTo('2026-12-23 06:00:00');
    $sheet = app(App\Services\CollectionSheetService::class)->open($place['centre'], '2026-12-23', $user);
    $lines = $sheet->lines()->get()->map(fn ($line) => ['line_id' => $line->id, 'received' => '980'])->all();

    return app(App\Services\CollectionSheetService::class)->submit($sheet, ['lines' => $lines], $user);
}

it('locks every loan of a send-back in one order, so another transaction that takes two of them cannot deadlock with it', function () {
    [$place, $user, $plan] = raceWorld();
    $a = racePaidOut(raceMember($place, 1), $user, $plan);
    $b = racePaidOut(raceMember($place, 2), $user, $plan);
    expect($a->id)->toBeLessThan($b->id);
    $sheet = raceSheet($place, $user);
    expect(LoanPayment::where('payment_type', 'repayment')->count())->toBe(2);

    // What a sheet submit does: the lower loan first, then the higher one.
    DB::beginTransaction();
    Loan::whereKey($a->id)->lockForUpdate()->first();
    $worker = raceStart(['send_back', $user->id, $sheet->id]);
    sleep(3);
    expect($worker->running())->toBeTrue('the send-back did not wait for the loan');
    $second = 'locked';
    try {
        Loan::whereKey($b->id)->lockForUpdate()->first();
    } catch (Illuminate\Database\QueryException $e) {
        $second = 'deadlock:'.($e->errorInfo[1] ?? '');
    }
    DB::rollBack();

    $out = raceFinish($worker);
    expect($second)->toBe('locked')->and($out)->toBe('SENT_BACK')
        ->and(LoanPayment::where('payment_type', 'reversal')->count())->toBe(2)
        ->and(App\Models\CollectionSheet::find($sheet->id)->status)->toBe('draft');
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('starts a send-back again whole after a deadlock, and never reverses or numbers a payment twice', function () {
    [$place, $user, $plan] = raceWorld();
    $a = racePaidOut(raceMember($place, 1), $user, $plan);
    $b = racePaidOut(raceMember($place, 2), $user, $plan);
    $sheet = raceSheet($place, $user);
    $last = (int) DB::table('number_sequences')->where('sequence_key', 'receipt')->value('last_value');

    $out = raceFinish(raceStart(['send_back_deadlock_once', $user->id, $sheet->id]));
    // 2 payments: the first pass wrote one reversal and was killed on the second (2 hits), the second pass wrote both (4 hits in all, the hook only throws on the second).
    expect($out)->toStartWith('SENT_BACK_AFTER_RETRY:');
    $reversals = LoanPayment::where('payment_type', 'reversal')->orderBy('id')->get();
    expect($reversals)->toHaveCount(2)
        ->and($reversals->pluck('reversal_of_id')->unique()->count())->toBe(2)
        ->and((int) DB::table('number_sequences')->where('sequence_key', 'receipt')->value('last_value'))->toBe($last + 2)
        ->and(App\Models\CollectionSheet::find($sheet->id)->status)->toBe('draft')
        ->and(woPaidLive($a->id) + woPaidLive($b->id))->toBe(0);
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('lets a send-back and a single reversal of one of its payments run together: each payment is reversed exactly once', function () {
    [$place, $user, $plan] = raceWorld();
    $a = racePaidOut(raceMember($place, 1), $user, $plan);
    $b = racePaidOut(raceMember($place, 2), $user, $plan);
    $sheet = raceSheet($place, $user);
    $second = LoanPayment::where('loan_id', $b->id)->where('payment_type', 'repayment')->firstOrFail();

    $sendBack = raceStart(['send_back', $user->id, $sheet->id]);
    $single = raceStart(['reverse', $user->id, $second->id]);
    $sendBack->wait();
    $single->wait();

    $reversals = LoanPayment::where('payment_type', 'reversal')->get();
    expect($reversals->pluck('reversal_of_id')->unique()->count())->toBe($reversals->count()) // never two reversals of one payment
        ->and($reversals->count())->toBeGreaterThanOrEqual(1)->and($reversals->count())->toBeLessThanOrEqual(2);
    // Whatever order they ran in, no half-sent-back sheet is left: all reversed with the sheet draft, or the send-back rolled back whole.
    $sheetNow = App\Models\CollectionSheet::find($sheet->id);
    if ($sheetNow->status === 'draft') {
        expect($reversals->count())->toBe(2);
    } else {
        expect($sheetNow->status)->toBe('submitted')->and($reversals->count())->toBe(1);
    }
    Artisan::call('migrate:fresh', ['--force' => true]);
});

function woPaidLive(int $loanId): int
{
    return LoanPayment::live()->where('loan_id', $loanId)->where('payment_type', 'repayment')->count();
}

it('sends a sheet back while a new loan of a written-off member is submitted: no deadlock, and the approval ends for good', function () {
    [$place, $user, $plan] = raceWorld();
    $debtor = raceMember($place, 1);
    $a = racePaidOut($debtor, $user, $plan);
    $b = racePaidOut(raceMember($place, 2), $user, $plan);
    $sheet = raceSheet($place, $user);
    DB::table('loans')->where('id', $a->id)->update(['status' => 'written_off']); // written off after its sheet payment
    $new = raceLoan($debtor, $user, $plan);
    DB::transaction(fn () => app(LoanEligibility::class)->grant($new, $user, 'Approved at the balance after the sheet'));
    $approved = LoanEligibilityOverride::where('loan_id', $new->id)->sole();

    $out = raceRun([['send_back', $user->id, $sheet->id], ['submit', $user->id, $new->id]]);
    $row = $approved->fresh();
    expect($out)->toContain('SENT_BACK')
        ->and(collect($out)->filter(fn ($l) => str_contains($l, 'database')))->toHaveCount(0)
        ->and(App\Models\CollectionSheet::find($sheet->id)->status)->toBe('draft')
        ->and(LoanPayment::where('payment_type', 'reversal')->count())->toBe(2)
        // The reversal raised the debt above what was approved: the approval is ended, whichever of the two came first.
        ->and($row->status)->toBe('invalidated')->and($row->invalidation_event)->toBe('payment_reversed')
        ->and(ActivityLog::where('action', 'OVERRIDE_INVALIDATED')->count())->toBe(1);
    if (in_array('SUBMITTED', $out, true)) {
        expect(Loan::find($new->id)->status)->toBe('review'); // the step came first, and saw an approval that was still good
    } else {
        expect(Loan::find($new->id)->status)->toBe('forming');
    }
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('reverses a payment once when two reversals of it wait for the same loan lock', function () {
    [$place, $user, $plan] = raceWorld();
    $a = racePaidOut(raceMember($place, 1), $user, $plan);
    $payment = app(PaymentService::class)->direct(Loan::find($a->id), ['amount' => '980'], $user);

    DB::beginTransaction();
    Loan::whereKey($a->id)->lockForUpdate()->first();
    $one = raceStart(['reverse', $user->id, $payment->id]);
    $two = raceStart(['reverse', $user->id, $payment->id]);
    sleep(3);
    DB::commit();
    $one->wait();
    $two->wait();

    // Both read the payment as live before they got the lock; the one that got it second must see the first one's reversal.
    expect(LoanPayment::where('reversal_of_id', $payment->id)->count())->toBe(1);
    Artisan::call('migrate:fresh', ['--force' => true]);
});

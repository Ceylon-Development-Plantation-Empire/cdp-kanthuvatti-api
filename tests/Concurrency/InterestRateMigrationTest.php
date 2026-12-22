<?php

use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\Setting;
use App\Models\User;
use App\Services\GroupLoanService;
use App\Services\LoanService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CdpRepaymentPlanSeeder;

// Changes the table itself, which a transaction cannot undo: it runs on the migrated database like the other
// tests of this folder, and leaves a fresh one behind.
uses(Tests\TestCase::class);

const IR_MIGRATION = 'database/migrations/2026_12_27_100000_widen_loan_interest_rate.php';

function irType(string $table): string
{
    return DB::selectOne('SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, 'interest_rate'])->t;
}

const IR_NAME = '2026_12_27_100000_widen_loan_interest_rate';

/** The migrations of Phase 2, which are newer than the interest-rate one and must stay applied. */
const IR_LATER = ['2026_12_28_100000_create_loan_eligibility_overrides_table', '2026_12_28_100100_add_loan_written_off_override_permission'];

/**
 * Rolls back the interest-rate migration and nothing else. `--path` limits what is rolled back to that file, but `--step`
 * counts from the newest migration, so it must cover the newer ones too: they are picked, found not to be in the path, and skipped.
 */
function irRollback(): void
{
    $newerOrSame = DB::table('migrations')->where('migration', '>=', IR_NAME)->count();
    Artisan::call('migrate:rollback', ['--path' => IR_MIGRATION, '--step' => $newerOrSame, '--force' => true]);
}

it('widens the loan and group-loan interest rate to six decimals, rolls back while that is safe, and refuses once it is not', function () {
    // 1. the database this process uses, before anything is changed
    expect(DB::connection()->getDatabaseName())->toBe('kanthuvatti_pest');
    Artisan::call('migrate:fresh', ['--force' => true]);
    expect(DB::connection()->getDatabaseName())->toBe('kanthuvatti_pest');

    // 2 and 3. applied: six decimals
    expect(irType('loans'))->toBe('decimal(10,6)')->and(irType('group_loans'))->toBe('decimal(10,6)')
        ->and(DB::table('migrations')->where('migration', '2026_12_27_100000_widen_loan_interest_rate')->exists())->toBeTrue();

    // 4. rolled back before any six-decimal record exists: four decimals again
    irRollback();
    expect(irType('loans'))->toBe('decimal(7,4)')->and(irType('group_loans'))->toBe('decimal(7,4)')
        ->and(DB::table('migrations')->where('migration', '2026_12_27_100000_widen_loan_interest_rate')->exists())->toBeFalse();
    // the newer Phase 2 migrations were not rolled back with it
    expect(DB::table('migrations')->whereIn('migration', IR_LATER)->count())->toBe(2)
        ->and(Schema::hasTable('loan_eligibility_overrides'))->toBeTrue();

    // 5. applied again
    Artisan::call('migrate', ['--force' => true]);
    expect(irType('loans'))->toBe('decimal(10,6)')->and(irType('group_loans'))->toBe('decimal(10,6)');

    // 6. a loan and a group loan at 3.933333%
    $place = makePlace();
    test()->seed(CdpRepaymentPlanSeeder::class);
    $user = User::factory()->create();
    signIn($user);
    Setting::put('group.min_members', 2);
    $plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->firstOrFail();
    $first = activeMember($place, 1);
    $loan = app(LoanService::class)->create([
        'member_id' => $first->id, 'repayment_plan_id' => $plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ], $user);
    $group = app(GroupLoanService::class)->create([
        'member_group_id' => $place['group']->id, 'member_ids' => [activeMember($place, 2)->id, activeMember($place, 3)->id], 'repayment_plan_id' => $plan->id,
        'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ], $user);
    $loan->update(['interest_rate' => '3.933333']);
    $group->update(['interest_rate' => '7.333333']);

    // 7. stored and read back with six decimals, by the table and by the model
    expect(DB::table('loans')->where('id', $loan->id)->value('interest_rate'))->toBe('3.933333')
        ->and(Loan::find($loan->id)->interest_rate)->toBe('3.933333')
        ->and(DB::table('group_loans')->where('id', $group->id)->value('interest_rate'))->toBe('7.333333')
        ->and(GroupLoan::find($group->id)->interest_rate)->toBe('7.333333')
        // a loan saved before the change keeps what it had, and what its snapshot says is untouched
        ->and($loan->fresh()->terms_snapshot['interest_rate'])->toBe('24');

    // 8. rolling back now would round those rates to four decimals: it must refuse and change nothing
    expect(fn () => irRollback())->toThrow(RuntimeException::class, 'more than four decimals');
    expect(irType('loans'))->toBe('decimal(10,6)')->and(irType('group_loans'))->toBe('decimal(10,6)')
        ->and(DB::table('loans')->where('id', $loan->id)->value('interest_rate'))->toBe('3.933333')
        ->and(DB::table('group_loans')->where('id', $group->id)->value('interest_rate'))->toBe('7.333333')
        ->and(DB::table('migrations')->where('migration', '2026_12_27_100000_widen_loan_interest_rate')->exists())->toBeTrue();

    // and it does roll back once nothing needs the extra decimals
    DB::table('loans')->where('id', $loan->id)->update(['interest_rate' => '4.000000']);
    DB::table('group_loans')->where('id', $group->id)->update(['interest_rate' => '7.000000']);
    irRollback();
    expect(irType('loans'))->toBe('decimal(7,4)')->and(irType('group_loans'))->toBe('decimal(7,4)')
        ->and(DB::table('loans')->where('id', $loan->id)->value('interest_rate'))->toBe('4.0000')
        ->and(DB::table('migrations')->whereIn('migration', IR_LATER)->count())->toBe(2);

    Artisan::call('migrate:fresh', ['--force' => true]); // leave a fresh database, with the migration applied, for the other suites
    expect(irType('loans'))->toBe('decimal(10,6)');
});

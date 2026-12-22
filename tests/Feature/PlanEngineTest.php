<?php

use App\Exceptions\LoanTermsException;
use App\Models\RepaymentPlan;
use App\Models\RepaymentPlanStage;
use App\Services\LoanCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;

/** [duration, stage rate (for reading only: it is worked out), Principal Each, weekly interest] of CDP-40W */
const CDP_STAGES = [[25, 15, 800, 180], [10, 6, 700, 180], [5, 3, 600, 180]];

/** An unsaved plan: CDP-40W version 2 unless something else is asked for. */
function draft(array $over = [], array $stages = CDP_STAGES): RepaymentPlan
{
    $plan = new RepaymentPlan($over + [
        'code' => 'T', 'frequency' => 'weekly', 'reference_amount' => 30000, 'total_duration' => 40, 'interest_mode' => 'PER_STAGE',
        'min_amount' => 1000, 'max_amount' => 1000000, 'fee_rate_min' => 1, 'fee_rate_default' => '3.933333', 'fee_rate_max' => 4,
        'gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18,
    ]);

    return $plan->setRelation('stages', collect(RepaymentPlan::numbered(array_map(
        fn (array $s) => array_combine(['duration', 'stage_interest_rate', 'principal_value', 'interest_value'], $s), $stages,
    ), $plan->interest_mode, $plan->weekly_interest))->map(fn (array $s) => new RepaymentPlanStage($s)));
}

function work(string $principal, array $over = [], array $stages = CDP_STAGES): array
{
    return app(LoanCalculator::class)->preview(draft($over, $stages), $principal);
}

function total(array $rows, string $key): string
{
    return (string) array_reduce($rows, fn (BigDecimal $sum, array $row) => $sum->plus($row[$key]), BigDecimal::zero())->toScale(2);
}

/** "1067.00x17 1066.00x8" */
function split_of(array $stage, string $key = 'principal_split'): string
{
    return implode(' ', array_map(fn (array $g) => "{$g['amount']}x{$g['count']}", $stage[$key]));
}

it('gives the accepted figures and reconciles every one of them', function (string $unit, string $principal, array $stagePrincipal, array $expected) {
    $r = work($principal, ['rounding_unit' => $unit]);

    expect(array_column($r['stages'], 'principal'))->toBe($stagePrincipal)
        ->and([$r['total_interest'], $r['total_repayment'], $r['fee'], $r['gst'], $r['total_charges'], $r['net_disbursement'], $r['total_customer_cost']])->toBe($expected)
        // Stage principal adds up to the loan, instalments to their stage, interest to the total.
        ->and(total($r['stages'], 'principal'))->toBe($r['principal'])
        ->and(total($r['rows'], 'principal'))->toBe($r['principal'])
        ->and(total($r['rows'], 'interest'))->toBe($r['total_interest'])
        ->and(total($r['rows'], 'total'))->toBe($r['total_repayment'])
        ->and(total($r['stages'], 'interest'))->toBe($r['total_interest'])
        ->and((string) BigDecimal::of($r['principal'])->plus($r['total_interest']))->toBe($r['total_repayment'])
        ->and((string) BigDecimal::of($r['fee'])->plus($r['gst']))->toBe($r['total_charges'])
        ->and((string) BigDecimal::of($r['principal'])->minus($r['total_charges']))->toBe($r['net_disbursement'])
        ->and((string) BigDecimal::of($r['total_repayment'])->plus($r['total_charges']))->toBe($r['total_customer_cost'])
        ->and($r['rows'])->toHaveCount(40)
        ->and($r['rows'][39]['closing'])->toBe('0.00');
    foreach ($r['stages'] as $stage) {
        $rows = array_values(array_filter($r['rows'], fn (array $row) => $row['installment_no'] >= $stage['from'] && $row['installment_no'] <= $stage['to']));
        expect(total($rows, 'principal'))->toBe($stage['principal'])->and(total($rows, 'interest'))->toBe($stage['interest']);
    }
})->with([
    '30,000 at 1' => ['1', '30000', ['20000.00', '7000.00', '3000.00'], ['7200.00', '37200.00', '1180.00', '212.00', '1392.00', '28608.00', '38592.00']],
    '40,000 at 1' => ['1', '40000', ['26667.00', '9333.00', '4000.00'], ['9600.00', '49600.00', '1573.00', '283.00', '1856.00', '38144.00', '51456.00']],
    '50,000 at 1' => ['1', '50000', ['33333.00', '11667.00', '5000.00'], ['12000.00', '62000.00', '1967.00', '354.00', '2321.00', '47679.00', '64321.00']],
    '30,002 at 1' => ['1', '30002', ['20001.00', '7001.00', '3000.00'], ['7200.00', '37202.00', '1180.00', '212.00', '1392.00', '28610.00', '38594.00']],
    '30,000 at 0.01' => ['0.01', '30000', ['20000.00', '7000.00', '3000.00'], ['7200.00', '37200.00', '1180.00', '212.40', '1392.40', '28607.60', '38592.40']],
    '40,000 at 0.01' => ['0.01', '40000', ['26666.67', '9333.33', '4000.00'], ['9600.00', '49600.00', '1573.33', '283.20', '1856.53', '38143.47', '51456.53']],
    '50,000 at 0.01' => ['0.01', '50000', ['33333.33', '11666.67', '5000.00'], ['12000.00', '62000.00', '1966.67', '354.00', '2320.67', '47679.33', '64320.67']],
    '30,002 at 0.01' => ['0.01', '30002', ['20001.33', '7000.47', '3000.20'], ['7200.48', '37202.48', '1180.08', '212.41', '1392.49', '28609.51', '38594.97']],
]);

it('gives 980, 880 and 780 on the reference amount, and less on a smaller loan', function () {
    expect(array_column(work('30000')['stages'], 'instalment'))->toBe(['980.00', '880.00', '780.00']);
    $small = work('15000');
    expect(array_column($small['stages'], 'instalment'))->toBe(['490.00', '440.00', '390.00'])
        ->and($small['scaling_factor'])->toBe('0.50000000');
});

it('puts the units that do not divide on the earliest instalments', function () {
    $r = work('40000');

    expect(split_of($r['stages'][0]))->toBe('1067.00x17 1066.00x8')
        ->and($r['rows'][0]['principal'])->toBe('1067.00')
        ->and($r['rows'][24]['principal'])->toBe('1066.00')
        ->and(split_of($r['stages'][0], 'interest_split'))->toBe('240.00x25');
});

it('gives the earlier stage the unit when two remainders are equal', function () {
    $r = work('100', ['total_duration' => 30, 'gst_treatment' => 'DISABLED'], [[10, 5, 1000, 150], [10, 5, 1000, 150], [10, 5, 1000, 150]]);

    expect(array_column($r['stages'], 'principal'))->toBe(['34.00', '33.00', '33.00']);
});

/** loans.scaling_factor keeps 8 decimals: enough to show, not enough to calculate with. */
it('never works money out from a rounded scaling factor', function () {
    $stages = [[25, 15, 80000, 18000], [10, 6, 70000, 18000], [5, 3, 60000, 18000]];
    $r = work('1000000', ['reference_amount' => 3000000, 'rounding_unit' => '0.01', 'max_amount' => 100000000], $stages);
    $rounded = BigDecimal::of($r['scaling_factor']);
    $fromRounded = fn (int $stageTotal) => (string) $rounded->multipliedBy($stageTotal)->toScale(2, RoundingMode::DOWN);

    expect($r['scaling_factor'])->toBe('0.33333333')
        ->and((string) $rounded->multipliedBy(3000000)->toScale(2))->toBe('999999.99') // a paisa short of the loan
        ->and($fromRounded(300000))->toBe('99999.99')
        ->and($r['stages'][2]['principal'])->toBe('100000.00')
        ->and(total($r['rows'], 'principal'))->toBe('1000000.00');
});

it('takes the fee by the three GST treatments', function () {
    expect(work('30000', ['gst_treatment' => 'DISABLED']))->toMatchArray(['fee' => '1180.00', 'gst' => '0.00', 'total_charges' => '1180.00', 'net_disbursement' => '28820.00'])
        ->and(work('30000'))->toMatchArray(['fee' => '1180.00', 'gst' => '212.00', 'total_charges' => '1392.00'])
        ->and(work('30000', ['gst_treatment' => 'INCLUDED', 'fee_type' => 'fixed', 'fee_amount' => 1180]))
        ->toMatchArray(['fee' => '1000.00', 'gst' => '180.00', 'total_charges' => '1180.00', 'net_disbursement' => '28820.00']);
});

it('takes a fixed fee as configured, and says what is missing about the fee', function () {
    $fixed = ['fee_type' => 'fixed', 'fee_amount' => 3000, 'gst_treatment' => 'DISABLED'];

    expect(work('30000', $fixed))->toMatchArray(['fee' => '3000.00', 'fee_rate' => '10'])
        ->and(fn () => work('2000', $fixed))->toThrow(LoanTermsException::class, 'more than the loan')
        ->and(fn () => work('30000', ['fee_type' => 'fixed', 'fee_amount' => null]))->toThrow(LoanTermsException::class, 'Enter the fee amount.')
        ->and(fn () => work('30000', ['fee_rate_default' => null]))->toThrow(LoanTermsException::class, 'Enter the fee rate.')
        ->and(fn () => work('30000', ['gst_rate' => null]))->toThrow(LoanTermsException::class, 'Enter the GST rate.')
        // The company limits are checked when a plan is saved; the working takes the fee as configured.
        ->and(work('30000', ['fee_rate_default' => 5, 'gst_treatment' => 'DISABLED'])['fee'])->toBe('1500.00');
});

it('still shows principal and interest when the fee is missing or wrong', function () {
    $r = app(LoanCalculator::class)->preview(draft(['fee_rate_default' => null]), '30000', true);

    expect($r['total_interest'])->toBe('7200.00')->and($r['total_repayment'])->toBe('37200.00')->and($r['rows'])->toHaveCount(40)
        ->and($r['fee'])->toBeNull()->and($r['gst'])->toBeNull()->and($r['net_disbursement'])->toBeNull()->and($r['total_customer_cost'])->toBeNull()
        ->and($r['fee_error'])->toBe(['message' => 'Enter the fee rate.', 'field' => 'fee_rate_default'])
        ->and(app(LoanCalculator::class)->preview(draft(), '30000', true)['fee_error'])->toBeNull();
});

it('refuses stages that do not add up to the plan duration, and a bad weekly interest', function () {
    $calculator = app(LoanCalculator::class);

    expect($calculator->problems(draft(['total_duration' => 41])))->toBe(['Stages add up to 40 weeks, but the plan duration is 41 weeks.'])
        ->and($calculator->problems(draft([], [[25, 15, 0, 0], [10, 6, 700, 0], [5, 3, 600, 0]])))->toBe(['Principal Each must be greater than zero.'])
        ->and($calculator->problems(draft([], [[0, 15, 800, 0], [35, 9, 700, 0], [5, 0, 600, 0]])))->toBe(['Stage duration must be greater than zero.'])
        ->and($calculator->problems(draft([], [[25, 15, 800, -1], [10, 6, 700, 180], [5, 3, 600, 180]])))->toBe(['Weekly interest cannot be negative.'])
        ->and($calculator->problems(draft(['interest_mode' => 'SAME'])))->toBe(['Enter the weekly interest.'])
        ->and($calculator->problems(draft(['interest_mode' => 'SAME', 'weekly_interest' => '0'])))->toBe([])
        ->and($calculator->problems(draft(['min_amount' => 5000, 'max_amount' => 1000])))->toBe(['The minimum loan amount must not be more than the maximum.']);
});

it('checks the minimum, maximum, step, unit and status when lending', function () {
    $plan = draft(['code' => 'LEND', 'name' => 'Lending', 'loan_type' => 'both', 'min_amount' => 10000, 'max_amount' => 50000, 'amount_increment' => 5000]);
    $stages = $plan->stages;
    $plan->unsetRelation('stages')->save();
    $plan->stages()->createMany($stages->map->getAttributes()->all());
    $plan->load('stages');
    $lend = fn (string $amount) => app(LoanCalculator::class)->calculate($plan, $amount, Carbon::parse('2026-12-14'));

    expect(fn () => $lend('30000'))->toThrow(LoanTermsException::class, 'not active'); // a draft cannot be lent on
    $plan->forceFill(['status' => 'APPROVED'])->save();
    expect(fn () => $lend('30000'))->toThrow(LoanTermsException::class, 'not active');
    $plan->forceFill(['status' => 'ACTIVE'])->save();
    expect($lend('30000')['principal'])->toBe('30000.00')
        ->and(fn () => $lend('5000'))->toThrow(LoanTermsException::class, 'between 10000 and 50000')
        ->and(fn () => $lend('55000'))->toThrow(LoanTermsException::class, 'between')
        ->and(fn () => $lend('32000'))->toThrow(LoanTermsException::class, 'steps of 5000')
        ->and(fn () => work('30000.50'))->toThrow(LoanTermsException::class, 'whole rupees');
});

it('keeps one instalment per period whatever the frequency', function (string $frequency, array $dates) {
    $r = work('30000', ['frequency' => $frequency]);

    expect($r['rows'])->toHaveCount(40)->and($r['plan']['frequency'])->toBe($frequency)
        ->and(app(LoanCalculator::class)->datesFrom($frequency, Carbon::parse('2027-01-31'), 3))->toBe($dates);
})->with([
    ['weekly', ['2027-01-31', '2027-02-07', '2027-02-14']],
    ['fortnightly', ['2027-01-31', '2027-02-14', '2027-02-28']],
    ['monthly', ['2027-01-31', '2027-02-28', '2027-03-31']],
]);

it('dates instalments from the meeting day', function () {
    $calculator = app(LoanCalculator::class);
    $on = Carbon::parse('2026-12-14'); // a Monday

    expect($calculator->dueDates('weekly', $on, 3, 3, 7))->toBe(['2026-12-23', '2026-12-30', '2027-01-06'])
        ->and($calculator->dueDates('fortnightly', $on, 1, 2, 7))->toBe(['2026-12-21', '2027-01-04']);
});

/** Section C: spec tables for the totals; the weekly splits follow the Section 7 rule. */
it('splits 40,000 and 50,000 to the paisa', function (string $principal, array $principalSplits, array $interestSplits, array $stageInterest, array $money) {
    $r = work($principal, ['rounding_unit' => '0.01']);

    expect(array_map(fn (array $stage) => split_of($stage), $r['stages']))->toBe($principalSplits)
        ->and(array_map(fn (array $stage) => split_of($stage, 'interest_split'), $r['stages']))->toBe($interestSplits)
        ->and(array_column($r['stages'], 'interest'))->toBe($stageInterest)
        ->and([$r['fee'], $r['gst'], $r['total_charges'], $r['net_disbursement'], $r['total_repayment'], $r['total_customer_cost']])->toBe($money);
})->with([
    '40,000' => ['40000', ['1066.67x17 1066.66x8', '933.34x3 933.33x7', '800.00x5'], ['240.00x25', '240.00x10', '240.00x5'],
        ['6000.00', '2400.00', '1200.00'], ['1573.33', '283.20', '1856.53', '38143.47', '49600.00', '51456.53']],
    '50,000' => ['50000', ['1333.34x8 1333.33x17', '1166.67x7 1166.66x3', '1000.00x5'], ['300.00x25', '300.00x10', '300.00x5'],
        ['7500.00', '3000.00', '1500.00'], ['1966.67', '354.00', '2320.67', '47679.33', '62000.00', '64320.67']],
]);

/** Section D: exact shares 20001.33…, 7000.47… and 3000.2 — the one rupee left goes to stage 2. */
it('gives stage 2 the last rupee of 30,002, having the largest remainder', function () {
    $r = work('30002');

    expect(array_column($r['stages'], 'principal'))->toBe(['20001.00', '7001.00', '3000.00'])
        ->and(total($r['stages'], 'principal'))->toBe('30002.00');
});

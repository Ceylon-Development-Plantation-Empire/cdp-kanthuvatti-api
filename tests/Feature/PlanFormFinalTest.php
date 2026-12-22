<?php

use App\Models\RepaymentPlan;
use App\Models\RepaymentPlanStage;
use App\Services\LoanCalculator;

/**
 * Self-contained. An unsaved plan from [weeks, Principal Each, weekly interest] rows.
 * Mode "SAME" uses $shared for every stage; "PER_STAGE" uses the third figure of each row.
 */
function ffPlan(array $stages, array $over = [], string $mode = 'SAME', ?string $shared = '180'): RepaymentPlan
{
    $plan = new RepaymentPlan($over + [
        'code' => 'F', 'frequency' => 'weekly', 'total_duration' => array_sum(array_column($stages, 0)),
        'interest_mode' => $mode, 'weekly_interest' => $shared, 'min_amount' => 1000, 'max_amount' => 1000000000,
        'fee_rate_min' => 1, 'fee_rate_default' => '3.933333', 'fee_rate_max' => 4, 'gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18,
    ]);

    return $plan->setRelation('stages', collect(RepaymentPlan::numbered(array_map(
        fn (array $s) => ['duration' => $s[0], 'principal_value' => $s[1], 'interest_value' => $s[2] ?? null], $stages,
    ), $mode, $shared))->map(fn (array $s) => new RepaymentPlanStage($s)));
}

/** [weeks, Principal Each, weekly interest] */
const FF_CDP = [[25, 800, 180], [10, 700, 180], [5, 600, 180]];
const FF_FIFTY = [[25, 700, 180], [10, 600, 180], [5, 500, 180], [10, 400, 120]];
const FF_MODE_B = [[25, 800, 180], [10, 700, 220], [5, 600, 150]];

function ffWork(string $principal, array $stages = FF_CDP, array $over = [], string $mode = 'SAME', ?string $shared = '180'): array
{
    return app(LoanCalculator::class)->preview(ffPlan($stages, $over, $mode, $shared), $principal);
}

function ffSum(array $rows, string $key): string
{
    return array_reduce($rows, fn ($c, $row) => bcadd($c, $row[$key], 2), '0.00');
}

it('works out B from the stages, and the stage principal as an exact fraction of the loan', function () {
    $r = ffWork('40000');

    expect($r['principal_basis'])->toBe('30000.00')
        ->and(array_map(fn ($s) => $s['principal_split'], $r['stages']))->toBe([
            [['amount' => '1067.00', 'count' => 17], ['amount' => '1066.00', 'count' => 8]],
            [['amount' => '934.00', 'count' => 3], ['amount' => '933.00', 'count' => 7]],
            [['amount' => '800.00', 'count' => 5]],
        ])
        ->and(array_column($r['stages'], 'principal'))->toBe(['26667.00', '9333.00', '4000.00'])
        ->and(array_column($r['stages'], 'allocation_percent'))->toBe(['66.6667', '23.3333', '10.0000'])
        ->and($r['stages'][0]['interest_split'])->toBe([['amount' => '240.00', 'count' => 25]]);
});

it('Mode A: one weekly interest of 180 gives 15%, 6%, 3%, total 24%, and 240 a week on 40,000', function () {
    $r = ffWork('40000');

    expect(array_column($r['stages'], 'stage_rate'))->toBe(['15', '6', '3'])
        ->and($r['total_interest_rate'])->toBe('24')->and($r['interest_mode'])->toBe('SAME')
        ->and(array_column($r['stages'], 'weekly_interest_typed'))->toBe(['180.00', '180.00', '180.00'])
        ->and(array_column($r['stages'], 'weekly_interest'))->toBe(['240.00', '240.00', '240.00'])
        ->and($r['weekly_interest_same'])->toBeTrue()
        ->and($r['total_interest'])->toBe('9600.00')->and($r['total_repayment'])->toBe('49600.00');
});

it('Mode B: 180 / 220 / 150 gives 15%, 7.333333%, 2.5%, total 24.833333%, each stage scaled alone', function () {
    $r = ffWork('30000', FF_MODE_B, [], 'PER_STAGE', null);
    $big = ffWork('40000', FF_MODE_B, [], 'PER_STAGE', null);

    expect(array_column($r['stages'], 'stage_rate'))->toBe(['15', '7.333333', '2.5'])
        ->and($r['total_interest_rate'])->toBe('24.833333')->and($r['interest_mode'])->toBe('PER_STAGE')
        ->and(array_column($r['stages'], 'interest'))->toBe(['4500.00', '2200.00', '750.00'])
        ->and($r['total_interest'])->toBe('7450.00')->and($r['weekly_interest_same'])->toBeFalse()
        ->and(array_column($r['stages'], 'weekly_interest'))->toBe(['180.00', '220.00', '150.00'])
        // 40,000: the actual weekly interest is each typed figure x 40,000 / 30,000; the instalments are that to the rupee.
        ->and(array_column($big['stages'], 'weekly_interest_actual'))->toBe(['240.00', '293.33', '200.00'])
        ->and($big['stages'][1]['interest_split'])->toBe([['amount' => '294.00', 'count' => 3], ['amount' => '293.00', 'count' => 7]])
        ->and($big['total_interest'])->toBe('9933.00')
        ->and(ffSum($big['rows'], 'interest'))->toBe('9933.00');
});

it('gives the accepted figures at both rounding units, and everything reconciles', function (string $loan, string $unit, string $interest, string $repay, string $fee, string $gst, string $net, string $cost) {
    $r = ffWork($loan, FF_CDP, ['rounding_unit' => $unit]);

    expect([$r['total_interest'], $r['total_repayment'], $r['fee'], $r['gst'], $r['net_disbursement'], $r['total_customer_cost']])->toBe([$interest, $repay, $fee, $gst, $net, $cost]);
    $loanText = number_format((float) $loan, 2, '.', '');
    expect(ffSum($r['rows'], 'principal'))->toBe($loanText)
        ->and(array_reduce($r['stages'], fn ($c, $s) => bcadd($c, $s['principal'], 2), '0.00'))->toBe($loanText)
        ->and(ffSum($r['rows'], 'interest'))->toBe($interest)->and(bcadd(ffSum($r['rows'], 'principal'), ffSum($r['rows'], 'interest'), 2))->toBe($repay)
        ->and(bcsub($loanText, $r['total_charges'], 2))->toBe($net);
})->with([
    ['30000', '1', '7200.00', '37200.00', '1180.00', '212.00', '28608.00', '38592.00'],
    ['30002', '1', '7200.00', '37202.00', '1180.00', '212.00', '28610.00', '38594.00'],
    ['40000', '1', '9600.00', '49600.00', '1573.00', '283.00', '38144.00', '51456.00'],
    ['50000', '1', '12000.00', '62000.00', '1967.00', '354.00', '47679.00', '64321.00'],
    ['30000', '0.01', '7200.00', '37200.00', '1180.00', '212.40', '28607.60', '38592.40'],
    ['40000', '0.01', '9600.00', '49600.00', '1573.33', '283.20', '38143.47', '51456.53'],
]);

it('gives 30,002 a principal split of 20,001 / 7,001 / 3,000 at 1 rupee', function () {
    expect(array_column(ffWork('30002')['stages'], 'principal'))->toBe(['20001.00', '7001.00', '3000.00']);
});

it('a stored rate that is typed in an old plan still gives the same figures', function () {
    // A plan from before the weekly interest was typed: mode empty, stage rates stored.
    $plan = new RepaymentPlan(['code' => 'OLD', 'frequency' => 'weekly', 'total_duration' => 40, 'interest_rate_default' => 24, 'min_amount' => 1000,
        'max_amount' => 100000, 'fee_rate_min' => 1, 'fee_rate_default' => '3.933333', 'fee_rate_max' => 4, 'gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18]);
    $plan->setRelation('stages', collect([[25, 15, 800], [10, 6, 700], [5, 3, 600]])->map(fn ($s, $i) => new RepaymentPlanStage([
        'stage_no' => $i + 1, 'duration' => $s[0], 'stage_interest_rate' => $s[1], 'principal_value' => $s[2], 'interest_value' => 180])));
    $calculator = app(LoanCalculator::class);
    $r = $calculator->preview($plan, '40000');

    expect($calculator->problems($plan))->toBe([])
        ->and([$r['total_interest'], $r['total_customer_cost'], $r['stages'][0]['weekly_interest_typed']])->toBe(['9600.00', '51456.00', '180.00']);
});

it('allows 0 weekly interest', function () {
    $free = ffWork('30000', FF_CDP, [], 'SAME', '0');
    $oneFree = ffWork('30000', [[25, 800, 180], [10, 700, 0], [5, 600, 180]], [], 'PER_STAGE', null);

    expect($free['total_interest'])->toBe('0.00')->and($free['total_repayment'])->toBe('30000.00')
        ->and(app(LoanCalculator::class)->problems(ffPlan(FF_CDP, [], 'SAME', '0')))->toBe([])
        ->and($oneFree['stages'][1]['interest'])->toBe('0.00')->and($oneFree['total_interest'])->toBe('5400.00');
});

it('lets weekly interest differ by stage in the 50-week plan: 28% and 120 a week in stage 4', function () {
    $r = ffWork('30000', FF_FIFTY, [], 'PER_STAGE', null);

    expect(array_column($r['stages'], 'weekly_interest'))->toBe(['180.00', '180.00', '180.00', '120.00'])
        ->and(array_column($r['stages'], 'stage_rate'))->toBe(['15', '6', '3', '4'])
        ->and($r['total_interest_rate'])->toBe('28')->and($r['weekly_interest_same'])->toBeFalse()
        ->and($r['total_interest'])->toBe('8400.00')->and($r['principal_basis'])->toBe('30000.00')
        ->and(app(LoanCalculator::class)->problems(ffPlan(FF_FIFTY, [], 'PER_STAGE', null)))->toBe([]);
});

it('allocates by the exact fraction, not a rounded percentage', function () {
    // 2/3 of 999,999,999 is 666,666,666 exactly; 66.6667% of it would give 666,666,696.
    $r = ffWork('999999999');

    expect($r['stages'][0]['principal'])->toBe('666666666.00')->and($r['stages'][1]['principal'])->toBe('233333333.00')
        ->and(bcadd(bcadd($r['stages'][0]['principal'], $r['stages'][1]['principal'], 2), $r['stages'][2]['principal'], 2))->toBe('999999999.00');
});

it('numbers the week ranges again whenever the stages change or move', function () {
    $ranges = fn (array $stages) => array_map(fn ($s) => [$s['from_period'], $s['to_period']], RepaymentPlan::numbered(array_map(
        fn ($s) => ['duration' => $s[0], 'principal_value' => $s[1], 'interest_value' => $s[2]], $stages), 'PER_STAGE'));

    expect($ranges(FF_CDP))->toBe([[1, 25], [26, 35], [36, 40]])
        ->and($ranges([[20, 800, 180], [10, 700, 180], [5, 600, 180]]))->toBe([[1, 20], [21, 30], [31, 35]])
        ->and($ranges([FF_CDP[2], FF_CDP[0], FF_CDP[1]]))->toBe([[1, 5], [6, 30], [31, 40]]);
});

it('keeps a stage with its own weekly interest when the stages are reordered', function () {
    $r = ffWork('30000', [FF_MODE_B[2], FF_MODE_B[0], FF_MODE_B[1]], [], 'PER_STAGE', null);

    expect(array_column($r['stages'], 'weekly_interest_typed'))->toBe(['150.00', '180.00', '220.00'])
        ->and(array_column($r['stages'], 'weekly_interest'))->toBe(['150.00', '180.00', '220.00'])
        ->and($r['total_interest'])->toBe('7450.00');
});

function ffBody(array $over = []): array
{
    $stage = fn (int $w, int $each, $weekly = 180) => ['name' => "S{$w}", 'duration' => $w, 'principal_value' => $each, 'interest_value' => $weekly];

    return $over + ['code' => 'FF', 'name' => 'Final', 'effective_from' => '2026-12-01', 'loan_type' => 'both', 'frequency' => 'weekly', 'total_duration' => 40, 'interest_mode' => 'SAME',
        'weekly_interest' => 180, 'min_amount' => 1000, 'max_amount' => 100000, 'fee_rate_default' => '3.933333',
        'stages' => [$stage(25, 800), $stage(10, 700), $stage(5, 600)]];
}

it('says in English and Tamil why a plan is refused, even when the form is bypassed', function () {
    actingAsWithPermissions(['Repayment Plan Index', 'Repayment Plan Create', 'Repayment Plan Update'], 'Super Admin');
    $stages = ffBody()['stages'];
    $with = fn (array $over) => array_replace_recursive(ffBody(), $over);

    $this->postJson('/api/v1/repayment-plans', ffBody(['stages' => [...array_slice($stages, 0, 2), ['duration' => 10] + $stages[2]]]))->assertStatus(422)
        ->assertJsonPath('errors.0.messages.0', 'Stages add up to 45 weeks, but the plan duration is 40 weeks.');
    $this->postJson('/api/v1/repayment-plans', ffBody(['stages' => []]))->assertStatus(422)
        ->assertJsonPath('errors.0.messages.0', 'At least one repayment stage is required.');
    $this->postJson('/api/v1/repayment-plans', $with(['stages' => [0 => ['duration' => 0]]]))->assertStatus(422)
        ->assertJsonFragment(['Stage duration must be greater than zero.']);
    $this->postJson('/api/v1/repayment-plans', $with(['stages' => [1 => ['principal_value' => 0]]]))->assertStatus(422)
        ->assertJsonFragment(['Principal Each must be greater than zero.']);
    $this->postJson('/api/v1/repayment-plans', ffBody(['weekly_interest' => -1]))->assertStatus(422)
        ->assertJsonFragment(['Weekly interest cannot be negative.']);
    $this->postJson('/api/v1/repayment-plans', ffBody(['weekly_interest' => null]))->assertStatus(422)
        ->assertJsonFragment(['Enter the weekly interest.']);
    $this->postJson('/api/v1/repayment-plans', $with(['interest_mode' => 'PER_STAGE', 'stages' => [1 => ['interest_value' => -5]]]))->assertStatus(422)
        ->assertJsonFragment(['Weekly interest cannot be negative.']);
    $this->postJson('/api/v1/repayment-plans', $with(['interest_mode' => 'PER_STAGE', 'stages' => [1 => ['interest_value' => null]]]))->assertStatus(422)
        ->assertJsonFragment(['Enter the weekly interest for every stage.']);
    $this->postJson('/api/v1/repayment-plans', ffBody(['min_amount' => 5000, 'max_amount' => 1000]))->assertStatus(422);
    // A rate is worked out, never accepted.
    $this->postJson('/api/v1/repayment-plans', ffBody(['interest_rate_default' => 24]))->assertStatus(422);
    $this->postJson('/api/v1/repayment-plans', $with(['stages' => [0 => ['stage_interest_rate' => 15]]]))->assertStatus(422);
    expect(RepaymentPlan::count())->toBe(0);

    $this->withHeader('Accept-Language', 'ta')->postJson('/api/v1/repayment-plans', ffBody(['stages' => [...array_slice($stages, 0, 2), ['duration' => 10] + $stages[2]]]))->assertStatus(422)
        ->assertJsonPath('errors.0.messages.0', 'நிலைகள் மொத்தம் 45 வாரங்கள், ஆனால் திட்டத்தின் காலம் 40 வாரங்கள்.');
    $this->withHeader('Accept-Language', 'ta')->postJson('/api/v1/repayment-plans', ffBody(['weekly_interest' => -1]))->assertStatus(422)
        ->assertJsonFragment(['வாராந்திர வட்டி குறையாக இருக்கக் கூடாது.']);
});

it('saves the 50-week plan with no rate typed, and works the rates out', function () {
    actingAsWithPermissions(['Repayment Plan Index', 'Repayment Plan Create', 'Repayment Plan Update'], 'Super Admin');
    $stage = fn (int $w, int $each, int $weekly) => ['name' => "S{$w}", 'duration' => $w, 'principal_value' => $each, 'interest_value' => $weekly];
    $body = ffBody(['code' => 'FIFTY', 'total_duration' => 50, 'interest_mode' => 'PER_STAGE', 'weekly_interest' => null,
        'stages' => [$stage(25, 700, 180), $stage(10, 600, 180), $stage(5, 500, 180), $stage(10, 400, 120)]]);

    $id = $this->postJson('/api/v1/repayment-plans', $body)->assertCreated()->assertJsonPath('data.reference_amount', '30000.00')->json('data.id');
    $plan = RepaymentPlan::with('stages')->find($id);
    $preview = $this->postJson('/api/v1/repayment-plans/preview', ['principals' => ['30000']] + $body)->assertOk()->json('data.0');

    expect($plan->stages->pluck('stage_interest_rate')->map(fn ($v) => (float) $v)->all())->toBe([15.0, 6.0, 3.0, 4.0])
        ->and((float) $plan->interest_rate_default)->toBe(28.0)->and($plan->interest_mode)->toBe('PER_STAGE')
        ->and($plan->stages->pluck('from_period')->all())->toBe([1, 26, 36, 41])
        ->and($preview['stages'][3]['weekly_interest'])->toBe('120.00')->and($preview['total_interest_rate'])->toBe('28');
});

it('keeps both the shared value and the stage values when the mode is switched and back', function () {
    actingAsWithPermissions(['Repayment Plan Index', 'Repayment Plan Create', 'Repayment Plan Update'], 'Super Admin');
    $stage = fn (int $w, int $each, int $weekly) => ['name' => "S{$w}", 'duration' => $w, 'principal_value' => $each, 'interest_value' => $weekly];
    $stages = [$stage(25, 800, 180), $stage(10, 700, 220), $stage(5, 600, 150)];
    $id = $this->postJson('/api/v1/repayment-plans', ffBody(['stages' => $stages, 'weekly_interest' => 170]))->assertCreated()->json('data.id');

    $same = RepaymentPlan::with('stages')->find($id);
    expect((float) $same->weekly_interest)->toBe(170.0)->and($same->stages->pluck('interest_value')->map(fn ($v) => (float) $v)->all())->toBe([180.0, 220.0, 150.0])
        ->and($same->stages->pluck('stage_interest_rate')->map(fn ($v) => round((float) $v, 4))->all())->toBe([14.1667, 5.6667, 2.8333]);

    // Switch to per stage: the stage values count and the shared one is still stored.
    $this->putJson("/api/v1/repayment-plans/{$id}", ['interest_mode' => 'PER_STAGE'])->assertOk();
    $per = RepaymentPlan::with('stages')->find($id);
    expect((float) $per->weekly_interest)->toBe(170.0)->and(round((float) $per->interest_rate_default, 4))->toBe(24.8333)
        ->and($per->stages->pluck('stage_interest_rate')->map(fn ($v) => round((float) $v, 4))->all())->toBe([15.0, 7.3333, 2.5]);

    // And back: the same stage values are still there.
    $this->putJson("/api/v1/repayment-plans/{$id}", ['interest_mode' => 'SAME'])->assertOk();
    $back = RepaymentPlan::with('stages')->find($id);
    expect($back->stages->pluck('interest_value')->map(fn ($v) => (float) $v)->all())->toBe([180.0, 220.0, 150.0])
        ->and((float) $back->weekly_interest)->toBe(170.0)->and(round((float) $back->interest_rate_default, 4))->toBe(22.6667);
});

it('keeps CDP version 1 and version 2 on B = 30,000 and the same accepted results', function () {
    $this->seed(Database\Seeders\CdpRepaymentPlanSeeder::class);
    $v1 = RepaymentPlan::with('stages')->first();
    $calculator = app(LoanCalculator::class);

    expect($calculator->basis($v1)->toScale(2)->__toString())->toBe('30000.00')
        ->and($v1->interest_mode)->toBe('SAME')->and((float) $v1->weekly_interest)->toBe(180.0)
        ->and($v1->stages->pluck('stage_interest_rate')->map(fn ($r) => (float) $r)->all())->toBe([15.0, 6.0, 3.0])
        ->and($v1->total_duration)->toBe(40)->and((float) $v1->interest_rate_default)->toBe(24.0)
        ->and($calculator->problems($v1))->toBe([]);

    // Version 2 as the plan page makes it: a copy with GST added on top and the fee rate of the accepted figures.
    actingAsWithPermissions(['Repayment Plan Index', 'Repayment Plan Create', 'Repayment Plan Update'], 'Super Admin');
    $id = $this->postJson("/api/v1/repayment-plans/{$v1->id}/new-version")->assertCreated()->json('data.id');
    $this->putJson("/api/v1/repayment-plans/{$id}", ['gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18, 'fee_rate_default' => '3.933333'])->assertOk();
    $v2 = RepaymentPlan::with('stages')->find($id);

    foreach ([['30000', '38592.00', '28608.00'], ['30002', '38594.00', '28610.00'], ['40000', '51456.00', '38144.00'], ['50000', '64321.00', '47679.00']] as [$loan, $cost, $net]) {
        $r = $calculator->preview($v2, $loan);
        expect([$r['total_customer_cost'], $r['net_disbursement'], $r['principal_basis']])->toBe([$cost, $net, '30000.00']);
    }
    expect($v1->fresh()->status)->toBe('DRAFT')->and($v1->fresh()->version)->toBe(1);
});

const FF_STAFF = ['Repayment Plan Index', 'Repayment Plan Create', 'Repayment Plan Update', 'Repayment Plan Approve', 'Repayment Plan Activate'];

function ffErrors($response): array
{
    return collect($response->json('errors'))->mapWithKeys(fn ($e) => [$e['field'] => $e['messages']])->all();
}

it('refuses a plan that rounds to the paisa, on the rounding unit, and accepts whole rupees', function () {
    actingAsWithPermissions(FF_STAFF, 'Super Admin');
    $whole = 'A repayment plan rounds to whole rupees only (₹1).';

    $created = $this->postJson('/api/v1/repayment-plans', ffBody(['rounding_unit' => '0.01']));
    expect($created->status())->toBe(422)->and(ffErrors($created))->toBe(['rounding_unit' => [$whole]]);

    $previewed = $this->postJson('/api/v1/repayment-plans/preview', ffBody(['rounding_unit' => '0.01', 'principals' => ['30000']]));
    expect($previewed->status())->toBe(422)->and(ffErrors($previewed))->toHaveKey('rounding_unit')->and(ffErrors($previewed)['rounding_unit'])->toBe([$whole]);

    $this->postJson('/api/v1/repayment-plans', ffBody(['code' => 'W1', 'rounding_unit' => '1']))->assertCreated();
    $this->postJson('/api/v1/repayment-plans', ffBody(['code' => 'W2', 'rounding_unit' => '1.00']))->assertCreated();
    $this->postJson('/api/v1/repayment-plans/preview', ffBody(['rounding_unit' => '1.00', 'principals' => ['30000']]))->assertOk();
});

it('is one reusable plan: the same saved plan prices 30,000 / 30,002 / 40,000 / 50,000 and nothing about it changes', function (string $unit, array $expected) {
    $this->travelTo('2026-12-14 06:00:00');
    actingAsWithPermissions(FF_STAFF, 'Super Admin');
    $id = $this->postJson('/api/v1/repayment-plans', ffBody(['rounding_unit' => $unit, 'min_amount' => 1000, 'max_amount' => 100000, 'fee_rate_default' => '3.933333',
        'gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18, 'effective_from' => '2026-12-01']))->assertCreated()->json('data.id');
    $this->postJson("/api/v1/repayment-plans/{$id}/approve")->assertOk();
    $this->postJson("/api/v1/repayment-plans/{$id}/activate")->assertOk();
    $before = RepaymentPlan::with('stages')->find($id)->toArray();

    foreach ($expected as $loan => [$interest, $repay, $fee, $gst, $net, $cost]) {
        $r = $this->postJson("/api/v1/repayment-plans/{$id}/calculate", ['principal' => $loan])->assertOk()->json('data');
        expect([$r['total_interest'], $r['total_repayment'], $r['fee'], $r['gst'], $r['net_disbursement'], $r['total_customer_cost']])->toBe([$interest, $repay, $fee, $gst, $net, $cost])
            ->and(ffSum($r['rows'], 'principal'))->toBe(number_format($loan, 2, '.', ''))
            ->and(ffSum($r['rows'], 'interest'))->toBe($interest)
            ->and(array_reduce($r['stages'], fn ($c, $s) => bcadd($c, $s['principal'], 2), '0.00'))->toBe(number_format($loan, 2, '.', ''))
            ->and(bcsub($r['rows'][0]['opening'], ffSum($r['rows'], 'principal'), 2))->toBe('0.00')
            ->and(end($r['rows'])['closing'])->toBe('0.00');
    }
    expect(RepaymentPlan::count())->toBe(1)->and(RepaymentPlan::with('stages')->find($id)->toArray())->toBe($before);
})->with([
    'rounding 1' => ['1', [30000 => ['7200.00', '37200.00', '1180.00', '212.00', '28608.00', '38592.00'], 30002 => ['7200.00', '37202.00', '1180.00', '212.00', '28610.00', '38594.00'],
        40000 => ['9600.00', '49600.00', '1573.00', '283.00', '38144.00', '51456.00'], 50000 => ['12000.00', '62000.00', '1967.00', '354.00', '47679.00', '64321.00']]],
]);

it('needs the effective-from date, and the end date not before it', function () {
    actingAsWithPermissions(FF_STAFF, 'Super Admin');

    expect(ffErrors($this->postJson('/api/v1/repayment-plans', ffBody(['effective_from' => null]))))->toBe(['effective_from' => ['Enter the effective from date.']])
        ->and(ffErrors($this->postJson('/api/v1/repayment-plans', ffBody(['effective_from' => '2026-12-10', 'effective_to' => '2026-12-01']))))
        ->toBe(['effective_to' => ['Effective to must be on or after effective from.']]);
    $this->postJson('/api/v1/repayment-plans', ffBody(['effective_from' => '2026-12-10', 'effective_to' => '2026-12-10']))->assertCreated();
});

it('has no amount step: any amount from the smallest to the largest loan, step 1', function () {
    actingAsWithPermissions(FF_STAFF, 'Super Admin');
    $id = $this->postJson('/api/v1/repayment-plans', ffBody(['amount_increment' => 500]))->assertCreated()->json('data.id');

    expect((float) RepaymentPlan::find($id)->amount_increment)->toBe(1.0);
});

it('wants a GST rate only when GST is on, and between 0 and 100', function () {
    actingAsWithPermissions(FF_STAFF, 'Super Admin');

    $this->postJson('/api/v1/repayment-plans', ffBody(['code' => 'G0', 'gst_treatment' => 'DISABLED', 'gst_rate' => null]))->assertCreated();
    expect(ffErrors($this->postJson('/api/v1/repayment-plans', ffBody(['code' => 'G1', 'gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => null]))))->toBe(['gst_rate' => ['Enter the GST rate.']])
        ->and(ffErrors($this->postJson('/api/v1/repayment-plans', ffBody(['code' => 'G2', 'gst_treatment' => 'INCLUDED', 'gst_rate' => 101]))))->toBe(['gst_rate' => ['The GST rate must be between 0 and 100.']]);
    $this->postJson('/api/v1/repayment-plans', ffBody(['code' => 'G3', 'gst_treatment' => 'INCLUDED', 'gst_rate' => 0]))->assertCreated();
});

it('marks each error on its own field with a plain message, never Laravel wording', function () {
    actingAsWithPermissions(FF_STAFF, 'Super Admin');
    $errors = ffErrors($this->postJson('/api/v1/repayment-plans', ffBody(['code' => '', 'name' => '', 'min_amount' => 'abc', 'rounding_unit' => '0.5', 'total_duration' => 0, 'loan_type' => 'x',
        'stages' => [['name' => '', 'duration' => 'x', 'principal_value' => 'abc', 'interest_value' => 'q']]])));

    expect($errors)->toHaveKeys(['code', 'name', 'min_amount', 'rounding_unit', 'total_duration', 'loan_type', 'stages.0.name', 'stages.0.duration', 'stages.0.principal_value', 'stages.0.interest_value'])
        ->and($errors['code'])->toBe(['Enter the plan code.'])->and($errors['min_amount'])->toBe(['Enter a valid minimum loan amount.'])
        ->and($errors['stages.0.name'])->toBe(['Enter the stage name.'])->and($errors['stages.0.principal_value'])->toBe(['Enter a valid Principal Each.']);
    foreach ($errors as $messages) {
        expect(count($messages))->toBe(1)->and(str_contains($messages[0], 'field'))->toBeFalse()->and(str_contains($messages[0], 'must be a'))->toBeFalse();
    }
});

it('records who last changed a plan, and when, with the activity log', function () {
    $user = actingAsWithPermissions(FF_STAFF, 'Super Admin');
    $id = $this->postJson('/api/v1/repayment-plans', ffBody())->assertCreated()->json('data.id');
    expect(RepaymentPlan::find($id)->updated_by)->toBeNull();

    $this->putJson("/api/v1/repayment-plans/{$id}", ['name' => 'Renamed'])->assertOk();
    $plan = RepaymentPlan::find($id);
    expect($plan->updated_by)->toBe($user->id)->and($plan->updated_at)->not->toBeNull()
        ->and(DB::table('activity_logs')->where('action', 'UPDATE')->where('module', 'Repayment plan')->exists())->toBeTrue();

    $this->postJson("/api/v1/repayment-plans/{$id}/approve")->assertOk();
    expect(RepaymentPlan::find($id)->updated_by)->toBe($user->id);
});

it('shows principal and interest in the preview even when the fee is missing, and says what is wrong with the fee', function () {
    actingAsWithPermissions(FF_STAFF, 'Super Admin');
    $body = ffBody(['principals' => ['40000'], 'fee_rate_default' => '']);
    $r = $this->postJson('/api/v1/repayment-plans/preview', $body)->assertOk()->json('data.0');

    expect($r['total_interest'])->toBe('9600.00')->and($r['rows'])->toHaveCount(40)->and($r['fee'])->toBeNull()->and($r['net_disbursement'])->toBeNull()
        ->and($r['fee_error'])->toBe(['message' => 'Enter the fee rate.', 'field' => 'fee_rate_default']);
    $ok = $this->postJson('/api/v1/repayment-plans/preview', ffBody(['principals' => ['40000'], 'fee_rate_default' => '3.933333']))->assertOk()->json('data.0');
    expect($ok['fee_error'])->toBeNull()->and($ok['total_customer_cost'])->toBe('51173.00'); // GST is off in this body
});

/** [interest, repayment, fee, gst, net, total cost] of the accepted figures, Mode A. Mode B only has its interest asserted. */
const FF_ACCEPTED = [
    '1' => [30000 => ['7200.00', '37200.00', '1180.00', '212.00', '28608.00', '38592.00'], 30002 => ['7200.00', '37202.00', '1180.00', '212.00', '28610.00', '38594.00'],
        40000 => ['9600.00', '49600.00', '1573.00', '283.00', '38144.00', '51456.00'], 50000 => ['12000.00', '62000.00', '1967.00', '354.00', '47679.00', '64321.00']],
];

/** Mode B (180 / 220 / 150) total interest: L x 7450 / 30000, to the unit. */
const FF_MODE_B_INTEREST = [
    '1' => [30000 => '7450.00', 30002 => '7450.00', 40000 => '9933.00', 50000 => '12417.00'],
];

it('one saved and activated plan, never edited, reconciles for every amount, rounding unit and interest mode', function (string $unit, string $mode) {
    $this->travelTo('2026-12-14 06:00:00');
    actingAsWithPermissions(FF_STAFF, 'Super Admin');
    $stage = fn (int $w, int $each, int $weekly) => ['name' => "S{$w}", 'duration' => $w, 'principal_value' => $each, 'interest_value' => $weekly];
    $same = $mode === 'SAME';
    $id = $this->postJson('/api/v1/repayment-plans', ffBody(['rounding_unit' => $unit, 'min_amount' => 1000, 'max_amount' => 100000, 'fee_rate_default' => '3.933333',
        'gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18, 'interest_mode' => $mode, 'weekly_interest' => $same ? 180 : null,
        'stages' => $same ? [$stage(25, 800, 180), $stage(10, 700, 180), $stage(5, 600, 180)] : [$stage(25, 800, 180), $stage(10, 700, 220), $stage(5, 600, 150)]]))->assertCreated()->json('data.id');
    $this->postJson("/api/v1/repayment-plans/{$id}/approve")->assertOk();
    $this->postJson("/api/v1/repayment-plans/{$id}/activate")->assertOk();
    $snapshot = fn () => json_encode(DB::table('repayment_plans')->orderBy('id')->get()) . json_encode(DB::table('repayment_plan_stages')->orderBy('id')->get());
    $original = $snapshot();

    foreach ([30000, 30002, 40000, 50000] as $loan) {
        $r = $this->postJson("/api/v1/repayment-plans/{$id}/calculate", ['principal' => $loan])->assertOk()->json('data');
        $principal = number_format($loan, 2, '.', '');
        $totalInterest = $r['total_interest'];
        $stagesPrincipal = array_reduce($r['stages'], fn ($c, $s) => bcadd($c, $s['principal'], 2), '0.00');
        $stagesInterest = array_reduce($r['stages'], fn ($c, $s) => bcadd($c, $s['interest'], 2), '0.00');

        // principal, interest, stage and weekly totals all reconcile, and repayment = principal + interest
        expect(ffSum($r['rows'], 'principal'))->toBe($principal)
            ->and($stagesPrincipal)->toBe($principal)
            ->and(ffSum($r['rows'], 'interest'))->toBe($totalInterest)
            ->and($stagesInterest)->toBe($totalInterest)
            ->and(ffSum($r['rows'], 'total'))->toBe($r['total_repayment'])
            ->and(bcadd($principal, $totalInterest, 2))->toBe($r['total_repayment'])
            ->and($r['rows'][0]['opening'])->toBe($principal)->and(end($r['rows'])['closing'])->toBe('0.00')
            ->and(bcadd(bcadd($r['total_repayment'], $r['fee'], 2), $r['gst'], 2))->toBe($r['total_customer_cost'])
            ->and(bcsub($principal, bcadd($r['fee'], $r['gst'], 2), 2))->toBe($r['net_disbursement']);
        foreach ($r['stages'] as $i => $s) {
            $rows = array_values(array_filter($r['rows'], fn ($row) => $row['stage_no'] === $i + 1));
            expect(ffSum($rows, 'principal'))->toBe($s['principal'])->and(ffSum($rows, 'interest'))->toBe($s['interest'])->and(count($rows))->toBe($s['weeks']);
        }
        if ($same && isset(FF_ACCEPTED[$unit][$loan])) {
            expect([$totalInterest, $r['total_repayment'], $r['fee'], $r['gst'], $r['net_disbursement'], $r['total_customer_cost']])->toBe(FF_ACCEPTED[$unit][$loan]);
        }
        if (! $same) {
            expect($totalInterest)->toBe(FF_MODE_B_INTEREST[$unit][$loan]);
        }
        // the plan itself is exactly as it was saved, after every calculation
        expect($snapshot())->toBe($original);
    }
    expect(RepaymentPlan::count())->toBe(1);
})->with([['1', 'SAME'], ['1', 'PER_STAGE']]);

/** Lowest and highest of a stage's weekly column, read from the schedule rows. */
function ffRange(array $r, int $stage, callable $pick): array
{
    $v = array_map($pick, array_values(array_filter($r['rows'], fn ($row) => $row['stage_no'] === $stage)));

    return [min($v), max($v)];
}

it('gives each stage the lowest and highest week of its schedule, so the stage summary can show a range', function () {
    $stages = [[25, 800, 180], [10, 700, 120], [5, 600, 80]];
    $r = ffWork('50000', $stages, ['gst_treatment' => 'DISABLED', 'gst_rate' => null, 'fee_rate_default' => '3.93333'], 'PER_STAGE', null);

    expect([$r['total_interest_rate'], $r['total_interest'], $r['total_repayment'], $r['fee'], $r['net_disbursement'], $r['total_customer_cost']])
        ->toBe(['20.333333', '10167.00', '60167.00', '1967.00', '48033.00', '62134.00'])
        ->and(array_column($r['stages'], 'interest'))->toBe(['7500.00', '2000.00', '667.00']);

    $want = [
        ['1333.00', '1334.00', '300.00', '300.00', '1633.00', '1634.00'],
        ['1166.00', '1167.00', '200.00', '200.00', '1366.00', '1367.00'],
        ['1000.00', '1000.00', '133.00', '134.00', '1133.00', '1134.00'],
    ];
    foreach ($r['stages'] as $i => $s) {
        expect([$s['principal_min'], $s['principal_max'], $s['interest_min'], $s['interest_max'], $s['instalment_min'], $s['instalment_max']])->toBe($want[$i]);
        // and they are exactly what the schedule rows hold, week by week
        expect([$s['principal_min'], $s['principal_max']])->toEqual(ffRange($r, $i + 1, fn ($row) => $row['principal']));
        expect([$s['interest_min'], $s['interest_max']])->toEqual(ffRange($r, $i + 1, fn ($row) => $row['interest']));
        expect([$s['instalment_min'], $s['instalment_max']])->toEqual(ffRange($r, $i + 1, fn ($row) => $row['total']));
    }
    $count = fn (int $stage, string $key, string $value) => count(array_filter($r['rows'], fn ($row) => $row['stage_no'] === $stage && $row[$key] === $value));
    expect([$count(1, 'principal', '1334.00'), $count(1, 'principal', '1333.00'), $count(2, 'principal', '1167.00'), $count(2, 'principal', '1166.00'), $count(3, 'interest', '134.00'), $count(3, 'interest', '133.00')])
        ->toBe([8, 17, 7, 3, 2, 3]);
});

it('gives one value, min equal to max, for a stage whose weeks are all the same (CDP 30,000)', function () {
    $r = ffWork('30000');
    expect(array_map(fn ($s) => [$s['instalment_min'], $s['instalment_max']], $r['stages']))
        ->toBe([['980.00', '980.00'], ['880.00', '880.00'], ['780.00', '780.00']]);
});

it('keeps the range fields right at 0.01 rounding and in the same-interest mode', function () {
    foreach (['1', '0.01'] as $unit) {
        foreach ([[FF_CDP, 'SAME', '180'], [FF_MODE_B, 'PER_STAGE', null]] as [$st, $mode, $shared]) {
            $r = ffWork('50000', $st, ['rounding_unit' => $unit], $mode, $shared);
            foreach ($r['stages'] as $i => $s) {
                expect([$s['principal_min'], $s['principal_max']])->toEqual(ffRange($r, $i + 1, fn ($row) => $row['principal']));
                expect([$s['interest_min'], $s['interest_max']])->toEqual(ffRange($r, $i + 1, fn ($row) => $row['interest']));
                expect([$s['instalment_min'], $s['instalment_max']])->toEqual(ffRange($r, $i + 1, fn ($row) => $row['total']));
            }
        }
    }
});

it('gives each stage the unrounded weekly principal, interest and instalment to six places, read-only', function () {
    $r = ffWork('50000', [[25, 800, 180], [10, 700, 120], [5, 600, 80]], ['gst_treatment' => 'DISABLED', 'gst_rate' => null, 'fee_rate_default' => '3.93333'], 'PER_STAGE', null);

    expect(array_map(fn ($s) => [$s['principal_exact'], $s['interest_exact'], $s['instalment_exact']], $r['stages']))->toBe([
        ['1333.333333', '300.000000', '1633.333333'],
        ['1166.666667', '200.000000', '1366.666667'],
        ['1000.000000', '133.333333', '1133.333333'],
    ]);
    // the stage total over its weeks gives the exact stage amount back, and the rounded weeks bracket the exact figure
    foreach ($r['stages'] as $s) {
        expect((float) $s['principal_exact'])->toBeGreaterThanOrEqual((float) $s['principal_min'] - 0.000001)->toBeLessThanOrEqual((float) $s['principal_max'] + 0.000001)
            ->and((float) $s['interest_exact'])->toBeGreaterThanOrEqual((float) $s['interest_min'] - 0.000001)->toBeLessThanOrEqual((float) $s['interest_max'] + 0.000001);
    }
    // nothing else changes: the rounded figures are the accepted ones
    expect([$r['total_interest'], $r['total_repayment'], $r['fee'], $r['net_disbursement']])->toBe(['10167.00', '60167.00', '1967.00', '48033.00']);
});

it('has an exact weekly figure equal to the rounded one when every week is whole (CDP 30,000)', function () {
    $r = ffWork('30000');
    expect(array_map(fn ($s) => $s['instalment_exact'], $r['stages']))->toBe(['980.000000', '880.000000', '780.000000']);
});

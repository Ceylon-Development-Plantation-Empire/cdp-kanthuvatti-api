<?php

use App\Models\ActivityLog;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\RepaymentPlan;
use Database\Seeders\ApprovalLevelSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\CdpRepaymentPlanSeeder;

const PLAN_PERMISSIONS = ['Repayment Plan Index', 'Repayment Plan Create', 'Repayment Plan Update', 'Repayment Plan Delete',
    'Repayment Plan Toggle Status', 'Repayment Plan Approve', 'Repayment Plan Activate'];

function planPayload(array $over = []): array
{
    $stage = fn (int $duration, int $rate, int $principal) => ['name' => "Stage {$duration}", 'duration' => $duration, 'principal_value' => $principal, 'interest_value' => 180];

    return $over + [
        'code' => 'P1', 'name' => 'Plan one', 'effective_from' => '2026-12-01', 'loan_type' => 'both', 'frequency' => 'weekly', 'total_duration' => 40,
        'interest_mode' => 'SAME', 'weekly_interest' => 180, 'min_amount' => 1000, 'max_amount' => 100000, 'fee_rate_default' => '3.933333',
        'gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18, 'stages' => [$stage(25, 15, 800), $stage(10, 6, 700), $stage(5, 3, 600)],
    ];
}

function planManager(array $more = []): App\Models\User
{
    return actingAsWithPermissions([...PLAN_PERMISSIONS, 'Loan Create', ...$more], 'Super Admin');
}

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00'); // a Monday
});

it('takes a plan from draft to active, recording who did what', function () {
    $user = planManager();
    $id = $this->postJson('/api/v1/repayment-plans', planPayload())->assertCreated()
        ->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.is_active', false)->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.stages.1.from_period', 26)->assertJsonPath('data.stages.1.to_period', 35)->json('data.id');

    $this->getJson('/api/v1/repayment-plans/list')->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/repayment-plans/{$id}/activate")->assertStatus(422); // not approved yet
    $this->postJson("/api/v1/repayment-plans/{$id}/calculate", ['principal' => 30000])->assertStatus(422);

    $this->postJson("/api/v1/repayment-plans/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.approved_by', $user->id);
    $this->getJson('/api/v1/repayment-plans/list')->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/repayment-plans/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'ACTIVE')
        ->assertJsonPath('data.is_active', true)->assertJsonPath('data.activated_by', $user->id)->assertJsonPath('data.created_by', $user->id);

    $this->getJson('/api/v1/repayment-plans/list')->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/repayment-plans/{$id}/calculate", ['principal' => 30000])->assertOk()->assertJsonPath('data.total_customer_cost', '38592.00');
    expect(ActivityLog::where('module', 'Repayment plan')->orderBy('id')->pluck('action')->all())->toBe(['CREATE', 'APPROVE', 'ACTIVATE'])
        ->and(ActivityLog::where('action', 'APPROVE')->first()->payload)->toEqual(['before' => ['status' => 'DRAFT'], 'after' => ['status' => 'APPROVED']]);
});

it('never edits a version once approved, and copies it to change the price', function () {
    planManager();
    $this->seed(CdpRepaymentPlanSeeder::class);
    $v1 = RepaymentPlan::with('stages')->first();

    $this->putJson("/api/v1/repayment-plans/{$v1->id}", ['name' => 'Mine'])->assertStatus(422);
    $this->deleteJson("/api/v1/repayment-plans/{$v1->id}")->assertStatus(422);
    expect(fn () => $v1->update(['fee_rate_default' => 2]))->toThrow(App\Exceptions\RuleException::class)
        ->and(fn () => $v1->stages->first()->update(['principal_value' => 1]))->toThrow(App\Exceptions\RuleException::class)
        ->and(fn () => $v1->stages->first()->delete())->toThrow(App\Exceptions\RuleException::class)
        ->and(fn () => $v1->refresh()->forceFill(['status' => 'DRAFT'])->save())->toThrow(App\Exceptions\RuleException::class);

    $id = $this->postJson("/api/v1/repayment-plans/{$v1->id}/new-version")->assertCreated()
        ->assertJsonPath('data.version', 2)->assertJsonPath('data.status', 'DRAFT')->assertJsonCount(3, 'data.stages')->json('data.id');
    $this->putJson("/api/v1/repayment-plans/{$id}", ['gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18])->assertOk();
    $this->putJson("/api/v1/repayment-plans/{$id}", ['code' => 'OTHER'])->assertStatus(422);

    $this->getJson('/api/v1/repayment-plans')->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.version', 2)
        ->assertJsonPath('data.data.0.history.0.version', 1);
    $this->getJson('/api/v1/repayment-plans/list')->assertJsonCount(1, 'data')->assertJsonPath('data.0.version', 1);

    $this->postJson("/api/v1/repayment-plans/{$id}/approve")->assertOk();
    $this->postJson("/api/v1/repayment-plans/{$id}/activate")->assertOk();
    expect($v1->refresh()->status)->toBe('ARCHIVED')->and($v1->is_active)->toBeFalse()
        ->and((float) $v1->fee_rate_default)->toBe(3.9333)
        ->and(RepaymentPlan::where('status', 'ACTIVE')->count())->toBe(1);
});

it('lets only one version of a code be active, and is_active follows status in the database', function () {
    planManager();
    $this->seed(CdpRepaymentPlanSeeder::class);
    $id = $this->postJson('/api/v1/repayment-plans/'.RepaymentPlan::value('id').'/new-version')->json('data.id');

    expect(fn () => DB::table('repayment_plans')->where('id', $id)->update(['status' => 'ACTIVE']))->toThrow(Illuminate\Database\QueryException::class)
        ->and(fn () => DB::table('repayment_plans')->where('id', $id)->update(['is_active' => 1]))->toThrow(Illuminate\Database\QueryException::class);
    $flags = fn () => DB::table('repayment_plans')->orderBy('version')->pluck('is_active', 'status')->all();
    expect($flags())->toBe(['ACTIVE' => 1, 'DRAFT' => 0]);
    $this->postJson('/api/v1/repayment-plans', planPayload(['is_active' => true]))->assertStatus(422);
    $this->postJson('/api/v1/repayment-plans', planPayload(['status' => 'ACTIVE']))->assertStatus(422);
    $this->postJson('/api/v1/repayment-plans/'.RepaymentPlan::value('id').'/archive')->assertOk()->assertJsonPath('data.is_active', false);
    expect($flags())->toBe(['ARCHIVED' => 0, 'DRAFT' => 0]);
});

it('asks for the permission and the Super Admin role to approve and to activate', function () {
    planManager();
    $id = $this->postJson('/api/v1/repayment-plans', planPayload())->json('data.id');
    $approve = "/api/v1/repayment-plans/{$id}/approve";
    $activate = "/api/v1/repayment-plans/{$id}/activate";

    actingAsWithPermissions(PLAN_PERMISSIONS, 'Clerk');
    $this->postJson($approve)->assertForbidden()->assertJsonPath('message', 'Only Super Admin can approve repayment plans');
    $this->postJson($activate)->assertForbidden();
    $this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'P2']))->assertForbidden();
    $this->postJson("/api/v1/repayment-plans/{$id}/new-version")->assertForbidden();

    $admin = actingAsWithPermissions(['Repayment Plan Index'], 'Super Admin');
    $admin->roles->first()->syncPermissions(['Repayment Plan Index']);
    signIn($admin);
    $this->postJson($approve)->assertForbidden();
    $this->postJson($activate)->assertForbidden();
    expect(RepaymentPlan::find($id)->status)->toBe('DRAFT');
});

it('previews a plan that is not saved yet, and says why stages do not add up', function () {
    planManager();

    $data = $this->postJson('/api/v1/repayment-plans/preview', planPayload(['principals' => ['30000', '40000']]))->assertOk()->json('data');
    expect(array_column($data[0]['stages'], 'instalment'))->toBe(['980.00', '880.00', '780.00'])
        ->and($data[1]['stages'][0]['principal_split'])->toBe([['amount' => '1067.00', 'count' => 17], ['amount' => '1066.00', 'count' => 8]])
        ->and($data[1]['total_customer_cost'])->toBe('51456.00')
        ->and(RepaymentPlan::count())->toBe(0);

    $stages = planPayload()['stages'];
    $stages[2]['duration'] = 6;
    $this->postJson('/api/v1/repayment-plans', planPayload(['stages' => $stages]))->assertStatus(422)->assertJsonPath('errors.0.field', 'stages');
});

it('keeps the GST apart on the loan and the fee payment, and takes it once at payout', function () {
    $this->place = makePlace();
    $this->seed(ApprovalLevelSeeder::class);
    actingAsWithPermissions([...LOAN_ALL, ...PLAN_PERMISSIONS], 'Super Admin');
    $plan = $this->postJson('/api/v1/repayment-plans', planPayload())->json('data.id');
    $this->postJson("/api/v1/repayment-plans/{$plan}/approve");
    $this->postJson("/api/v1/repayment-plans/{$plan}/activate")->assertOk();
    $this->plan = RepaymentPlan::find($plan);
    $this->member = activeMember($this->place);
    $id = newLoan();
    approveLoan($id);
    act($id, 'disburse', ['payout_mode' => 'cash'])->assertOk();

    expect(Loan::find($id)->only('base_fee', 'gst_amount', 'total_fee', 'net_disbursement', 'total_customer_cost', 'gst_treatment'))
        ->toBe(['base_fee' => '1180.00', 'gst_amount' => '212.00', 'total_fee' => '1392.00', 'net_disbursement' => '28608.00', 'total_customer_cost' => '38592.00', 'gst_treatment' => 'ADDED_ON_TOP'])
        ->and(LoanPayment::where('loan_id', $id)->get(['payment_type', 'amount', 'gst_amount'])->toArray())
        ->toBe([['payment_type' => 'fee', 'amount' => '1392.00', 'gst_amount' => '212.00']]);
    $rows = $this->getJson("/api/v1/loans/{$id}/schedule")->json('data.rows');
    expect($rows[0])->toMatchArray(['opening' => '30000.00', 'principal_due' => '800.00', 'closing' => '29200.00', 'fee_due' => '0.00'])
        ->and($rows[39]['closing_principal'])->toBe('0.00');
});

/** A loan entered before the totals were columns, like L-MDU-26-000007 on the running install. */
it('pays out a loan agreed before the migration on the terms it was agreed on', function () {
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $this->plan = RepaymentPlan::first();
    planManager(array_values(array_diff(LOAN_ALL, PLAN_PERMISSIONS)));
    $this->member = activeMember($this->place);
    $id = newLoan();
    approveLoan($id);

    // As the old code left it: no new keys in the snapshot and nothing in the new columns.
    $old = json_decode(DB::table('loans')->where('id', $id)->value('terms_snapshot'), true);
    $old = array_intersect_key($old, array_flip(['fee', 'plan', 'rows', 'stages', 'fee_rate', 'principal', 'fee_collect', 'interest_rate', 'total_interest', 'total_repayment', 'net_disbursement']));
    DB::table('loans')->where('id', $id)->update(['terms_snapshot' => json_encode($old), 'scaling_factor' => null, 'rounding_unit' => null, 'fee_type' => null,
        'base_fee' => null, 'gst_treatment' => null, 'gst_rate' => null, 'gst_amount' => null, 'total_fee' => null, 'net_disbursement' => null,
        'total_interest' => null, 'total_repayment' => null, 'total_customer_cost' => null]);
    // A newer, dearer version becomes active in the meantime.
    $v2 = $this->postJson("/api/v1/repayment-plans/{$this->plan->id}/new-version")->json('data.id');
    $this->putJson("/api/v1/repayment-plans/{$v2}", ['gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18])->assertOk();
    $this->postJson("/api/v1/repayment-plans/{$v2}/approve")->assertOk();
    $this->postJson("/api/v1/repayment-plans/{$v2}/activate")->assertOk();

    act($id, 'disburse', ['payout_mode' => 'cash'])->assertOk();

    $loan = Loan::find($id);
    expect($loan->repayment_plan_id)->toBe($this->plan->id)
        ->and($loan->plan_version)->toBe(1)
        ->and($loan->only('principal', 'base_fee', 'gst_amount', 'net_disbursement', 'total_interest', 'total_repayment', 'total_customer_cost'))
        ->toBe(['principal' => '30000.00', 'base_fee' => '1180.00', 'gst_amount' => '0.00', 'net_disbursement' => '28820.00',
            'total_interest' => '7200.00', 'total_repayment' => '37200.00', 'total_customer_cost' => '38380.00'])
        ->and(json_decode(DB::table('loans')->where('id', $id)->value('terms_snapshot'), true))->toBe($old)
        ->and($loan->installments()->count())->toBe(40);
});

it('refuses every pricing override on a loan', function () {
    $this->place = makePlace();
    $this->seed(CdpRepaymentPlanSeeder::class);
    $this->plan = RepaymentPlan::first();
    planManager(['Loan Rate Above Max']);
    $this->member = activeMember($this->place);

    foreach (['interest_rate' => '30', 'fee_rate' => '2', 'rate_reason' => 'Agreed'] as $field => $value) {
        $this->postJson('/api/v1/loans', loanPayload([$field => $value]))->assertStatus(422)->assertJsonPath('errors.0.field', $field);
        $this->postJson("/api/v1/repayment-plans/{$this->plan->id}/calculate", ['principal' => 30000, $field => $value])->assertStatus(422);
    }
    expect(Loan::count())->toBe(0);
});

it('takes the document fee and GST exactly once: not in an instalment, not on a retry, a double click or a hold and reopen', function () {
    $this->place = makePlace();
    $this->seed(ApprovalLevelSeeder::class);
    actingAsWithPermissions([...LOAN_ALL, ...PLAN_PERMISSIONS], 'Super Admin');
    $plan = $this->postJson('/api/v1/repayment-plans', planPayload())->json('data.id');
    $this->postJson("/api/v1/repayment-plans/{$plan}/approve");
    $this->postJson("/api/v1/repayment-plans/{$plan}/activate")->assertOk();
    $this->plan = RepaymentPlan::find($plan);
    $this->member = activeMember($this->place);
    $id = newLoan();
    approveLoan($id);
    act($id, 'hold', ['reason' => 'Check'])->assertOk();
    act($id, 'reopen-request', ['reason' => 'Checked'])->assertOk();
    act($id, 'reopen-accept', ['reason' => 'Agreed'])->assertOk();
    expect(LoanPayment::where('loan_id', $id)->count())->toBe(0); // nothing taken before the payout

    act($id, 'disburse', ['payout_mode' => 'cash'])->assertOk();
    act($id, 'disburse', ['payout_mode' => 'cash'])->assertStatus(422); // a double click or a retry
    act($id, 'disburse', ['payout_mode' => 'cash'])->assertStatus(422);

    $fees = LoanPayment::where('loan_id', $id)->where('payment_type', 'fee');
    expect($fees->count())->toBe(1)->and($fees->first()->amount)->toBe('1392.00')
        ->and(LoanPayment::where('loan_id', $id)->count())->toBe(1)
        ->and(App\Models\LoanInstallment::where('loan_id', $id)->sum('fee_due'))->toBe('0.00')
        ->and(App\Models\LoanInstallment::where('loan_id', $id)->count())->toBe(40);
    $rows = $this->getJson("/api/v1/loans/{$id}/schedule")->json('data.rows');
    expect(array_sum(array_map(fn ($r) => (float) $r['principal_due'] + (float) $r['interest_due'], $rows)))->toBe(37200.0);
});

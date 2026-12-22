<?php

use App\Exceptions\RuleException;
use App\Models\DocumentType;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\RepaymentPlan;
use App\Models\RepaymentPlanDocumentType;
use Brick\Math\BigDecimal;
use Database\Seeders\ApprovalLevelSeeder;
use Database\Seeders\DocumentTemplateSeeder;
use Database\Seeders\MemberDocumentTypeSeeder;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CdpRepaymentPlanSeeder;

const P2_ALL = [
    'Loan Index', 'Loan Create', 'Loan Submit', 'Loan Review', 'Loan Approve Level 1', 'Loan Approve Level 2', 'Loan Disburse',
    'Collection Index', 'Collection Direct Payment', 'Document Print', 'Document Index', 'Document Download',
    'Repayment Plan Index', 'Repayment Plan Create', 'Repayment Plan Update', 'Repayment Plan Toggle Status', 'Repayment Plan Approve', 'Repayment Plan Activate',
];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00'); // a Monday
    Storage::fake('private');
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class, DocumentTemplateSeeder::class, MemberDocumentTypeSeeder::class]);
    $this->plan = RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->user = actingAsWithPermissions(P2_ALL, 'Super Admin');
});

/** A new draft copy of the version given, turned into CDP's version 2 (GST added on top). */
function p2Version2(RepaymentPlan $from): int
{
    $id = test()->postJson("/api/v1/repayment-plans/{$from->id}/new-version")->assertCreated()->json('data.id');
    test()->putJson("/api/v1/repayment-plans/{$id}", ['gst_treatment' => 'ADDED_ON_TOP', 'gst_rate' => 18, 'fee_rate_default' => '3.933333'])->assertOk();

    return $id;
}

function p2Activate(int $id): void
{
    test()->postJson("/api/v1/repayment-plans/{$id}/approve")->assertOk();
    test()->postJson("/api/v1/repayment-plans/{$id}/activate")->assertOk();
}

function p2Approved(int $n): int
{
    test()->member = activeMember(test()->place, $n);
    $id = newLoan();
    approveLoan($id);

    return $id;
}

it('keeps servicing version 1 loans after version 1 is archived, and lends nothing new on it', function () {
    $six = [];
    foreach (range(1, 6) as $n) {
        $six[] = $id = p2Approved($n);
        act($id, 'disburse', ['payout_mode' => 'cash'])->assertOk();
    }
    $waiting = p2Approved(7); // stands for L-MDU-26-000007: approved, not yet paid out
    $snapshots = fn () => Loan::orderBy('id')->get()->map(fn (Loan $l) => [$l->repayment_plan_id, $l->plan_version, $l->getRawOriginal('terms_snapshot')])->all();
    $before = $snapshots();
    $schedules = fn () => App\Models\LoanInstallment::whereIn('loan_id', $six)->orderBy('id')->get()->map->only('loan_id', 'due_date', 'principal_due', 'interest_due')->all();
    $scheduleBefore = $schedules();

    // 1 and 2
    p2Activate(p2Version2($this->plan));
    expect($this->plan->refresh()->status)->toBe('ARCHIVED');

    // 3 and 4
    act($waiting, 'disburse', ['payout_mode' => 'cash'])->assertOk();
    expect(Loan::find($waiting)->only('plan_version', 'principal', 'net_disbursement', 'gst_amount', 'total_interest', 'total_repayment', 'total_customer_cost'))
        ->toBe(['plan_version' => 1, 'principal' => '30000.00', 'net_disbursement' => '28820.00', 'gst_amount' => '0.00',
            'total_interest' => '7200.00', 'total_repayment' => '37200.00', 'total_customer_cost' => '38380.00']);

    // 5, 6 and 7
    $this->travelTo('2026-12-23 06:00:00');
    signIn($this->user);
    $loan = $six[0];
    $this->postJson("/api/v1/loans/{$loan}/payments", ['amount' => '980'])->assertCreated();
    $payments = Loan::find($loan)->payments()->where('payment_type', '!=', 'fee')->get();
    expect($payments->pluck('amount')->all())->toBe(['980.00']);
    $schedule = $this->getJson("/api/v1/loans/{$loan}/schedule")->assertOk()->json('data');
    expect($schedule['rows'])->toHaveCount(40)
        ->and($schedule['rows'][0]['instalment'])->toBe('980.00')
        ->and($schedule['rows'][0]['opening'])->toBe('30000.00')
        ->and($schedule['rows'][39]['closing'])->toBe('0.00')
        ->and(Loan::find($loan)->installments()->first()->only('principal_paid', 'interest_paid'))->toEqual(['principal_paid' => '800.00', 'interest_paid' => '180.00'])
        // 37,200 to repay, 980 paid.
        ->and($schedule['summary']['paid']['principal'])->toBe('800.00')
        ->and($schedule['summary']['outstanding'])->toMatchArray(['principal' => '29200.00', 'interest' => '7020.00'])
        ->and($schedule['summary']['next_due_amount'])->toBe('980.00');
    expect($schedules())->toEqual($scheduleBefore);

    // 8 and 9: the passbook, the schedule and the application form of an archived-plan loan still print
    foreach (['member_passbook', 'repayment_schedule', 'loan_application'] as $code) {
        $document = $this->postJson("/api/v1/loans/{$loan}/forms", ['code' => $code])->assertCreated()->json('data.id');
        expect($this->get("/api/v1/documents/{$document}/download")->assertOk()->streamedContent())->toStartWith('%PDF');
    }
    expect(GeneratedDocument::where('loan_id', $loan)->count())->toBeGreaterThanOrEqual(3);

    // Nothing moved to version 2, and version 1 takes no new loan.
    expect($snapshots())->toBe($before);
    $this->member = activeMember($this->place, 8);
    $this->postJson('/api/v1/loans', loanPayload(['loan_date' => '2026-12-23']))->assertStatus(422)->assertJsonPath('errors.0.field', 'repayment_plan_id');
    $this->postJson("/api/v1/repayment-plans/{$this->plan->id}/calculate", ['principal' => 30000])->assertStatus(422);
    expect(array_column($this->getJson('/api/v1/repayment-plans/list')->json('data'), 'version'))->toBe([2]);
});

it('changes document rules only on a draft version', function (string $status) {
    $type = DocumentType::where('slug', 'income_proof')->first();
    $type->update(['applies_to' => 'both']);
    $rules = fn (string $requirement) => ['documents' => [['document_type_id' => $type->id, 'requirement' => $requirement]]];
    $draft = p2Version2($this->plan);
    $url = "/api/v1/repayment-plans/{$draft}/document-types";
    $this->putJson($url, $rules('required'))->assertOk();
    if ($status !== 'DRAFT') {
        $this->postJson("/api/v1/repayment-plans/{$draft}/approve")->assertOk();
    }
    if (in_array($status, ['ACTIVE', 'ARCHIVED'], true)) {
        $this->postJson("/api/v1/repayment-plans/{$draft}/activate")->assertOk();
    }
    if ($status === 'ARCHIVED') {
        $this->postJson("/api/v1/repayment-plans/{$draft}/archive")->assertOk();
    }
    $stored = fn () => RepaymentPlanDocumentType::where('repayment_plan_id', $draft)->pluck('requirement')->all();
    expect(RepaymentPlan::find($draft)->status)->toBe($status);

    if ($status === 'DRAFT') {
        $this->putJson($url, $rules('optional'))->assertOk();
        expect($stored())->toBe(['optional']);

        return;
    }
    $message = 'Loan documents can be changed only on a draft version. Make a new version.';
    $this->putJson($url, $rules('optional'))->assertStatus(422)->assertJsonPath('errors.0.field', 'documents')->assertJsonPath('errors.0.messages.0', $message);
    $this->putJson($url, ['documents' => []])->assertStatus(422);
    $rule = RepaymentPlanDocumentType::where('repayment_plan_id', $draft)->first();
    expect(fn () => $rule->delete())->toThrow(RuleException::class)
        ->and(fn () => $rule->update(['requirement' => 'optional']))->toThrow(RuleException::class)
        ->and($stored())->toBe(['required']);
})->with(['DRAFT', 'APPROVED', 'ACTIVE', 'ARCHIVED']);

it('never brings an archived version back', function () {
    $id = $this->plan->id;
    $this->postJson("/api/v1/repayment-plans/{$id}/archive")->assertOk()->assertJsonPath('data.status', 'ARCHIVED');

    $this->patchJson("/api/v1/repayment-plans/{$id}/toggle-status")->assertNotFound(); // the route is gone
    $this->postJson("/api/v1/repayment-plans/{$id}/toggle-status")->assertNotFound();
    $this->postJson("/api/v1/repayment-plans/{$id}/activate")->assertStatus(422);
    $this->postJson("/api/v1/repayment-plans/{$id}/approve")->assertStatus(422);
    $this->postJson("/api/v1/repayment-plans/{$id}/archive")->assertStatus(422);
    $this->putJson("/api/v1/repayment-plans/{$id}", ['status' => 'ACTIVE'])->assertStatus(422);
    $this->putJson("/api/v1/repayment-plans/{$id}", ['is_active' => true])->assertStatus(422);
    $this->patchJson("/api/v1/repayment-plans/{$id}", ['status' => 'ACTIVE'])->assertStatus(422);
    foreach (['DRAFT', 'APPROVED', 'ACTIVE'] as $status) {
        expect(fn () => $this->plan->refresh()->forceFill(['status' => $status])->save())->toThrow(RuleException::class);
    }
    expect($this->plan->refresh()->status)->toBe('ARCHIVED')->and($this->plan->is_active)->toBeFalse();
});

it('archives the active version and logs both when a newer one is activated', function () {
    p2Activate($v2 = p2Version2($this->plan));

    expect($this->plan->refresh()->status)->toBe('ARCHIVED')->and(RepaymentPlan::find($v2)->status)->toBe('ACTIVE')
        ->and(App\Models\ActivityLog::where('module', 'Repayment plan')->whereIn('action', ['ARCHIVE', 'ACTIVATE'])->orderBy('id')->pluck('action')->all())
        ->toBe(['ARCHIVE', 'ACTIVATE']);
});

it('stores a fee rate with six decimals on the loan', function () {
    p2Activate($v2 = p2Version2($this->plan));
    $this->plan = RepaymentPlan::find($v2);
    $this->member = activeMember($this->place, 1);
    $loan = Loan::find(newLoan());

    expect($loan->getRawOriginal('fee_rate'))->toBe('3.933333')
        ->and($loan->terms_snapshot['fee_rate'])->toBe('3.933333');
});

it('previews a plan whose reference principal is not 30,000', function () {
    $stage = fn (int $duration, int $rate, int $principal) => ['name' => "Stage {$duration}", 'duration' => $duration, 'principal_value' => $principal, 'interest_value' => 300];
    $data = $this->postJson('/api/v1/repayment-plans/preview', planPayload(['interest_mode' => 'PER_STAGE', 'principals' => ['50000', '25000'],
        'stages' => [$stage(25, 15, 1400), $stage(10, 6, 1000), $stage(5, 3, 1000)]]))->assertOk()->json('data');

    expect($data[0]['reference_principal'])->toBe('50000.00')->and($data[0]['scaling_factor'])->toBe('1.00000000')
        ->and($data[1]['scaling_factor'])->toBe('0.50000000')->and($data[1]['stages'][0]['principal'])->toBe('17500.00');
});

it('takes a stage 3 weekly principal of 500 as a different pattern: B becomes 29,500', function () {
    $stages = planPayload()['stages'];
    $stages[2]['principal_value'] = 500;

    $id = $this->postJson('/api/v1/repayment-plans', planPayload(['stages' => $stages]))->assertCreated()->assertJsonPath('data.reference_amount', '29500.00')->json('data.id');

    expect(RepaymentPlan::find($id)->reference_amount)->toBe('29500.00');
});

it('takes the fee limits from the company settings, not from the plan', function () {
    $message = fn ($response, string $field) => collect($response->json('errors'))->firstWhere('field', $field)['messages'] ?? null;

    $this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'A', 'fee_rate_default' => 3.9]))->assertCreated();
    expect($message($this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'B', 'fee_rate_default' => 6])), 'fee_rate_default'))->toBe(['Fee rate must be between 1% and 4%.']);
    // Limits typed on the plan are not read: the plan keeps what the settings were when it was saved.
    $id = $this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'C', 'fee_rate_min' => 0, 'fee_rate_max' => 50]))->assertCreated()->json('data.id');
    expect((float) RepaymentPlan::find($id)->fee_rate_max)->toBe(4.0);

    $fixed = ['fee_type' => 'fixed', 'fee_amount' => 1180];
    $this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'D'] + $fixed))->assertCreated();
    expect($message($this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'E', 'fee_amount' => 3000] + $fixed)), 'fee_amount'))->toBe(['Fee amount must be between Rs 500 and Rs 2,000.']);

    // The limits are settings (Super Admin): changing them changes what a plan may hold.
    actingAsWithPermissions(['Setting Index', 'Setting Update', ...PLAN_PERMISSIONS], 'Super Admin');
    $this->putJson('/api/v1/settings/loan.fee_rate_ceiling', ['value' => 12])->assertOk();
    $this->putJson('/api/v1/settings/loan.fee_amount_ceiling', ['value' => 5000])->assertOk();
    $this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'F', 'fee_rate_default' => 9]))->assertCreated();
    $this->postJson('/api/v1/repayment-plans', planPayload(['code' => 'G', 'fee_amount' => 3000] + $fixed))->assertCreated();
    $this->putJson('/api/v1/settings/loan.fee_rate_ceiling', ['value' => 101])->assertStatus(422);
});

it('shows one plain message for an empty fee, in English and Tamil', function () {
    $message = fn ($response, string $field) => collect($response->json('errors'))->firstWhere('field', $field)['messages'] ?? null;

    expect($message($this->postJson('/api/v1/repayment-plans', planPayload(['fee_rate_default' => ''])), 'fee_rate_default'))->toBe(['Enter the fee rate.'])
        ->and($message($this->postJson('/api/v1/repayment-plans', planPayload(['fee_type' => 'fixed', 'fee_amount' => ''])), 'fee_amount'))->toBe(['Enter the fee amount.'])
        ->and($message($this->withHeader('Accept-Language', 'ta')->postJson('/api/v1/repayment-plans', planPayload(['fee_rate_default' => ''])), 'fee_rate_default'))->toBe(['கட்டண விகிதத்தை உள்ளிடவும்.']);
});

it('returns the total customer cost of 38,592 from the API of a version 2 loan', function () {
    p2Activate($v2 = p2Version2($this->plan));
    $this->plan = RepaymentPlan::find($v2);
    $this->member = activeMember($this->place, 1);
    $id = newLoan();

    $this->getJson("/api/v1/loans/{$id}")->assertOk()->assertJsonPath('data.total_customer_cost', '38592.00')
        ->assertJsonPath('data.terms_snapshot.total_customer_cost', '38592.00');
});

it('gives a schedule document the stage, the running total repaid and the reconciliation sums', function () {
    p2Activate($v2 = p2Version2($this->plan));
    $this->plan = RepaymentPlan::find($v2);
    $this->member = activeMember($this->place, 1);
    $data = app(App\Services\Documents\DocumentData::class)->for(Loan::find(newLoan(['principal' => '40000'])), 'en');
    $rows = $data['rows']['schedule'];

    expect([$rows[0]['cumulative_repaid'], $rows[1]['cumulative_repaid'], $rows[39]['cumulative_repaid']])->toBe(['1,307', '2,614', '49,600'])
        ->and([$rows[24]['stage'], $rows[25]['stage'], $rows[35]['stage']])->toBe(['1', '2', '3'])
        ->and($rows[39]['closing_principal'])->toBe('0')
        ->and([$data['values']['loan.schedule_principal'], $data['values']['loan.schedule_interest'], $data['values']['loan.schedule_total']])
        ->toBe(['40,000', '9,600', '49,600'])
        ->and($data['values']['loan.stage_summary'])->toContain('1–25 : 26,667 + 6,000')->toContain('36–40 : 4,000 + 1,200');
});

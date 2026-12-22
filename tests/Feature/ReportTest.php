<?php

use App\Models\Centre;
use App\Models\Employee;
use App\Models\Loan;
use App\Models\MemberGroup;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Models\Setting;
use Database\Seeders\ApprovalLevelSeeder;
use Tests\Support\CdpRepaymentPlanSeeder;
use Database\Seeders\NotificationRuleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const REPORT_SETUP = [
    'Loan Index', 'Loan Create', 'Loan Submit', 'Loan Review', 'Loan Approve Level 1', 'Loan Approve Level 2', 'Loan Reject',
    'Loan Disburse', 'Loan Write Off', 'Member Index', 'Member Reject', 'Collection Index', 'Collection Direct Payment', 'Collection Reverse',
    'Document Index', 'Dashboard Index',
    'Notification Rule Index', 'Notification Rule Create', 'Notification Rule Update', 'Notification Rule Delete', 'Notification Rule Toggle Status',
];

beforeEach(function () {
    Http::preventStrayRequests(); // no real SMS, ever
    $this->travelTo('2026-12-14 06:00:00'); // a Monday
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $reports = collect(App\Services\Reports\ReportService::REPORTS)->flatMap(fn (string $r) => ["{$r} Report Index", "{$r} Report Export"])->all();
    $this->user = actingAsWithPermissions([...REPORT_SETUP, ...$reports], 'Everything');
});

function reportDay(string $date): void
{
    test()->travelTo("{$date} 06:00:00");
    signIn(test()->user);
}

/** A CDP loan of 30,000 taken as far as the given status. */
function cdpLoan(int $n, string $until = 'disbursed'): int
{
    $member = activeMember(test()->place, $n);
    $id = test()->postJson('/api/v1/loans', [
        'member_id' => $member->id, 'repayment_plan_id' => App\Models\RepaymentPlan::where('code', 'CDP-40W')->value('id'),
        'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
    if ($until === 'forming') {
        return $id;
    }
    signedForm($id);
    $steps = $until === 'in_approval' ? ['submit', 'review'] : ['submit', 'review', 'approve', 'approve'];
    foreach ($steps as $action) {
        test()->postJson("/api/v1/loans/{$id}/{$action}")->assertOk();
    }
    if ($until === 'disbursed') {
        test()->postJson("/api/v1/loans/{$id}/disburse", ['payout_mode' => 'cash'])->assertOk();
    }

    return $id;
}

/**
 * First instalments fall due 23 December, weekly, 980 each.
 * Loan 1: pays week one, pays week two, which is then reversed. Loan 2: written off, 500 recovered.
 * Loan 3 is rejected, and so is a member.
 */
function reportScenario(): array
{
    $one = cdpLoan(1);
    $two = cdpLoan(2);
    $three = cdpLoan(3, 'forming');
    test()->postJson("/api/v1/loans/{$three}/reject", ['reason' => 'No income proof'])->assertOk();
    $member = activeMember(test()->place, 4);
    App\Models\Member::whereKey($member->id)->update(['status' => 'forming']);
    test()->postJson("/api/v1/members/{$member->id}/reject", ['reason' => 'Outside the area'])->assertOk();

    reportDay('2026-12-23');
    test()->postJson("/api/v1/loans/{$one}/payments", ['amount' => '980'])->assertCreated();
    $second = test()->postJson("/api/v1/loans/{$one}/payments", ['amount' => '980'])->assertCreated()->json('data.id');
    test()->postJson("/api/v1/loan-payments/{$second}/reverse", ['reason' => 'Wrong member'])->assertSuccessful();
    test()->postJson("/api/v1/loans/{$two}/write-off", ['reason' => 'Left the village'])->assertOk();
    reportDay('2026-12-24');
    test()->postJson("/api/v1/loans/{$two}/payments", ['amount' => '500'])->assertCreated();
    reportDay('2027-01-06');

    return [$one, $two];
}

function reportData(string $name, string $query = 'from=2026-12-01&to=2027-01-06'): array
{
    return test()->getJson("/api/v1/reports/{$name}?{$query}")->assertOk()->json('data');
}

it('adds up to the ledger for the CDP 30,000 loan', function () {
    asSuperAdmin();
    [$one, $two] = reportScenario();
    $ledger = fn (bool $fee) => number_format((float) DB::table('loan_payments as p')->leftJoin('loan_payments as o', 'o.id', '=', 'p.reversal_of_id')
        ->whereRaw('COALESCE(o.payment_type, p.payment_type) '.($fee ? '=' : '!=')." 'fee'")->sum('p.amount'), 2, '.', '');
    $fee = number_format((float) Loan::find($one)->terms_snapshot['fee'], 2, '.', '');

    $given = reportData('disbursements');
    expect($given['totals'])->toMatchArray(['rows' => 2, 'principal' => '60000.00'])
        ->and($given['totals']['fee'])->toBe($ledger(true))
        ->and($given['rows'][0])->toMatchArray(['principal' => '30000.00', 'fee' => $fee, 'disbursed_on' => '2026-12-14']);

    // Three weeks fell due on both loans: 6 x 980. Paid on them: 980 on loan one, 500 recovered on loan two.
    expect(reportData('collections')['totals'])->toMatchArray(['due' => '5880.00', 'received' => '1480.00', 'unpaid' => '4400.00', 'collected_in_period' => '1480.00'])
        ->and($ledger(false))->toBe('1480.00');

    $arrears = reportData('arrears');
    expect($arrears['totals'])->toMatchArray(['rows' => 1, 'days_1_30' => '980.00', 'days_31_60' => '0.00', 'overdue' => '980.00'])
        ->and($arrears['rows'][0])->toMatchArray(['overdue_installments' => 1, 'oldest_due_date' => '2026-12-30', 'days_overdue' => 7]);

    // 40 weeks of 37,200, one paid: 800 of it principal and 180 interest. The written-off loan is out.
    expect(reportData('portfolio')['totals'])->toMatchArray([
        'loans' => '1', 'principal' => '29200.00', 'interest' => '7020.00', 'outstanding' => '36220.00', 'overdue' => '980.00',
    ]);
    // Before the first payment both loans still owed everything.
    expect(reportData('portfolio', 'to=2026-12-20')['totals'])->toMatchArray(['principal' => '60000.00', 'outstanding' => '74400.00', 'overdue' => '0.00']);

    $fees = reportData('fees');
    expect($fees['totals']['amount'])->toBe($ledger(true));

    $written = reportData('write-offs');
    expect($written['totals'])->toMatchArray(['rows' => 1, 'written_off' => '37200.00', 'recovered' => '500.00', 'balance' => '36700.00'])
        ->and($written['rows'][0])->toMatchArray(['reason' => 'Left the village', 'written_off_on' => '2026-12-23']);

    $rejected = reportData('rejections');
    expect(collect($rejected['rows'])->pluck('reason', 'type')->all())->toEqual(['loan' => 'No income proof', 'member' => 'Outside the area']);
});

it('narrows every report by territory, centre, group and date', function () {
    asSuperAdmin();
    reportScenario();
    $here = $this->place;
    $other = Centre::create(['branch_id' => $here['branch']->id, 'territory_id' => $here['territory']->id, 'code' => 'B1C02', 'name' => 'Two', 'meeting_day' => 2, 'formed_on' => '2026-01-01']);
    $empty = MemberGroup::create(['centre_id' => $other->id, 'code' => 'B1C02G01', 'gender_policy' => 'female_only', 'formed_on' => '2026-01-01']);
    $elsewhere = App\Models\Territory::create(['level' => 'district', 'code' => '901', 'province_id' => $here['branch']->province_id, 'name_en' => 'Other']);

    foreach (array_keys(App\Services\Reports\ReportService::REPORTS) as $name) {
        foreach (["centre_id={$other->id}", "member_group_id={$empty->id}", "territory_id={$elsewhere->id}"] as $filter) {
            expect(reportData($name, "from=2026-12-01&to=2027-01-06&{$filter}")['rows'])->toBe([], "{$name} {$filter}");
        }
        foreach (["centre_id={$here['centre']->id}", "member_group_id={$here['group']->id}", "territory_id={$here['territory']->id}"] as $filter) {
            expect(reportData($name, "from=2026-12-01&to=2027-01-06&{$filter}")['rows'])->not->toBe([], "{$name} {$filter}");
        }
    }
    expect(reportData('disbursements', 'from=2027-01-01&to=2027-01-06')['rows'])->toBe([]);
    $this->getJson('/api/v1/reports/fees?from=2027-01-02&to=2027-01-01')->assertStatus(422);
});

it('exports a report as CSV only with its export permission', function () {
    asSuperAdmin();
    reportScenario();
    App\Models\Member::where('member_no', 'M-1')->update(['name_ta' => '=1+1']);

    $response = $this->get('/api/v1/reports/disbursements/export?from=2026-12-01&to=2027-01-06')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    $lines = explode("\n", trim($response->streamedContent()));
    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toContain('loan_no,member_no,member_name,centre,group,disbursed_on,principal,fee,net_disbursement')
        ->and($lines[1])->toContain("'=1+1")->toContain(',30000,1180,28820');
    expect(App\Models\ActivityLog::where('action', 'DATA_EXPORT')->count())->toBe(1);

    actingAsWithPermissions(['Disbursement Report Index'], 'Reader');
    $this->getJson('/api/v1/reports/disbursements')->assertOk();
    $this->getJson('/api/v1/reports/disbursements/export')->assertForbidden();
    $this->getJson('/api/v1/reports/fees')->assertForbidden();
    $this->getJson('/api/v1/dashboard')->assertForbidden();
});

it('shows on the dashboard only what the user may see', function () {
    asSuperAdmin();
    reportScenario();

    $all = $this->getJson('/api/v1/dashboard?from=2026-12-01&to=2027-01-06')->assertOk()->json('data.widgets');
    expect($all['disbursements']['principal'])->toBe('60000.00')
        ->and($all['arrears']['overdue'])->toBe('980.00')
        ->and($all['collection_week'])->toMatchArray(['from' => '2027-01-04', 'due' => '1960.00'])
        ->and(collect($all['loans_by_status'])->pluck('count', 'status')->all())->toEqualCanonicalizing(['disbursed' => 1, 'written_off' => 1, 'rejected' => 1]);

    actingAsWithPermissions(['Dashboard Index', 'Arrears Report Index'], 'Collector');
    expect(array_keys($this->getJson('/api/v1/dashboard')->assertOk()->json('data.widgets')))->toBe(['arrears']);
    actingAsWithPermissions(['Dashboard Index'], 'Nothing');
    expect($this->getJson('/api/v1/dashboard')->assertOk()->json('data.widgets'))->toBe([]);
});

it('reminds by in-app notice and logged SMS, once until the rule repeats', function () {
    asSuperAdmin();
    $loan = cdpLoan(1, 'in_approval');
    $employee = Employee::create([
        'f_name' => 'Ravi', 'l_name' => 'K', 'full_name' => 'Ravi K', 'name_with_initials' => 'R. K', 'employee_code' => 'E1',
        'employee_type' => 'permanent', 'phone_primary' => '9812345678', 'id_type' => 'other', 'email' => 'ravi@example.test',
        'branch_id' => $this->place['branch']->id, 'start_date' => '2026-01-01',
        'designation_id' => App\Models\Designation::create(['code' => 'FO', 'name' => 'Field officer', 'level' => 1, 'department_id' => App\Models\Department::create(['code' => 'OPS', 'name' => 'Operations'])->id])->id,
    ]);
    $approver = actingAsWithPermissions(['Loan Approve Level 1'], 'Approver');
    $approver->forceFill(['employee_id' => $employee->id])->save();
    signIn($this->user);

    $rule = $this->postJson('/api/v1/notification-rules', [
        'event_key' => 'approval_waiting', 'name' => 'Loan waiting', 'recipient_type' => 'permission', 'repeat_working_days' => 3,
        'channels' => ['database', 'sms'],
    ])->assertCreated()->json('data.id');
    $this->postJson('/api/v1/notification-rules', ['event_key' => 'nothing', 'name' => 'x', 'recipient_type' => 'email'])->assertStatus(422);
    $this->postJson('/api/v1/notification-rules', [
        'event_key' => 'approval_waiting', 'name' => 'x', 'recipient_type' => 'email', 'recipient_email' => 'a@example.test', 'channels' => ['sms'],
    ])->assertStatus(422)->assertJsonPath('errors.0.field', 'channels.0');
    Log::spy();

    $this->artisan('notifications:run', ['--force' => true])->expectsOutput('Sent 0 reminders.'); // not late yet
    $this->travelTo('2026-12-18 03:00:00'); // past the level's two working days
    // Both holders of the level's permission get the in-app notice; only the one with a phone gets the SMS.
    $this->artisan('notifications:run', ['--force' => true])->expectsOutput('Sent 3 reminders.');
    $this->artisan('notifications:run', ['--force' => true])->expectsOutput('Sent 0 reminders.');

    expect($approver->notifications()->where('data->type', 'ESCALATION')->count())->toBe(1)
        ->and(NotificationDelivery::orderBy('channel')->get()->map->only(['record_key', 'channel', 'recipient', 'status'])->all())->toEqualCanonicalizing([
            ['record_key' => "loan:{$loan}:1", 'channel' => 'database', 'recipient' => "user:{$approver->id}", 'status' => 'sent'],
            ['record_key' => "loan:{$loan}:1", 'channel' => 'database', 'recipient' => "user:{$this->user->id}", 'status' => 'sent'],
            ['record_key' => "loan:{$loan}:1", 'channel' => 'sms', 'recipient' => "user:{$approver->id}", 'status' => 'sent'],
        ]);
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => $message === 'SMS (log driver)' && $context['phone_last4'] === '5678')->once();
    Http::assertNothingSent();

    // The DLT driver has no provider yet: recorded as failed, never as sent.
    Setting::put('notifications.sms_driver', 'dlt');
    $this->travelTo('2026-12-24 03:00:00');
    $this->artisan('notifications:run', ['--force' => true])->expectsOutput('Sent 2 reminders.'); // the repeat: in-app only
    expect(NotificationDelivery::where('channel', 'sms')->first())->status->toBe('failed')->error->toContain('No DLT provider');

    // Outside the hour of the setting nothing runs.
    $this->travelTo('2027-01-05 06:00:00');
    $this->artisan('notifications:run')->expectsOutput('Not the hour: reminders go out at 8:00 India time.');

    signIn($this->user);
    $this->getJson('/api/v1/notification-rules/deliveries?channel=sms')->assertOk()->assertJsonPath('data.total', 1);
    $this->patchJson("/api/v1/notification-rules/{$rule}/toggle-status")->assertOk()->assertJsonPath('data.is_active', false);
    $this->artisan('notifications:run', ['--force' => true])->expectsOutput('Sent 0 reminders.');
    $this->deleteJson("/api/v1/notification-rules/{$rule}")->assertOk();
    expect(NotificationDelivery::count())->toBe(0);
});

it('mails an address and finds missing sheets and unchecked scans', function () {
    $loan = cdpLoan(1);
    App\Models\GeneratedDocument::where('loan_id', $loan)->update(['signed_status' => 'uploaded', 'signed_uploaded_at' => now(), 'signed_uploaded_by' => $this->user->id]);
    foreach (['collection_not_entered', 'signed_copy_waiting'] as $event) {
        NotificationRule::create(['event_key' => $event, 'name' => $event, 'recipient_type' => 'email', 'recipient_email' => 'manager@example.test', 'channels' => ['mail']]);
    }
    NotificationRule::create(['event_key' => 'signed_copy_waiting', 'name' => 'mine', 'recipient_type' => 'record_owner', 'channels' => ['database']]);

    $this->travelTo('2027-01-04 03:00:00'); // the sheet of 23 December is long past its window
    $this->artisan('notifications:run', ['--force' => true]);

    expect(NotificationDelivery::where('channel', 'mail')->where('status', 'sent')->pluck('record_key')->all())
        ->toContain("centre:{$this->place['centre']->id}:2026-12-23")
        ->and(NotificationDelivery::where('channel', 'database')->value('recipient'))->toBe("user:{$this->user->id}");
});

it('seeds the workflow rules on and the member reminders off', function () {
    $this->seed(NotificationRuleSeeder::class);
    $this->seed(NotificationRuleSeeder::class); // adds nothing the second time

    expect(NotificationRule::where('is_active', true)->where('event_key', 'like', 'workflow_%')->count())->toBe(7)
        ->and(NotificationRule::where('event_key', 'like', 'installment_%')->where('is_active', false)->get()->pluck('channels')->all())
        ->toBe([['sms', 'database'], ['sms', 'database']])
        ->and(NotificationRule::count())->toBe(10);
});

it('reaches no member until a reminder rule is switched on', function () {
    $loan = Loan::find(cdpLoan(1));
    $this->seed(NotificationRuleSeeder::class);
    Log::spy();
    $member = "member:{$loan->member_id}";

    $this->travelTo('2026-12-22 03:00:00'); // the day before the first instalment
    $this->artisan('notifications:run', ['--force' => true])->expectsOutput('Sent 0 reminders.');
    Log::shouldNotHaveReceived('info', fn (string $message) => $message === 'SMS (log driver)');

    NotificationRule::where('event_key', 'like', 'installment_%')->update(['is_active' => true]);
    $this->artisan('notifications:run', ['--force' => true])->expectsOutput('Sent 2 reminders.'); // SMS to them, a notice to staff
    $this->travelTo('2027-01-01 03:00:00'); // two weeks behind
    $this->artisan('notifications:run', ['--force' => true]);

    expect(NotificationDelivery::where('recipient', $member)->orderBy('id')->pluck('record_key', 'channel')->count())->toBe(1)
        ->and(NotificationDelivery::where('recipient', $member)->where('record_key', "loan:{$loan->id}:overdue")->count())->toBe(1);
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => $message === 'SMS (log driver)'
        && str_contains($context['message'], 'ரூ. 1960.00 (23-12-2026'));
    Http::assertNothingSent();
});

it('schedules both jobs from the Kanthuvatti provider', function () {
    Artisan::call('schedule:list');

    expect(Artisan::output())->toContain('notifications:run')->toContain('workflow:auto-reject');
});

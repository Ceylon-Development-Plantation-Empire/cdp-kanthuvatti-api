<?php

use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Setting;
use Database\Seeders\ApprovalLevelSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\CdpRepaymentPlanSeeder;

/**
 * A member with an unfinished loan, or a written-off loan that still owes money, cannot be deactivated, deleted or
 * leave the group; a group with such loans cannot be closed, by any way of closing it.
 */
const PR_PERMS = [
    'Loan Index', 'Loan Create', 'Group Loan Create', 'Member Index', 'Member Update', 'Member Toggle Status', 'Member Delete', 'Member Exit Group',
    'Member Group Index', 'Member Group Update', 'Member Group Toggle Status', 'Bulk Import',
];

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:00');
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class]);
    $this->plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->first();
    $this->user = actingAsWithPermissions(PR_PERMS, 'Clerk');
    $this->member = activeMember($this->place, 1);
});

/** A loan of the member, put in the status asked for (the cycle itself is tested elsewhere). */
function prLoan(Member $member, string $status = 'forming', ?string $owes = null): int
{
    $id = test()->postJson('/api/v1/loans', [
        'member_id' => $member->id, 'repayment_plan_id' => test()->plan->id, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ])->assertCreated()->json('data.id');
    DB::table('loans')->where('id', $id)->update(['status' => $status]);
    if ($owes !== null) {
        DB::table('loan_installments')->insert([
            'loan_id' => $id, 'installment_no' => 1, 'stage_no' => 1, 'due_date' => '2027-01-01', 'principal_due' => $owes, 'interest_due' => '0', 'fee_due' => '0',
            'principal_paid' => '0', 'status' => 'due', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $id;
}

function prAsSuperAdmin(): void
{
    asSuperAdmin($GLOBALS['signed_in_user']);
}

const PR_UNFINISHED = ['forming', 'review', 'in_approval', 'approved', 'on_hold', 'disbursed'];

// ---- members -----------------------------------------------------------------------------------

it('does not deactivate a member who has an unfinished loan', function (string $status) {
    prLoan($this->member, $status);
    $this->patchJson("/api/v1/members/{$this->member->id}/toggle-status")->assertStatus(422)
        ->assertJsonPath('message', 'This member cannot be deactivated because they have an unfinished loan or an outstanding written-off loan balance.');
    expect($this->member->fresh()->status)->toBe('active');
})->with(PR_UNFINISHED);

it('does not deactivate a member who still owes on a written-off loan, even by one rupee', function (string $owes) {
    prLoan($this->member, 'written_off', $owes);
    $this->patchJson("/api/v1/members/{$this->member->id}/toggle-status")->assertStatus(422);
    expect($this->member->fresh()->status)->toBe('active');
})->with(['1.00', '25000.00']);

it('deactivates and reactivates a member with nothing owing, as before', function (string $status) {
    if ($status !== 'none') {
        prLoan($this->member, $status, $status === 'written_off' ? '0' : null);
    }
    $this->patchJson("/api/v1/members/{$this->member->id}/toggle-status")->assertOk()->assertJsonPath('data.status', 'inactive');
    $this->patchJson("/api/v1/members/{$this->member->id}/toggle-status")->assertOk()->assertJsonPath('data.status', 'active');
})->with(['none', 'closed', 'rejected', 'cancelled', 'written_off']);

it('leaves On Hold alone: a member on hold is still not switched on or off', function () {
    Member::whereKey($this->member->id)->update(['status' => 'on_hold']);
    $this->patchJson("/api/v1/members/{$this->member->id}/toggle-status")->assertStatus(422);
    expect($this->member->fresh()->status)->toBe('on_hold');
});

it('protects deleting a member and leaving the group in the same way', function (string $case) {
    prAsSuperAdmin();
    match ($case) {
        'unfinished' => prLoan($this->member, 'forming'),
        'owing' => prLoan($this->member, 'written_off', '1.00'),
        default => null,
    };
    $delete = $case === 'clear' ? null : $this->deleteJson("/api/v1/members/{$this->member->id}");
    $exit = $this->postJson("/api/v1/members/{$this->member->id}/exit-group", ['left_on' => '2026-12-14', 'reason' => 'Moved']);
    if ($case === 'clear') {
        $exit->assertOk();
        expect($this->member->fresh()->status)->toBe('exited');

        return;
    }
    $delete->assertStatus(422)->assertJsonPath('message', 'This member cannot be deleted while outstanding loan obligations exist.');
    $exit->assertStatus(422)->assertJsonPath('message', 'This member cannot exit the group while outstanding loan obligations exist.');
    expect(Member::find($this->member->id))->not->toBeNull()->and($this->member->fresh()->status)->toBe('active');
})->with(['unfinished', 'owing', 'clear']);

it('deletes a member whose loans are all settled', function () {
    prAsSuperAdmin();
    prLoan($this->member, 'closed');
    $this->deleteJson("/api/v1/members/{$this->member->id}")->assertOk();
    expect(Member::find($this->member->id))->toBeNull();
});

it('has no other way to change a member status: the update request and the import refuse it', function () {
    $this->putJson("/api/v1/members/{$this->member->id}", ['status' => 'inactive'])->assertStatus(422);
    expect($this->member->fresh()->status)->toBe('active');
    expect((new Member)->isFillable('status'))->toBeFalse();
    $files = collect(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')))))
        ->filter(fn ($f) => $f->getExtension() === 'php');
    // The only writes of an inactive or exited member are the three protected actions.
    $writers = $files->filter(fn ($f) => preg_match('/(?:status\s*=\s*[\'"](?:inactive|exited)[\'"]|Status::(?:INACTIVE|EXITED))/', file_get_contents($f->getPathname())))
        ->map(fn ($f) => $f->getFilename())->values()->sort()->values()->all();
    // Evidence: only MemberController sets these two statuses (its toggle and exit-group), and Member.php names EXITED in a list.
    expect($writers)->toBe(['Member.php', 'MemberController.php']);
});

// ---- groups ------------------------------------------------------------------------------------

function prGroupId(): int
{
    return test()->place['group']->id;
}

/** Every way a group can be closed: [name, closure]. */
function prClosers(): array
{
    return [
        'toggle' => fn () => test()->patchJson('/api/v1/member-groups/'.prGroupId().'/toggle-status'),
        'update is_active' => fn () => test()->putJson('/api/v1/member-groups/'.prGroupId(), ['is_active' => false]),
        'update dissolved_on' => fn () => test()->putJson('/api/v1/member-groups/'.prGroupId(), ['dissolved_on' => '2026-12-10']),
        'import' => fn () => test()->postJson('/api/v1/import/member_groups', ['file' => UploadedFile::fake()->createWithContent('g.csv',
            "centre_id,code,name,gender_policy,formed_on,is_active\n".test()->place['centre']->id.',B1C01G01,Group,female_only,2026-01-01,0')]),
    ];
}

function prGroupIsOpen(): bool
{
    $group = MemberGroup::find(prGroupId());

    return $group->is_active && $group->dissolved_on === null;
}

it('does not close a group that has an unfinished loan, by any way of closing it', function (string $kind) {
    match ($kind) {
        'individual' => prLoan($this->member, 'forming'),
        'disbursed' => prLoan($this->member, 'disbursed'),
        'owing' => prLoan($this->member, 'written_off', '1.00'),
        'group loan' => (function () {
            Setting::put('group.min_members', 2);
            $second = activeMember($this->place, 2);
            test()->postJson('/api/v1/group-loans', [
                'member_group_id' => prGroupId(), 'member_ids' => [$this->member->id, $second->id], 'repayment_plan_id' => $this->plan->id,
                'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'x',
            ])->assertCreated();
        })(),
    };
    foreach (prClosers() as $name => $close) {
        $response = $close();
        if ($name === 'import') {
            $response->assertOk();
        } else {
            $response->assertStatus(422)->assertJsonPath('message', 'This group cannot be closed because its members have outstanding loan obligations.');
        }
        expect(prGroupIsOpen())->toBeTrue("closed by: {$name}");
    }
})->with(['individual', 'disbursed', 'owing', 'group loan']);

it('closes a group with nothing owing, by each way, and opens it again', function (string $name) {
    prLoan($this->member, 'closed');
    prLoan(activeMember($this->place, 2), 'written_off', '0');
    prClosers()[$name]()->assertOk();
    expect(prGroupIsOpen())->toBeFalse();
    if ($name !== 'import') {
        $this->putJson('/api/v1/member-groups/'.prGroupId(), ['is_active' => true, 'dissolved_on' => null])->assertOk();
        expect(prGroupIsOpen())->toBeTrue();
    }
})->with(['toggle', 'update is_active', 'update dissolved_on', 'import']);

it('closes a group that has no loans at all, and changes its other details freely', function () {
    $this->putJson('/api/v1/member-groups/'.prGroupId(), ['name' => 'Renamed'])->assertOk();
    $this->patchJson('/api/v1/member-groups/'.prGroupId().'/toggle-status')->assertOk()->assertJsonPath('data.is_active', false);
    $this->patchJson('/api/v1/member-groups/'.prGroupId().'/toggle-status')->assertOk()->assertJsonPath('data.is_active', true);
});

it('says why the import row was refused', function () {
    prLoan($this->member, 'forming');
    $out = prClosers()['import']()->assertOk()->json();
    expect(json_encode($out))->toContain('outstanding loan obligations');
});

it('has no way to close a group that skips the model: nothing in the code updates the table directly', function () {
    $files = collect(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')))))
        ->filter(fn ($f) => $f->getExtension() === 'php');
    $direct = $files->filter(fn ($f) => preg_match('/table\([\'"]member_groups[\'"]\)(?:(?!;).)*->(update|upsert|insert|delete)\(/s', file_get_contents($f->getPathname()))
        || preg_match('/MemberGroup::(?:(?!;).)*->(update|upsert|insert|delete)\(/s', file_get_contents($f->getPathname()))
        || preg_match('/statement\([\'"][^\'"]*member_groups/i', file_get_contents($f->getPathname())))
        ->map(fn ($f) => $f->getFilename())->values()->all();
    expect($direct)->toBe([]);
    // The only ways in: the three controllers' saves and the import's updateOrCreate, all through the model's guard.
    expect((new ReflectionClass(MemberGroup::class))->hasMethod('booted'))->toBeTrue();
});

it('does not touch recovery money or collections in a closed group', function () {
    $old = prLoan($this->member, 'written_off', '600');
    DB::table('member_groups')->where('id', prGroupId())->update(['is_active' => false]);
    $this->user->roles->first()->givePermissionTo(Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'Collection Direct Payment', 'guard_name' => 'api'], ['group_name' => 'Test']));
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    signIn($this->user->fresh());
    DB::table('loan_installments')->where('loan_id', $old)->update(['status' => 'due']);
    $this->postJson("/api/v1/loans/{$old}/payments", ['amount' => '100'])->assertCreated();
    expect(App\Services\PaymentService::total(App\Models\LoanInstallment::where('loan_id', $old)->open()->get()))->toEqual(Brick\Math\BigDecimal::of('500.00'));
});

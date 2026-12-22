<?php

use App\Models\ApprovalLevel;
use App\Models\DocumentType;
use App\Models\Member;
use App\Models\Setting;
use Database\Seeders\ApprovalLevelSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

const MAKER = ['Member Index', 'Member Create', 'Member Update', 'Member Submit', 'Member Document Create', 'Member Document Index', 'Member Reopen Request', 'Member Put On Hold', 'Approval Level Delete', 'Member Exit Group'];
const CHECKER = ['Member Review', 'Member Document Verify', 'Member Put On Hold', 'Member Reject', 'Member Reopen Request', 'Member Reopen Approve'];

beforeEach(function () {
    Storage::fake('private');
    $this->place = makePlace();
    $this->seed([ApprovalLevelSeeder::class, Database\Seeders\NotificationRuleSeeder::class]);
    DocumentType::create(['document_name' => 'Member photo', 'slug' => 'member_photo', 'is_required' => true]);

    $this->maker = actingAsWithPermissions(MAKER, 'Maker');
    $this->checker = actingAsWithPermissions(CHECKER, 'Checker');
    $this->approver = actingAsWithPermissions(['Member Approve Level 1', 'Member Index'], 'Approver');
    signIn($this->maker);
    $this->id = $this->postJson('/api/v1/members', memberPayload($this->place))->assertCreated()->json('data.id');
});

function step(string $action, array $body = [], ?int $id = null)
{
    return test()->postJson('/api/v1/members/'.($id ?? test()->id)."/{$action}", $body);
}

/** Maker uploads and submits, checker verifies: leaves the member in review with a verified photo. */
function toReview(): void
{
    signIn(test()->maker);
    $document = step('documents', ['document_type_id' => DocumentType::first()->id, 'file' => UploadedFile::fake()->image('me.jpg')])
        ->assertCreated()->json('data.id');
    step('submit')->assertOk()->assertJsonPath('data.status', 'review');
    signIn(test()->checker);
    test()->postJson("/api/v1/member-documents/{$document}/verify")->assertOk();
}

it('takes a member from forming to active with three different people', function () {
    step('submit')->assertStatus(422); // the required photo is missing
    toReview();
    step('review')->assertOk()->assertJsonPath('data.status', 'in_approval')->assertJsonPath('data.waiting_for', 'Member Approve Level 1');
    step('approve')->assertForbidden(); // the checker holds no level
    signIn($this->approver);
    step('approve')->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.last_action.user_name', $this->approver->name);

    $events = $this->getJson("/api/v1/members/{$this->id}/events")->assertOk()->json('data');
    expect(array_column($events, 'event'))->toBe(['created', 'submitted', 'reviewed', 'approved'])
        ->and(array_column($events, 'user_name'))->toBe([$this->maker->name, $this->maker->name, $this->checker->name, $this->approver->name])
        ->and($this->maker->notifications()->where('data->title', 'Member approved')->count())->toBe(1)
        ->and($this->approver->notifications()->count())->toBe(1);

    step('reject', ['reason' => 'x'])->assertForbidden();
    $this->getJson('/api/v1/members/list')->assertOk()->assertJsonPath('data.0.id', $this->id);
});

it('lets one user with every permission do every step', function () {
    $all = [...MAKER, ...CHECKER, 'Member Approve Level 1', 'Member Document Verify'];
    $one = actingAsWithPermissions($all, 'Everything');
    $id = $this->postJson('/api/v1/members', memberPayload($this->place, n: 2))->assertCreated()->json('data.id');
    $document = step('documents', ['document_type_id' => DocumentType::first()->id, 'file' => UploadedFile::fake()->image('me.jpg')], $id)->json('data.id');
    step('submit', id: $id)->assertOk();
    $this->postJson("/api/v1/member-documents/{$document}/verify")->assertOk();
    step('review', id: $id)->assertOk();
    step('hold', ['reason' => 'Check'], $id)->assertOk();
    step('reopen-request', ['reason' => 'Checked'], $id)->assertOk();
    step('reopen-accept', ['reason' => 'Agreed'], $id)->assertOk();
    step('approve', id: $id)->assertOk()->assertJsonPath('data.status', 'active');

    expect(array_unique(array_column($this->getJson("/api/v1/members/{$id}/events")->json('data'), 'user_name')))->toBe([$one->name]);
});

it('checks for different users only when the setting is switched on', function () {
    Setting::put('workflow.separate_users', true);
    toReview();
    foreach ([$this->maker, $this->checker] as $user) {
        $user->givePermissionTo('Member Review', 'Member Approve Level 1');
    }
    signIn($this->maker);
    step('review')->assertForbidden();
    signIn($this->checker);
    step('review')->assertOk();
    step('approve')->assertForbidden();
    signIn($this->maker);
    step('approve')->assertForbidden();

    Setting::put('workflow.separate_users', false);
    step('approve')->assertOk()->assertJsonPath('data.status', 'active');
});

it('holds and reopens at the same step, with a second person', function () {
    toReview();
    step('review')->assertOk();
    step('hold')->assertStatus(422); // a reason is required
    step('hold', ['reason' => 'Check the address'])->assertOk()->assertJsonPath('data.status', 'on_hold');
    step('reopen-accept', ['reason' => 'x'])->assertStatus(422); // nothing asked for
    step('reopen-request', ['reason' => 'Address checked'])->assertOk()->assertJsonPath('data.waiting_for', 'Member Reopen Approve');
    step('reopen-request', ['reason' => 'again'])->assertStatus(422);

    signIn($this->maker);
    step('reopen-refuse', ['reason' => 'x'])->assertForbidden(); // no permission
    signIn($this->checker);
    step('reopen-accept', ['reason' => 'Agreed'])->assertOk()->assertJsonPath('data.status', 'in_approval');
    signIn($this->approver);
    step('approve')->assertOk()->assertJsonPath('data.status', 'active');
});

it('closes the reopen window after 14 days and rejects by System', function () {
    step('hold', ['reason' => 'Waiting'])->assertOk();

    $this->travel(14)->days();
    signIn($this->maker);
    Setting::put('workflow.auto_reject_after_window', false);
    $this->artisan('workflow:auto-reject')->assertSuccessful();
    step('reopen-request', ['reason' => 'Ready'])->assertOk(); // day 14 is still inside

    $this->travel(1)->days();
    signIn($this->checker);
    step('reopen-accept', ['reason' => 'Late'])->assertStatus(422);
    step('reopen-refuse', ['reason' => 'Late'])->assertOk();
    step('reopen-request', ['reason' => 'Late'])->assertStatus(422);
    $this->artisan('workflow:auto-reject')->assertSuccessful();
    expect(Member::find($this->id)->status)->toBe('on_hold');

    Setting::put('workflow.auto_reject_after_window', true);
    $this->artisan('workflow:auto-reject')->assertSuccessful();
    signIn($this->maker);
    $last = collect($this->getJson("/api/v1/members/{$this->id}/events")->json('data'))->last();
    expect($last)->toMatchArray(['event' => 'auto_rejected', 'to_status' => 'rejected', 'user_name' => 'System']);
});

it('never reopens a rejected member', function () {
    signIn($this->checker);
    step('reject', ['reason' => 'Not eligible'])->assertOk()->assertJsonPath('data.status', 'rejected');
    step('reopen-request', ['reason' => 'x'])->assertStatus(422);
    step('reopen-accept', ['reason' => 'x'])->assertStatus(422);
    signIn($this->approver);
    step('approve')->assertStatus(422);
});

it('will not delete an approval level that has been used', function () {
    asSuperAdmin();
    toReview();
    step('review')->assertOk();
    signIn($this->approver);
    step('approve')->assertOk();
    actingAsWithPermissions(['Approval Level Delete'], 'Super Admin');
    $level = ApprovalLevel::where('applies_to', 'member')->first();

    $this->deleteJson("/api/v1/approval-levels/{$level->id}")->assertStatus(422);
    expect($level->fresh())->not->toBeNull();
});

it('records leaving, moving and the risk flag, keeping history', function () {
    step('exit-group', ['left_on' => '2026-05-01', 'reason' => 'x'])->assertStatus(422); // still forming
    Member::whereKey($this->id)->update(['status' => 'active']);

    $this->patchJson("/api/v1/members/{$this->id}/risk-flag", ['risk_flag' => 'watch', 'reason' => 'Late twice'])->assertOk();
    step('exit-group', ['left_on' => '2026-05-01', 'reason' => 'Moved away'])->assertOk()->assertJsonPath('data.status', 'exited');
    $member = Member::find($this->id);
    expect($member->risk_flag)->toBe('watch')
        ->and($member->memberships()->whereNull('to_date')->count())->toBe(0)
        ->and($member->memberships()->first()->to_date->toDateString())->toBe('2026-05-01');
});

it('takes who hears of each step, and how, from the rules', function () {
    $rules = App\Models\NotificationRule::class;
    $rules::where('event_key', 'workflow_approved')->update(['is_active' => false]);
    $rules::where('event_key', 'workflow_waiting')->first()->update(['channels' => ['database', 'mail']]);

    toReview();
    step('review')->assertOk();
    signIn($this->approver);
    step('approve')->assertOk();

    // The approver was waited for, in the app and by mail; the approval itself is switched off.
    expect($this->approver->notifications()->count())->toBe(1)
        ->and($this->maker->notifications()->where('data->title', 'Member approved')->count())->toBe(0)
        ->and(App\Models\NotificationDelivery::where('recipient', "user:{$this->approver->id}")->pluck('channel')->all())
        ->toEqualCanonicalizing(['database', 'mail']);
});

it('tells the maker and the reopeners when a record is put on hold', function () {
    signIn($this->checker);
    step('hold', ['reason' => 'Check'])->assertOk();

    expect($this->maker->notifications()->where('data->title', 'Member put on hold')->count())->toBe(1)
        ->and($this->checker->notifications()->count())->toBe(0); // they did it
});

it('tells the creator of an automatic rejection only once the rule is switched on', function () {
    $rule = App\Models\NotificationRule::where('event_key', 'workflow_auto_rejected')->sole();
    expect($rule->only('recipient_type', 'channels', 'is_active'))
        ->toBe(['recipient_type' => 'record_owner', 'channels' => ['database'], 'is_active' => false]);

    $second = $this->postJson('/api/v1/members', memberPayload($this->place, n: 2))->assertCreated()->json('data.id');
    signIn($this->checker);
    step('hold', ['reason' => 'Waiting'])->assertOk();
    $told = fn () => $this->maker->notifications()->where('data->title', 'Member rejected automatically');

    $this->travel(15)->days();
    $this->artisan('workflow:auto-reject')->assertSuccessful();
    expect($told()->count())->toBe(0);

    $rule->update(['is_active' => true]);
    signIn($this->checker);
    step('hold', ['reason' => 'Waiting'], $second)->assertOk();
    $this->travel(15)->days();
    $this->artisan('workflow:auto-reject')->assertSuccessful();
    $this->artisan('workflow:auto-reject')->assertSuccessful();

    expect(Member::find($second)->status)->toBe('rejected')
        ->and($told()->count())->toBe(1)
        ->and($told()->first()->data['message'])->toContain('by System');
});

it('lists only the members and loans waiting for a step the user can do', function () {
    toReview();                                    // the member now waits for Member Review
    $index = Spatie\Permission\Models\Permission::where('name', 'Member Index')->first();
    $this->checker->roles->first()->givePermissionTo($index);
    signIn($this->checker);
    $mine = fn () => collect(test()->getJson('/api/v1/members?waiting_for_me=1')->assertOk()->json('data.data'))->pluck('id')->all();

    expect($mine())->toBe([$this->id]);            // the checker holds Member Review
    signIn($this->approver);
    expect($mine())->toBe([]);                     // the approver holds only a level, which is not due yet
    signIn($this->checker);
    step('review')->assertOk();
    signIn($this->approver);
    expect($mine())->toBe([$this->id]);            // now waiting for Member Approve Level 1
    signIn($this->maker);
    expect($mine())->toBe([]);                     // the maker can submit, but nothing of theirs is forming
    expect($this->getJson('/api/v1/members')->json('data.total'))->toBe(1);
});

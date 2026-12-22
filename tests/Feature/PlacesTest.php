<?php

use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Membership;

beforeEach(function () {
    $this->place = makePlace();
    $this->user = actingAsWithPermissions([
        'Centre Index', 'Centre Create', 'Centre Update', 'Centre Delete', 'Centre Change Leader',
        'Member Group Index', 'Member Group Create', 'Member Group Update', 'Member Group Delete', 'Member Group Change Leader',
        'Member Create', 'Member Index', 'Territory Delete', 'Department Index',
    ]);
});

it('suggests codes, takes the user\'s own, and refuses duplicates anywhere', function () {
    ['branch' => $branch, 'centre' => $centre, 'territory' => $territory] = $this->place;
    $this->getJson("/api/v1/centres/next-code?branch_id={$branch->id}")->assertOk()->assertJsonPath('data.code', 'B1C02');
    $this->getJson("/api/v1/member-groups/next-code?centre_id={$centre->id}")->assertOk()->assertJsonPath('data.code', 'B1C01G02');

    $payload = ['branch_id' => makeBranch('B2')->id, 'territory_id' => $territory->id, 'name' => 'Other', 'meeting_day' => 1, 'formed_on' => '2026-01-01'];
    // Another branch may not reuse a centre code.
    $this->postJson('/api/v1/centres', $payload + ['code' => 'B1C01'])->assertStatus(422)->assertJsonPath('errors.0.field', 'code');
    $other = $this->postJson('/api/v1/centres', $payload + ['code' => 'MY-CENTRE'])->assertCreated()->json('data.id');

    // Nor another centre a group code.
    $this->postJson('/api/v1/member-groups', ['centre_id' => $other, 'code' => 'B1C01G01', 'gender_policy' => 'mixed', 'formed_on' => '2026-01-01'])
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'code');
});

it('refuses to delete a place that has something under it', function () {
    asSuperAdmin();
    ['territory' => $territory, 'centre' => $centre, 'group' => $group] = $this->place;
    $this->deleteJson("/api/v1/centres/{$centre->id}")->assertStatus(422);
    $this->deleteJson("/api/v1/territories/{$territory->id}")->assertStatus(422);

    $this->postJson('/api/v1/members', memberPayload($this->place))->assertCreated();
    $this->deleteJson("/api/v1/member-groups/{$group->id}")->assertStatus(422);
    expect(MemberGroup::count())->toBe(1);
});

it('keeps gender policy and group size', function () {
    $this->postJson('/api/v1/members', memberPayload($this->place, ['gender' => 'male']))
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'gender');

    App\Models\Setting::put('group.max_members', 1);
    $this->postJson('/api/v1/members', memberPayload($this->place))->assertCreated();
    $this->postJson('/api/v1/members', memberPayload($this->place, n: 2))
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'member_group_id');
});

it('records who led a group and keeps the old term', function () {
    ['group' => $group, 'centre' => $centre] = $this->place;
    $ids = collect([1, 2])->map(fn ($n) => $this->postJson('/api/v1/members', memberPayload($this->place, n: $n))->json('data.id'));
    $lead = fn (int $id, string $from) => $this->postJson("/api/v1/member-groups/{$group->id}/leaders",
        ['member_id' => $id, 'role' => 'leader', 'from_date' => $from, 'reason' => 'Chosen at the meeting']);

    $lead($ids[0], '2026-03-01')->assertStatus(422); // not active yet
    Member::query()->update(['status' => 'active']);
    $lead($ids[0], '2026-03-01')->assertOk();
    $lead($ids[1], '2026-02-01')->assertStatus(422); // before the current term
    $lead($ids[1], '2026-06-01')->assertOk()->assertJsonPath('data.0.member_id', $ids[1])->assertJsonPath('data.1.to_date', '2026-06-01');
    $this->getJson("/api/v1/centres/{$centre->id}/leaders")->assertOk()->assertJsonCount(0, 'data');

    expect(Membership::where('role', 'leader')->count())->toBe(2);
});

it('lists the designations of one department', function () {
    $department = App\Models\Department::create(['name' => 'Field', 'code' => 'FLD']);
    $other = App\Models\Department::create(['name' => 'Office', 'code' => 'OFF']);
    App\Models\Designation::create(['name' => 'Officer', 'code' => 'OFFR', 'department_id' => $department->id, 'level' => 'entry']);
    App\Models\Designation::create(['name' => 'Clerk', 'code' => 'CLK', 'department_id' => $other->id, 'level' => 'entry']);

    $this->getJson("/api/v1/departments/{$department->id}/designations")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'OFFR');
    $this->getJson('/api/v1/departments/999/designations')->assertNotFound();

    actingAsWithPermissions(['Designation Index'], 'Designations only');
    $this->getJson("/api/v1/departments/{$department->id}/designations")->assertForbidden();
});

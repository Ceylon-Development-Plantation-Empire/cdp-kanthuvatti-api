<?php

use App\Models\Setting;

it('reads defaults and stores company and branch values', function () {
    // About a Layer-2 action: the user is a Super Admin.
    actingAsWithPermissions(['Setting Index', 'Setting Update'], 'Super Admin');
    $branch = makeBranch();

    $this->getJson('/api/v1/settings')->assertOk()->assertJsonFragment(['key' => 'group.max_members', 'value' => 15, 'default' => 15]);
    $this->putJson('/api/v1/settings/group.max_members', ['value' => '20'])->assertOk();
    $this->putJson('/api/v1/settings/group.max_members', ['value' => 25])->assertOk(); // one company row, updated
    $this->putJson('/api/v1/settings/group.max_members', ['value' => 8, 'branch_id' => $branch->id])->assertOk();

    expect(Setting::where('key', 'group.max_members')->count())->toBe(2)
        ->and(Setting::get('group.max_members'))->toBe(25)
        ->and(Setting::get('group.max_members', $branch->id))->toBe(8)
        ->and(Setting::get('group.min_members', $branch->id))->toBe(5);
});

it('refuses bad values, unknown keys and users without permission', function () {
    // About a Layer-2 action: the user is a Super Admin.
    actingAsWithPermissions(['Setting Index', 'Setting Update'], 'Super Admin');
    $this->putJson('/api/v1/settings/group.max_members', ['value' => 'many'])->assertStatus(422);
    $this->putJson('/api/v1/settings/numbering.loan', ['value' => 'L-{SEQ6}'])->assertStatus(422);
    $this->putJson('/api/v1/settings/no.such.key', ['value' => 1])->assertNotFound();

    actingAsWithPermissions([], 'Nobody');
    $this->getJson('/api/v1/settings')->assertForbidden();
    $this->putJson('/api/v1/settings/group.max_members', ['value' => 9])->assertForbidden();
});

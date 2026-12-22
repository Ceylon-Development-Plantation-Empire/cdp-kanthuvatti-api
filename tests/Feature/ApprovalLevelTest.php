<?php

use App\Models\ApprovalLevel;
use App\Models\Permission;

it('creates the permission with the level and keeps the two tied', function () {
    // About a Layer-2 action: the user is a Super Admin.
    actingAsWithPermissions(['Approval Level Index', 'Approval Level Create', 'Approval Level Update', 'Approval Level Delete', 'Approval Level Toggle Status'], 'Super Admin');

    $id = $this->postJson('/api/v1/approval-levels', ['applies_to' => 'loan', 'level_no' => 3, 'name' => 'Director', 'min_amount' => 50000, 'target_days' => 2])
        ->assertCreated()->assertJsonPath('data.permission.name', 'Loan Approve Level 3')->json('data.id');
    expect(Permission::where('name', 'Loan Approve Level 3')->value('group_name'))->toBe('Loan Management Permissions');

    $this->postJson('/api/v1/approval-levels', ['applies_to' => 'loan', 'level_no' => 3, 'name' => 'Twice', 'target_days' => 1])->assertStatus(422);
    $this->putJson("/api/v1/approval-levels/{$id}", ['level_no' => 4])->assertStatus(422);
    $this->putJson("/api/v1/approval-levels/{$id}", ['max_amount' => 1000])->assertStatus(422); // below min
    $this->putJson("/api/v1/approval-levels/{$id}", ['max_amount' => 90000])->assertOk();
    $this->patchJson("/api/v1/approval-levels/{$id}/toggle-status")->assertOk();
    $this->getJson('/api/v1/approval-levels/list?applies_to=loan')->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson("/api/v1/approval-levels/{$id}")->assertOk();
    expect(ApprovalLevel::count())->toBe(0);
});

it('refuses users without permission', function () {
    actingAsWithPermissions([]);
    $this->getJson('/api/v1/approval-levels')->assertForbidden();
    $this->postJson('/api/v1/approval-levels', [])->assertForbidden();
});

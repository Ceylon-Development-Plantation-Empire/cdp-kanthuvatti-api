<?php

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('allows reading roles and permissions with index permissions', function () {
    $user = actingAsWithPermissions(['Role Index', 'Permission Index']);
    $token = auth('api')->login($user);

    Role::firstOrCreate(['name' => 'Branch Manager', 'guard_name' => 'api']);
    Permission::firstOrCreate(['name' => 'Member Index', 'guard_name' => 'api'], ['group_name' => 'Member Management Permissions']);

    $this->withToken($token)->getJson('/api/v1/roles')->assertOk();
    $this->withToken($token)->getJson('/api/v1/roles/list')->assertOk();
    $this->withToken($token)->getJson('/api/v1/permissions')->assertOk();
    $this->withToken($token)->getJson('/api/v1/permissions/list')->assertOk();
});

it('supports full CRUD on roles and permissions with proper permissions', function () {
    $user = actingAsWithPermissions([
        'Role Index', 'Role Create', 'Role Update', 'Role Delete',
        'Permission Index', 'Permission Create', 'Permission Update', 'Permission Delete',
    ]);
    $token = auth('api')->login($user);

    $permResp = $this->withToken($token)->postJson('/api/v1/permissions', [
        'name' => 'Test Perm',
        'group_name' => 'Test Group',
    ])->assertStatus(201);
    $permId = $permResp->json('data.id');
    // Only a permission you hold can be put on a role.
    $user->givePermissionTo(App\Models\Permission::findById($permId, 'api'));

    $this->withToken($token)->putJson("/api/v1/permissions/{$permId}", [
        'name' => 'Test Perm Updated',
        'group_name' => 'Test Group',
    ])->assertOk();

    $roleResp = $this->withToken($token)->postJson('/api/v1/roles', [
        'name' => 'Test Role',
        'permissions' => [$permId],
    ])->assertStatus(201);
    $roleId = $roleResp->json('data.id');

    $this->withToken($token)->putJson("/api/v1/roles/{$roleId}", [
        'name' => 'Test Role Updated',
    ])->assertOk();

    $this->withToken($token)->deleteJson("/api/v1/roles/{$roleId}")->assertOk();
    $this->withToken($token)->deleteJson("/api/v1/permissions/{$permId}")->assertOk();
});

<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** For installations that are not seeded again. */
return new class extends Migration
{
    private const PERMISSIONS = ['Set Automatic Loan Schedule', 'Set Manual Loan Schedule', 'Update Loan Due Dates'];

    public function up(): void
    {
        $role = Role::where(['name' => 'Super Admin', 'guard_name' => 'api'])->first();
        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Loan Management Permissions']);
            $role?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('guard_name', 'api')->whereIn('name', self::PERMISSIONS)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

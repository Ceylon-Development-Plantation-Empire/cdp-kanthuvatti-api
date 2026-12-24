<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** For installations that are not seeded again. The override goes only to the roles an administrator gives it to. */
return new class extends Migration
{
    private const PERMISSIONS = [
        'Loan Type Management Permissions' => ['Loan Type Index', 'Loan Type Create', 'Loan Type Update', 'Loan Type Toggle Status', 'Loan Type Delete'],
        'Loan Product Management Permissions' => ['Loan Product Index', 'Loan Product Create', 'Loan Product Update', 'Loan Product Toggle Status', 'Loan Product Delete'],
        'Loan Management Permissions' => ['Loan Product Default Override'],
    ];

    public function up(): void
    {
        $role = Role::where(['name' => 'Super Admin', 'guard_name' => 'api'])->first();
        foreach (self::PERMISSIONS as $group => $names) {
            foreach ($names as $name) {
                $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => $group]);
                if ($role && $name !== 'Loan Product Default Override') {
                    $role->givePermissionTo($permission);
                }
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('guard_name', 'api')->whereIn('name', array_merge(...array_values(self::PERMISSIONS)))->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

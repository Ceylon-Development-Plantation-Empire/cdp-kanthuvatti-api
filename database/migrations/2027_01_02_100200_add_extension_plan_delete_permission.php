<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** For installations that are not seeded again. */
return new class extends Migration
{
    private const PERMISSION = 'Extension Plan Delete';

    public function up(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => self::PERMISSION, 'guard_name' => 'api'], ['group_name' => 'Extension Plan Management Permissions']
        );
        Role::where(['name' => 'Super Admin', 'guard_name' => 'api'])->first()?->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('guard_name', 'api')->where('name', self::PERMISSION)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

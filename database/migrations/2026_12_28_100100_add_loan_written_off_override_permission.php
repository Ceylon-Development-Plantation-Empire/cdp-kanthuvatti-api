<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * The permission only. No role receives it here: an administrator gives it to the roles that should
 * have it, in the access screen. Running this again changes nothing.
 */
return new class extends Migration
{
    private const NAME = 'Loan Written Off Override';

    public function up(): void
    {
        Permission::firstOrCreate(['name' => self::NAME, 'guard_name' => 'api'], ['group_name' => 'Loan Management Permissions']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', self::NAME)->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

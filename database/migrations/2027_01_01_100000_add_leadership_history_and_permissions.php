<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    // New permission => the permission whose holders could already do this, so no role loses anything.
    private const PERMISSIONS = [
        'Member Group View Leader' => 'Member Group Index',
        'Member Group Leader History' => 'Member Group Index',
        'Member Group Assign Leader' => 'Member Group Change Leader',
        'Member Group Assign Vice Leader' => 'Member Group Change Leader',
        'Member Group Change Vice Leader' => 'Member Group Change Leader',
    ];

    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->foreignId('ended_by')->nullable()->after('changed_by')->constrained('users')->restrictOnDelete();
            $table->string('end_reason', 500)->nullable()->after('ended_by');
        });

        foreach (self::PERMISSIONS as $name => $from) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Member Group Management Permissions']);
            Role::where('guard_name', 'api')->where(fn ($q) => $q->where('name', 'Super Admin')
                ->orWhereHas('permissions', fn ($p) => $p->where('name', $from)))->get()->each->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ended_by');
            $table->dropColumn('end_reason');
        });
        Permission::where('guard_name', 'api')->whereIn('name', array_keys(self::PERMISSIONS))->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

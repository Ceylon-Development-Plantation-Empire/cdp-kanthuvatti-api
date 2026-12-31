<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Member Group Category → Member Group → Member. Additive only: existing groups keep no category. */
return new class extends Migration
{
    private const PERMISSIONS = [
        'Member Group Category Management Permissions' => [
            'Member Group Category Index', 'Member Group Category Create', 'Member Group Category Update',
            'Member Group Category Delete', 'Member Group Category Toggle Status',
        ],
        'Member Management Permissions' => ['Member Transfer'],
        'Member Group Report Management Permissions' => ['Member Group Report Index', 'Member Group Report Export'],
    ];

    public function up(): void
    {
        Schema::create('member_group_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 150)->unique();
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('min_members');
            $table->unsignedSmallInteger('max_members');
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
        Schema::table('member_groups', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('centre_id')->constrained('member_group_categories')->restrictOnDelete();
        });

        // For installations that are not seeded again.
        $role = Role::where(['name' => 'Super Admin', 'guard_name' => 'api'])->first();
        foreach (self::PERMISSIONS as $group => $names) {
            foreach ($names as $name) {
                $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => $group]);
                $role?->givePermissionTo($permission);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // A stored leadership list was seeded without the Vice Group Leader.
        foreach (DB::table('settings')->where('key', 'leadership.roles')->get() as $row) {
            $roles = json_decode($row->value, true);
            if (is_array($roles) && ! in_array('vice_leader', $roles, true)) {
                array_splice($roles, 1, 0, ['vice_leader']);
                DB::table('settings')->where('id', $row->id)->update(['value' => json_encode($roles)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('member_groups', fn (Blueprint $table) => $table->dropConstrainedForeignId('category_id'));
        Schema::dropIfExists('member_group_categories');
        Permission::where('guard_name', 'api')->whereIn('name', array_merge(...array_values(self::PERMISSIONS)))->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

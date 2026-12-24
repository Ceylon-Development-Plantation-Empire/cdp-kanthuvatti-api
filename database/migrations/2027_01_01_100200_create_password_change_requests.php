<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = [
        'Password Change Request Create', 'Password Change Request Index',
        'Password Change Request Approve', 'Password Change Request Reject',
    ];

    public function up(): void
    {
        Schema::create('password_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('password_hash')->nullable(); // cleared once decided
            $table->string('reason', 500)->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending')->index();
            $table->boolean('open_marker')->nullable(); // 1 while pending: one open request per user
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'open_marker']);
        });

        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Password Change Request Permissions']);
            // Everyone could change their own password until now, so every role may ask. Deciding is Super Admin's.
            Role::where('guard_name', 'api')->when($name !== self::PERMISSIONS[0], fn ($q) => $q->where('name', 'Super Admin'))
                ->get()->each->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('password_change_requests');
        Permission::where('guard_name', 'api')->whereIn('name', self::PERMISSIONS)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

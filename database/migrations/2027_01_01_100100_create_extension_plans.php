<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = ['Extension Plan Index', 'Extension Plan Create', 'Extension Plan Update', 'Extension Plan Toggle Status'];

    public function up(): void
    {
        Schema::create('extension_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->enum('used_for', ['individual', 'group', 'both']);
            $table->enum('frequency', ['weekly', 'fortnightly', 'monthly']);
            $table->unsignedSmallInteger('installments');
            $table->enum('basis', ['original', 'outstanding']);
            $table->enum('method', ['percentage', 'weekly']);
            $table->decimal('rate', 7, 4)->nullable();
            $table->decimal('weekly_amount', 14, 2)->nullable();
            $table->decimal('principal_each', 14, 2)->nullable(); // null: spread evenly
            $table->enum('missed_method', ['overdue', 'carry_forward', 'recalculate'])->nullable(); // null: the setting
            $table->json('loan_type_ids')->nullable(); // null: every type
            $table->json('loan_product_ids')->nullable(); // null: every product
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::table('loan_extensions', function (Blueprint $table) {
            // Null only on requests made before plans existed.
            $table->foreignId('extension_plan_id')->nullable()->after('loan_id')->constrained()->restrictOnDelete();
            $table->json('plan_snapshot')->nullable()->after('extension_plan_id');
        });

        $role = Role::where(['name' => 'Super Admin', 'guard_name' => 'api'])->first();
        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Extension Plan Management Permissions']);
            $role?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('extension_plans')->exists()) {
            throw new RuntimeException('Extension plans have been added; this migration cannot be rolled back.');
        }
        Schema::table('loan_extensions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('extension_plan_id');
            $table->dropColumn('plan_snapshot');
        });
        Schema::dropIfExists('extension_plans');
        Permission::where('guard_name', 'api')->whereIn('name', self::PERMISSIONS)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

<?php

use App\Support\SensitiveValue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only. The old plaintext employees.id_number column is kept (now nullable, no longer
 * written). Clearing it and renaming old ID-number usernames is a separate, deliberate step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('password');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('id_number')->nullable()->change();
            $table->text('id_number_enc')->nullable()->after('id_number');
            $table->char('id_number_hash', 64)->nullable()->unique()->after('id_number_enc');
            $table->char('id_number_last4', 4)->nullable()->after('id_number_hash');
        });

        DB::table('employees')->whereNotNull('id_number')->orderBy('id')->each(function (object $employee) {
            DB::table('employees')->where('id', $employee->id)->update([
                'id_number_enc' => SensitiveValue::encrypt($employee->id_number),
                'id_number_hash' => SensitiveValue::hash($employee->id_number),
                'id_number_last4' => SensitiveValue::last4($employee->id_number),
            ]);

            // Existing staff passwords were the ID number: force a change at next login.
            DB::table('users')->where('employee_id', $employee->id)->update(['must_change_password' => true]);
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['id_number_hash']);
            $table->dropColumn(['id_number_enc', 'id_number_hash', 'id_number_last4']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};

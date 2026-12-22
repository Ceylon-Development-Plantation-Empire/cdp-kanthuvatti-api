<?php

use App\Models\ApprovalLevel;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Support\SettingRegistry;
use Illuminate\Support\Facades\Schema;

it('migrates and seeds the kit, setup, plan, people and loan tables', function () {
    $this->seed();
    $this->seed(); // running it again adds nothing

    expect(Schema::getTableListing(Schema::getCurrentSchemaName(), false))->toHaveCount(58) // 57 before Phase 2, plus loan_eligibility_overrides
        ->and(Schema::hasColumns('employees', ['reporting_manager_id', 'id_number_enc', 'id_number_hash', 'id_number_last4']))->toBeTrue()
        ->and(Schema::hasColumns('users', ['must_change_password', 'failed_login_attempts', 'locked_until', 'token_version']))->toBeTrue()
        ->and(Schema::hasColumn('provinces', 'lgd_code'))->toBeTrue()
        ->and(Setting::count())->toBe(count(SettingRegistry::definitions()))
        ->and(ApprovalLevel::with('permission')->orderBy('applies_to')->orderBy('level_no')->get()->pluck('permission.name')->all())
        ->toBe(['Loan Approve Level 1', 'Loan Approve Level 2', 'Member Approve Level 1'])
        ->and(Permission::where('name', 'like', '%.%')->count())->toBe(0)
        ->and(User::where('username', 'devadmin')->first()->hasRole('Super Admin'))->toBeTrue();
});

it('makes the default admin password temporary', function () {
    $this->seed();

    $this->postJson('/api/v1/login', ['login' => 'devadmin', 'password' => 'password'])->assertOk();
    signIn(User::where('username', 'devadmin')->first());

    $this->getJson('/api/v1/countries')->assertForbidden()->assertJsonPath('code', 'password_change_required');
    $this->getJson('/api/v1/me')->assertOk();
});

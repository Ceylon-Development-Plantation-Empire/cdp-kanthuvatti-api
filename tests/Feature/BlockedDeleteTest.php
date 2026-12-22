<?php

use App\Models\Branch;
use App\Models\Country;
use App\Models\Employee;
use App\Models\User;

it('answers 422 when a kit delete is refused by a reference, and deletes nothing', function () {
    $place = makePlace();
    $admin = actingAsWithPermissions(['Country Delete', 'Branch Delete', 'User Delete'], 'Super Admin');

    $this->deleteJson("/api/v1/branches/{$place['branch']->id}")->assertStatus(422)
        ->assertJsonPath('message', 'This record is used by centres and cannot be deleted.');
    $this->deleteJson("/api/v1/countries/{$place['branch']->province->country_id}")->assertStatus(422);
    expect(Branch::count())->toBe(1)->and(Country::count())->toBe(2);

    // The kit deletes the user and then the employee: neither may go.
    $department = App\Models\Department::create(['name' => 'Field', 'code' => 'FLD']);
    $designation = App\Models\Designation::create(['name' => 'Officer', 'code' => 'OFR', 'department_id' => $department->id, 'level' => 'entry']);
    $employee = Employee::create([
        'f_name' => 'F', 'l_name' => 'O', 'full_name' => 'Field Officer', 'name_with_initials' => 'F O', 'employee_code' => 'E1',
        'branch_id' => $place['branch']->id, 'designation_id' => $designation->id, 'employee_type' => 'permanent', 'id_type' => 'other',
        'date_of_birth' => '1990-01-01', 'email' => 'officer@example.com', 'phone_primary' => '9000000009',
    ]);
    $officer = User::factory()->create(['employee_id' => $employee->id]);
    $place['centre']->update(['field_officer_id' => $employee->id]);
    $this->deleteJson("/api/v1/users/{$officer->id}")->assertStatus(422);
    expect(User::find($officer->id))->not->toBeNull()->and(Employee::find($employee->id))->not->toBeNull();

    $place['centre']->update(['field_officer_id' => null]);
    $this->deleteJson("/api/v1/users/{$officer->id}")->assertOk();
});

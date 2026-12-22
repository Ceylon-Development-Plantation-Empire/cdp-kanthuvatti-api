<?php

use App\Mail\StaffWelcomeMail;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Support\Verhoeff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Tester', 'guard_name' => 'api']);
    actingAsWithPermissions(['User Index', 'User Create', 'User Update']);
    $department = Department::create(['name' => 'Ops', 'code' => 'OPS']);
    $this->aadhaar = Verhoeff::generate('29999999999');
    $this->payload = [
        'user_type' => 'staff', 'name' => 'Field Officer', 'email' => 'fo@example.test', 'role' => 'Tester',
        'employee_code' => 'EMP001', 'id_number' => $this->aadhaar,
        'designation_id' => Designation::create(['name' => 'FO', 'code' => 'FO', 'department_id' => $department->id, 'level' => 1])->id,
    ];
});

function sentPassword(): string
{
    $password = null;
    Mail::assertSent(StaffWelcomeMail::class, function (StaffWelcomeMail $mail) use (&$password) {
        $password = $mail->data['password'];

        return str_contains($mail->render(), $password);
    });

    return $password;
}

/** Everything written to the database outside the encrypted column. */
function storedText(): string
{
    return json_encode([DB::table('users')->get(), DB::table('employees')->get(), DB::table('activity_logs')->get()]);
}

it('stores the Aadhaar only protected', function () {
    $response = $this->postJson('/api/v1/users', $this->payload)->assertCreated();

    $employee = Employee::where('employee_code', 'EMP001')->first();
    expect($employee->id_number)->toBeNull()
        ->and($employee->id_number_hash)->toHaveLength(64)
        ->and($employee->id_number_last4)->toBe(substr($this->aadhaar, -4))
        ->and($employee->id_number_enc)->not->toContain($this->aadhaar)
        ->and(storedText())->not->toContain($this->aadhaar)
        ->and($response->getContent())->not->toContain($this->aadhaar)->not->toContain('id_number_enc')->not->toContain('id_number_hash');
    expect($this->getJson('/api/v1/users/'.$response->json('data.id'))->getContent())->not->toContain('id_number_hash');

    $this->postJson('/api/v1/users', ['email' => 'two@example.test', 'employee_code' => 'EMP002'] + $this->payload)
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'id_number');
    $this->postJson('/api/v1/users', ['email' => 'bad@example.test', 'employee_code' => 'EMP003', 'id_number' => '123456789012'] + $this->payload)->assertStatus(422);
});

it('uses the employee code as the username', function () {
    $this->postJson('/api/v1/users', ['username' => $this->aadhaar] + $this->payload)->assertCreated()->assertJsonPath('data.username', 'EMP001');
});

it('mails a random temporary password that must be changed', function () {
    $id = $this->postJson('/api/v1/users', $this->payload)->assertCreated()->json('data.id');

    $password = sentPassword();
    $user = User::find($id);
    expect($password)->toHaveLength(16)->not->toBe($this->aadhaar)
        ->and(Hash::check($password, $user->password))->toBeTrue()
        ->and((bool) $user->must_change_password)->toBeTrue();
});

it('keeps the Aadhaar and the password out of the activity log', function () {
    $id = $this->postJson('/api/v1/users', $this->payload)->assertCreated()->json('data.id');
    $password = sentPassword();
    $second = Verhoeff::generate('38888888888');
    $this->putJson("/api/v1/users/{$id}", ['id_number' => $second, 'password' => 'Temp#1234', 'employee_code' => 'EMP009'])->assertOk()
        ->assertJsonPath('data.username', 'EMP009');

    $log = json_encode(ActivityLog::all());
    expect($log)->not->toContain($this->aadhaar)->not->toContain($second)->not->toContain($password)->not->toContain('Temp#1234')
        ->and(storedText())->not->toContain($second)
        ->and(Employee::first()->id_number_last4)->toBe(substr($second, -4))
        ->and(User::find($id)->token_version)->toBe(1);
});

it('shows the number only with its own permission, and logs the view without it', function () {
    $id = $this->postJson('/api/v1/users', $this->payload)->assertCreated()->json('data.id');
    $this->getJson("/api/v1/users/{$id}/id-number")->assertForbidden();

    actingAsWithPermissions(['User View ID Number'], 'Viewer');
    $this->getJson("/api/v1/users/{$id}/id-number")->assertOk()->assertJsonPath('data.id_number', $this->aadhaar);
    expect(json_encode(ActivityLog::all()))->toContain('VIEW_ID_NUMBER')->not->toContain($this->aadhaar);
});

it('leaves admin users to the kit but takes no ID number from them', function () {
    $this->user = actingAsWithPermissions(['User Create'], 'Super Admin');
    $admin = ['user_type' => 'admin', 'name' => 'Boss', 'username' => 'boss', 'password' => 'Str0ng#pass', 'role' => 'Tester'];

    $this->postJson('/api/v1/users', $admin + ['id_number' => $this->aadhaar])->assertStatus(422);
    $this->postJson('/api/v1/users', $admin)->assertCreated()->assertJsonPath('data.username', 'boss');
});

it('refuses users without permission', function () {
    actingAsWithPermissions([], 'Nobody');
    $this->postJson('/api/v1/users', $this->payload)->assertForbidden();
    $this->getJson('/api/v1/users')->assertForbidden();
});

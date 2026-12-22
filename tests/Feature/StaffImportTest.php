<?php

use App\Models\Employee;
use Illuminate\Http\UploadedFile;

it('refuses to import employees and leaves other imports to the kit', function () {
    actingAsWithPermissions(['Bulk Import']);
    $csv = fn () => UploadedFile::fake()->createWithContent('rows.csv', "employee_code,id_number\nE1,999900001111\n");

    $this->post('/api/v1/import/employees', ['file' => $csv()], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('message', 'Staff cannot be imported. Create them through /users.');
    expect(Employee::count())->toBe(0);

    $countries = UploadedFile::fake()->createWithContent('countries.csv', "name,code\nIndia,IN\n");
    $this->post('/api/v1/import/countries', ['file' => $countries], ['Accept' => 'application/json'])->assertOk();

    actingAsWithPermissions([], 'Nobody');
    $this->post('/api/v1/import/employees', ['file' => $csv()], ['Accept' => 'application/json'])->assertForbidden();
});

<?php

use Illuminate\Support\Facades\Route;

it('answers every list route for a user with the module Index permission', function () {
    $modules = [
        'approval-levels' => 'Approval Level', 'branches' => 'Branch', 'centres' => 'Centre', 'countries' => 'Country', 'custom-fields' => 'Custom Field', 'departments' => 'Department',
        'designations' => 'Designation', 'document-types' => 'Document Type', 'groups' => 'Group',
        'member-groups' => 'Member Group', 'members' => 'Member', 'permissions' => 'Permission', 'provinces' => 'Province', 'regions' => 'Region', 'repayment-plans' => 'Repayment Plan', 'roles' => 'Role',
        'territories' => 'Territory', 'zonals' => 'Zonal',
    ];
    actingAsWithPermissions(array_values(array_map(fn ($m) => "$m Index", $modules)));

    $routes = collect(Route::getRoutes())->map->uri()
        ->filter(fn (string $uri) => str_starts_with($uri, 'api/v1/') && preg_match('#/list/?$#', $uri))->values();
    $results = $routes->mapWithKeys(fn (string $uri) => [$uri => $this->getJson("/$uri")->status()]);

    // A new list route must be added to the map above.
    expect($routes->map(fn (string $uri) => explode('/', $uri)[2])->sort()->values()->all())->toBe(array_keys($modules))
        ->and($results->reject(fn (int $status) => $status === 200)->all())->toBe([]);
});

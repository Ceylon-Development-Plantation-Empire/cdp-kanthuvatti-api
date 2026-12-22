<?php

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

it('answers 403 on every route to a user with no permissions', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    actingAsWithPermissions([]);

    // The routes are read from the router, so a new one is covered as soon as it exists.
    $results = [];
    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();
        if (! str_starts_with($uri, 'api/v1/') || preg_match('#^api/v1/(login|logout|me|options|change-password)$#', $uri)
            // A scanned code answers 404, not 403, to someone not allowed (ScanTest): a code must tell nothing.
            || $uri === 'api/v1/documents/scan/{code}') {
            continue;
        }
        $method = $route->methods()[0];
        $results["$method $uri"] = $this->json($method, '/'.preg_replace('/\{[^}]+\}/', '999999', $uri))->status();
    }

    expect(count($results))->toBeGreaterThan(100)
        ->and(array_filter($results, fn (int $status) => $status !== 403))->toBe([]);
});

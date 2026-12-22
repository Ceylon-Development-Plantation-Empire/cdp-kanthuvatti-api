<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

// Not wrapped in a transaction: the processes must really see and lock each other's rows.
uses(Tests\TestCase::class);

it('never gives two processes the same number', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);
    $branch = makeBranch('CN1')->id;

    $results = Process::pool(function ($pool) use ($branch) {
        foreach (range(1, 5) as $i) {
            $pool->path(base_path())->timeout(60)->command([PHP_BINARY, 'tests/Concurrency/take.php', (string) $branch]);
        }
    })->start()->wait();

    $numbers = $results->collect()->flatMap(function ($result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output());

        return preg_split('/\R/', trim($result->output()));
    });

    expect($numbers)->toHaveCount(75)
        ->and($numbers->unique())->toHaveCount(75)
        ->and($numbers->first())->toStartWith('L-CN1-')
        ->and((int) DB::table('number_sequences')->value('last_value'))->toBe(75);

    Artisan::call('migrate:fresh', ['--force' => true]); // leave nothing behind for the other suites
});

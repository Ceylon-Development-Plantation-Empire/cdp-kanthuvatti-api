<?php

use App\Models\Loan;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\CdpRepaymentPlanSeeder;

// Not wrapped in a transaction: the processes must really see and lock each other's rows.
uses(Tests\TestCase::class);

it('lets only one of several simultaneous requests open a loan for the same member', function () {
    expect(DB::connection()->getDatabaseName())->toBe('kanthuvatti_pest'); // this process, before anything is written
    Artisan::call('migrate:fresh', ['--force' => true]);
    $place = makePlace();
    test()->seed(CdpRepaymentPlanSeeder::class);
    $user = User::factory()->create();
    signIn($user);
    $member = activeMember($place);
    $plan = App\Models\RepaymentPlan::where('code', 'CDP-40W')->firstOrFail();

    $results = Process::pool(function ($pool) use ($member, $plan, $user) {
        foreach (range(1, 6) as $i) {
            $pool->path(base_path())->timeout(120)->env(['DB_DATABASE' => 'kanthuvatti_pest', 'APP_ENV' => 'testing'])
                ->command([PHP_BINARY, 'tests/Concurrency/create_loan.php', (string) $member->id, (string) $plan->id, (string) $user->id]);
        }
    })->start()->wait();

    $lines = $results->collect()->map(function ($result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
        $out = preg_split('/\R/', trim($result->output()));
        expect($out[0])->toBe('DB:kanthuvatti_pest'); // each worker proved its own database

        return $out[1];
    });

    expect($lines->filter(fn ($l) => str_starts_with($l, 'CREATED:')))->toHaveCount(1)
        ->and($lines->filter(fn ($l) => str_starts_with($l, 'REFUSED:')))->toHaveCount(5)
        ->and(Loan::where('member_id', $member->id)->count())->toBe(1)
        ->and(DB::table('loans')->whereNotNull('open_marker')->where('member_id', $member->id)->count())->toBe(1);

    Artisan::call('migrate:fresh', ['--force' => true]); // leave nothing behind for the other suites
});

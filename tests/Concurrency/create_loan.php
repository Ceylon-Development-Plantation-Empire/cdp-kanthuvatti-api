<?php

// One competing process: tries to open a loan for the member it is given, and prints what happened.
// Before the application starts, the process must have been told to use the Pest database; otherwise it stops.
if (getenv('DB_DATABASE') !== 'kanthuvatti_pest') {
    fwrite(STDERR, 'Refusing to run: DB_DATABASE is not kanthuvatti_pest.'.PHP_EOL);
    exit(3);
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$database = Illuminate\Support\Facades\DB::connection()->getDatabaseName();
if ($database !== 'kanthuvatti_pest') {
    fwrite(STDERR, "Refusing to run: connected to {$database}.".PHP_EOL);
    exit(3);
}
echo "DB:{$database}", PHP_EOL;

[, $memberId, $planId, $userId] = $argv;
// Every process starts together, at the next whole tenth of a second, so their transactions really overlap.
$start = ceil(microtime(true) * 10) / 10 + 0.3;
while (microtime(true) < $start) {
    usleep(500);
}

try {
    $loan = app(App\Services\LoanService::class)->create([
        'member_id' => (int) $memberId, 'repayment_plan_id' => (int) $planId, 'principal' => '30000',
        'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
    ], App\Models\User::findOrFail((int) $userId));
    echo "CREATED:{$loan->id}", PHP_EOL;
} catch (App\Exceptions\RuleException $e) {
    echo 'REFUSED:rule:'.$e->getMessage(), PHP_EOL;
} catch (Illuminate\Database\QueryException $e) {
    echo 'REFUSED:database:'.($e->errorInfo[1] ?? ''), PHP_EOL;
}

<?php

// One competing process of the written-off tests. It does one thing, together with the others, and prints what happened.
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

[, $action, $userId] = $argv;
$args = array_slice($argv, 3);
$user = App\Models\User::findOrFail((int) $userId);
auth('api')->setUser($user);

// Every process starts together, at the next whole tenth of a second, so their transactions really overlap.
$start = ceil(microtime(true) * 10) / 10 + 0.3;
while (microtime(true) < $start) {
    usleep(500);
}

try {
    switch ($action) {
        case 'create':
            [$memberId, $planId] = $args;
            $loan = app(App\Services\LoanService::class)->create([
                'member_id' => (int) $memberId, 'repayment_plan_id' => (int) $planId, 'principal' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
            ], $user);
            echo "CREATED:{$loan->id}", PHP_EOL;
            break;
        case 'deactivate':
            $response = app(App\Http\Controllers\V1\MemberController::class)->toggleStatus($args[0]);
            echo ($response->getStatusCode() === 200 ? 'DONE' : 'REFUSED:rule:'.$response->getStatusCode().':'.($response->getData()->message ?? '')), PHP_EOL;
            break;
        case 'close_group':
            $response = app(App\Http\Controllers\V1\MemberGroupController::class)->toggleStatus($args[0]);
            echo ($response->getStatusCode() === 200 ? 'DONE' : 'REFUSED:rule:'.$response->getStatusCode().':'.($response->getData()->message ?? '')), PHP_EOL;
            break;
        case 'grant':
            Illuminate\Support\Facades\DB::transaction(fn () => app(App\Services\LoanEligibility::class)->grant(App\Models\Loan::findOrFail((int) $args[0]), $user, 'Race'));
            echo 'GRANTED', PHP_EOL;
            break;
        case 'submit':
            app(App\Services\LoanCycle::class)->submit(App\Models\Loan::findOrFail((int) $args[0]), $user);
            echo 'SUBMITTED', PHP_EOL;
            break;
        case 'reverse':
            app(App\Services\PaymentService::class)->reverse(App\Models\LoanPayment::findOrFail((int) $args[0]), 'Race', $user);
            echo 'REVERSED', PHP_EOL;
            break;
        case 'group_submit':
            $groupLoan = App\Models\GroupLoan::findOrFail((int) $args[0]);
            $cycle = app(App\Services\LoanCycle::class);
            app(App\Services\GroupLoanService::class)->each($groupLoan, $user, fn (App\Models\Loan $loan) => $cycle->submit($loan, $user));
            echo 'GROUP_SUBMITTED', PHP_EOL;
            break;
        case 'send_back':
            app(App\Services\CollectionSheetService::class)->sendBack(App\Models\CollectionSheet::findOrFail((int) $args[0]), 'Race', $user);
            echo 'SENT_BACK', PHP_EOL;
            break;
        case 'send_back_deadlock_once':
            // The database kills the transaction once, after the first reversal was written: the send-back must start again whole.
            $hits = 0;
            App\Models\LoanPayment::creating(function (App\Models\LoanPayment $payment) use (&$hits) {
                if ($payment->payment_type === 'reversal' && ++$hits === 2) {
                    throw new Illuminate\Database\QueryException('mysql', 'insert into loan_payments', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001));
                }
            });
            app(App\Services\CollectionSheetService::class)->sendBack(App\Models\CollectionSheet::findOrFail((int) $args[0]), 'Race', $user);
            echo 'SENT_BACK_AFTER_RETRY:', $hits, PHP_EOL;
            break;
        case 'writeoff':
            app(App\Services\LoanServicing::class)->writeOff(App\Models\Loan::findOrFail((int) $args[0]), 'Race', $user);
            echo 'WRITTEN_OFF', PHP_EOL;
            break;
        case 'group_loan':
            [$groupId, $planId, $members] = $args;
            $groupLoan = app(App\Services\GroupLoanService::class)->create([
                'member_group_id' => (int) $groupId, 'member_ids' => array_map('intval', explode(',', $members)), 'repayment_plan_id' => (int) $planId,
                'amount_per_member' => '30000', 'loan_date' => '2026-12-14', 'purpose' => 'Dairy',
            ], $user);
            echo "CREATED:{$groupLoan->id}", PHP_EOL;
            break;
    }
} catch (App\Exceptions\RuleException $e) {
    echo 'REFUSED:rule:'.$e->getMessage(), PHP_EOL;
} catch (Illuminate\Database\QueryException $e) {
    echo 'REFUSED:database:'.($e->errorInfo[1] ?? ''), PHP_EOL;
}

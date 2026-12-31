<?php

namespace App\Console\Commands;

use App\Services\ExtensionCycle;
use App\Services\LoanCycle;
use App\Services\MemberCycle;
use Illuminate\Console\Command;

/** Scheduled daily by KanthuvattiServiceProvider. */
class AutoRejectHeld extends Command
{
    protected $signature = 'workflow:auto-reject';

    protected $description = 'Reject members and loans left on hold past the reopen window';

    public function handle(MemberCycle $members, LoanCycle $loans, ExtensionCycle $extensions): int
    {
        $this->info("Rejected {$members->autoReject()} held members and {$loans->autoReject()} held loans.");
        $this->info("Rejected {$extensions->autoReject()} held extension requests.");

        return self::SUCCESS;
    }
}

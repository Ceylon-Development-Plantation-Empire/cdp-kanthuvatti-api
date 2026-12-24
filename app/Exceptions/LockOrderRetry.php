<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A reversal or write-off found, after locking the written-off loan, an approval for a loan it had not locked first.
 * Taking that loan's lock now would be the wrong way round, so the transaction is rolled back and run again with
 * the full list of loans to lock first. Never shown to a user: the caller retries, a few times at most.
 */
class LockOrderRetry extends RuntimeException
{
    /** @param  list<int>  $loanIds  every loan that has to be locked before the written-off loan */
    public function __construct(public readonly array $loanIds)
    {
        parent::__construct('A loan with an approval had to be locked before the written-off loan.');
    }
}

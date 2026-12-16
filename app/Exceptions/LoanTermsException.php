<?php

namespace App\Exceptions;

use RuntimeException;

/** Terms a plan does not allow. 422, or 403 for a rate the user may not give. */
class LoanTermsException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field, public readonly int $status = 422, public readonly array $replace = [])
    {
        parent::__construct($message);
    }
}

<?php

namespace App\Http\Requests;

class UpdateLoanRequest extends CreateLoanRequest
{
    protected function creating(): bool
    {
        return false;
    }
}

<?php

namespace App\Http\Requests;

class UpdateCentreRequest extends CreateCentreRequest
{
    protected function creating(): bool
    {
        return false;
    }
}

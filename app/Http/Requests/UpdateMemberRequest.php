<?php

namespace App\Http\Requests;

class UpdateMemberRequest extends CreateMemberRequest
{
    protected function creating(): bool
    {
        return false;
    }
}

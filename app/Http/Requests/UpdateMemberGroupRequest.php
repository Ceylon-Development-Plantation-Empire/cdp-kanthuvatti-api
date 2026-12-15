<?php

namespace App\Http\Requests;

class UpdateMemberGroupRequest extends CreateMemberGroupRequest
{
    protected function creating(): bool
    {
        return false;
    }
}

<?php

namespace App\Http\Requests;

/** The same password rules as the direct change, plus why. */
class CreatePasswordChangeRequest extends ChangePasswordRequest
{
    public function rules(): array
    {
        return parent::rules() + ['reason' => ['nullable', 'string', 'max:500']];
    }
}

<?php

namespace App\Http\Requests;

/** The reason itself is checked by LoanEligibility, which answers a blank one with its own message. */
class WrittenOffOverrideRequest extends KitFormRequest
{
    public function rules(): array
    {
        return ['reason' => ['nullable', 'string', 'max:500']];
    }
}

<?php

namespace App\Http\Requests;

class CloseLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'amount' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}

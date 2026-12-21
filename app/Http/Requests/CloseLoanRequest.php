<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
class CloseLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'amount' => ['nullable', 'decimal:0,2', new WholeRupees, 'min:0', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}

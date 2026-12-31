<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
class CalculatePlanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'principal' => ['required', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'loan_date' => ['nullable', 'date_format:Y-m-d'],
            // Pricing belongs to the plan: nobody enters a rate or a fee on a loan.
            'interest_rate' => ['prohibited'],
            'fee_rate' => ['prohibited'],
            'rate_reason' => ['prohibited'],
        ];
    }
}

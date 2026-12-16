<?php

namespace App\Http\Requests;

class CalculatePlanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'principal' => ['required', 'decimal:0,2', 'gt:0', 'max:999999999999'],
            'loan_date' => ['nullable', 'date_format:Y-m-d'],
            'interest_rate' => ['nullable', 'decimal:0,4', 'min:0', 'max:999'],
            'fee_rate' => ['nullable', 'decimal:0,4', 'min:0', 'max:999'],
            'rate_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}

<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
class PreviewLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'repayment_plan_id' => ['required', 'integer', 'exists:repayment_plans,id'],
            'principal' => ['required', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'loan_date' => ['required', 'date_format:Y-m-d'],
        ] + CreateLoanRequest::shared();
    }
}

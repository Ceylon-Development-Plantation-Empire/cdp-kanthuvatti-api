<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
class PreviewGroupLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'member_group_id' => ['required', 'integer', 'exists:member_groups,id'],
            'member_ids' => ['required', 'array', 'min:1', 'max:200'],
            'member_ids.*' => ['integer', 'distinct', 'exists:members,id'],
            'repayment_plan_id' => ['required', 'integer', 'exists:repayment_plans,id'],
            'amount_per_member' => ['required', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'loan_date' => ['required', 'date_format:Y-m-d'],
        ] + CreateLoanRequest::shared();
    }
}

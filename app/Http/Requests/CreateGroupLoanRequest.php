<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
use App\Services\CustomValues;
use Illuminate\Validation\Validator;

class CreateGroupLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        $shared = ($this->input('structure') === 'shared');

        return [
            'member_group_id' => ['required', 'integer', 'exists:member_groups,id'],
            'member_ids' => ['required', 'array', 'min:1', 'max:200'],
            'member_ids.*' => ['integer', 'distinct', 'exists:members,id'],
            'repayment_plan_id' => ['required', 'integer', 'exists:repayment_plans,id'],
            // separate: one amount for every member. shared: each member's fixed share is typed.
            'structure' => ['sometimes', 'in:separate,shared'],
            'amount_per_member' => $shared ? ['prohibited'] : ['required', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'shares' => $shared ? ['required', 'array'] : ['prohibited'],
            'shares.*.member_id' => ['required', 'integer', 'distinct'],
            'shares.*.amount' => ['required', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'loan_date' => ['required', 'date_format:Y-m-d'],
            'purpose' => ['required', 'string', 'max:500'],
        ] + CreateLoanRequest::schedule() + CreateLoanRequest::shared();
    }

    public function withValidator(Validator $validator): void
    {
        // The same answers go on every member loan.
        $validator->after(function (Validator $v) {
            foreach (app(CustomValues::class)->errors('loan', $this->input('custom_fields'), true) as $field => $messages) {
                foreach ($messages as $message) {
                    $v->errors()->add($field, $message);
                }
            }
        });
    }
}

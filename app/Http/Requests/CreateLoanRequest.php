<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
use App\Services\CustomValues;
use Illuminate\Validation\Validator;

class CreateLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        $required = $this->creating() ? 'required' : 'sometimes';

        return [
            'member_id' => $this->creating() ? ['required', 'integer', 'exists:members,id'] : ['prohibited'],
            'repayment_plan_id' => [$required, 'integer', 'exists:repayment_plans,id'],
            'principal' => [$required, 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'loan_date' => [$required, 'date_format:Y-m-d'],
            'purpose' => [$required, 'string', 'max:500'],
            // The written-off exception is approved on its own endpoint once a loan exists, never by editing the loan.
        ] + ($this->creating() ? self::schedule() : []) + ($this->creating() ? [] : ['written_off_override' => ['prohibited'], 'written_off_override_reason' => ['prohibited']])
            + self::shared() + ['status' => ['prohibited']];
    }

    /** Due dates may be chosen with the loan, or saved later. */
    public static function schedule(): array
    {
        return [
            'schedule' => ['nullable', 'array'],
            'schedule.method' => ['required_with:schedule', 'in:automatic,manual'],
            'schedule.first_due_date' => ['nullable', 'required_if:schedule.method,automatic', 'date_format:Y-m-d'],
            'schedule.due_dates' => ['nullable', 'required_if:schedule.method,manual', 'array', 'max:600'],
            'schedule.due_dates.*' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /** The fields a single loan and a group loan ask for alike. */
    public static function shared(): array
    {
        return [
            // Pricing belongs to the plan: nobody enters a rate or a fee on a loan.
            'interest_rate' => ['prohibited'],
            'fee_rate' => ['prohibited'],
            'rate_reason' => ['prohibited'],
            'loan_product_id' => ['nullable', 'integer', 'exists:loan_products,id'],
            'override_reason' => ['nullable', 'string', 'max:500'], // why the product's default plan was not used
            // For someone who holds the override permission: approve the written-off exception together with the loan.
            'written_off_override' => ['sometimes', 'boolean'],
            'written_off_override_reason' => ['nullable', 'string', 'max:500'],
            'place' => ['nullable', 'string', 'max:150'],
            'witnesses' => ['nullable', 'array', 'max:20'], // loan.witnesses_min and _max are checked on submit
            'witnesses.*.name' => ['required', 'string', 'max:150'],
            'witnesses.*.phone' => ['nullable', 'string', 'max:20'],
            'witnesses.*.address' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach (app(CustomValues::class)->errors('loan', $this->input('custom_fields'), $this->creating()) as $field => $messages) {
                foreach ($messages as $message) {
                    $v->errors()->add($field, $message);
                }
            }
        });
    }

    protected function creating(): bool
    {
        return true;
    }
}

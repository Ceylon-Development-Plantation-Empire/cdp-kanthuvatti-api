<?php

namespace App\Http\Requests;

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
            'principal' => [$required, 'decimal:0,2', 'gt:0', 'max:999999999999'],
            'loan_date' => [$required, 'date_format:Y-m-d'],
            'purpose' => [$required, 'string', 'max:500'],
        ] + self::shared() + ['status' => ['prohibited']];
    }

    /** The fields a single loan and a group loan ask for alike. */
    public static function shared(): array
    {
        return [
            'interest_rate' => ['nullable', 'decimal:0,4', 'min:0', 'max:999'],
            'fee_rate' => ['nullable', 'decimal:0,4', 'min:0', 'max:999'],
            'rate_reason' => ['nullable', 'string', 'max:500'],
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

<?php

namespace App\Http\Requests;

/**
 * A plan still being typed: the same checks on the terms and stages as when it is saved. The fee is not checked here,
 * so a missing or wrong fee never hides the principal and interest; the server says what is wrong with it in the result.
 */
class PreviewRepaymentPlanRequest extends CreateRepaymentPlanRequest
{
    public function rules(): array
    {
        $rules = array_diff_key(parent::rules(), array_flip(['code', 'name', 'description', 'loan_type', 'min_amount', 'max_amount',
            'amount_increment', 'effective_from', 'effective_to', 'status', 'is_active', 'version',
            'fee_type', 'fee_rate_default', 'fee_rate_min', 'fee_rate_max', 'fee_amount', 'fee_min_amount', 'fee_max_amount', 'gst_treatment', 'gst_rate']));
        $rules['stages.*.name'] = ['nullable', 'string', 'max:60'];

        return $rules + [
            'fee_type' => ['nullable', 'in:percentage,fixed'],
            'fee_rate_default' => ['nullable', 'numeric'],
            'fee_amount' => ['nullable', 'numeric'],
            'gst_treatment' => ['nullable', 'in:DISABLED,ADDED_ON_TOP,INCLUDED'],
            'gst_rate' => ['nullable', 'numeric'],
            'principals' => ['required', 'array', 'min:1', 'max:5'],
            'principals.*' => ['required', 'decimal:0,2', 'gt:0', 'max:999999999999'],
        ];
    }
}

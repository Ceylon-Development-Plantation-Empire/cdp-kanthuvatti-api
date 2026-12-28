<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;

/** Sample figures for a plan, with the same limits as saving one. */
class PreviewExtensionPlanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'installment_count' => ['required', 'integer', 'between:1,600'],
            // A fixed weekly amount needs weekly instalments.
            'repayment_frequency' => ['required', $this->input('interest_method') === 'weekly' ? 'in:weekly' : 'in:weekly,fortnightly,monthly'],
            'interest_basis' => ['required', 'in:original,outstanding'],
            'interest_method' => ['required', 'in:percentage,weekly'],
            'interest_rate' => ['exclude_unless:interest_method,percentage', 'required', 'decimal:0,4', 'between:0,100'],
            'weekly_amount' => ['exclude_unless:interest_method,weekly', 'required', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'missed_payment_method' => ['nullable', 'in:overdue,carry_forward,recalculate'],
            'original_principal' => ['required', 'decimal:0,2', 'gt:0', 'max:999999999999'],
            'outstanding_principal' => ['required', 'decimal:0,2', 'gte:0', 'max:999999999999'],
            'principal_each' => ['nullable', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'rounding_unit' => ['nullable', 'decimal:0,2', 'gt:0', 'max:99.99'],
        ];
    }
}

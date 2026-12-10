<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreLoanProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'unique:loan_products,code'],
            'name_en' => ['required', 'string'],
            'name_ta' => ['nullable', 'string'],
            'loan_type' => ['required', 'in:group,individual'],
            'interest_type' => ['required', 'in:percentage,flat_amount'],
            'interest_rate' => ['nullable', 'numeric', 'between:0,99.9999'],
            'installment_pattern' => ['required', 'in:equal,stepped'],
            'default_repayment_frequency' => ['nullable', 'in:weekly,fortnightly,monthly'],
            'default_first_due_after_days' => ['nullable', 'integer', 'min:1'],
            'default_tenure_periods' => ['nullable', 'integer', 'min:1'],
            'restrict_tenures' => ['boolean'],
            'allowed_tenures' => ['nullable', 'array'],
            'min_amount' => ['required', 'numeric', 'min:0'],
            'max_amount' => ['required', 'numeric', 'min:0'],
            'amount_step' => ['nullable', 'numeric', 'min:0'],
            'rounding_unit' => ['required', 'numeric', 'min:0'],
            'rounding_mode' => ['required', 'in:nearest,up,down'],
            'requires_joint_liability' => ['boolean'],
            'min_co_signers' => ['required', 'integer', 'min:1'],
            'allowed_gender_policies' => ['nullable', 'array'],
            'allowed_genders' => ['nullable', 'array'],
            'required_signed_documents' => ['nullable', 'array'],
            'is_active' => ['boolean'],
            'version' => ['integer', 'min:1'],
        ];
    }
}

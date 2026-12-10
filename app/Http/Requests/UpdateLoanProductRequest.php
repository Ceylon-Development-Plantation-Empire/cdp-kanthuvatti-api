<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLoanProductRequest extends FormRequest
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
            'code' => ['sometimes', 'required', 'string', 'unique:loan_products,code,'.$this->route('product')],
            'name_en' => ['sometimes', 'required', 'string'],
            'name_ta' => ['sometimes', 'nullable', 'string'],
            'loan_type' => ['sometimes', 'in:group,individual'],
            'interest_type' => ['sometimes', 'in:percentage,flat_amount'],
            'interest_rate' => ['sometimes', 'nullable', 'numeric', 'between:0,99.9999'],
            'installment_pattern' => ['sometimes', 'in:equal,stepped'],
            'default_repayment_frequency' => ['sometimes', 'nullable', 'in:weekly,fortnightly,monthly'],
            'default_first_due_after_days' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'default_tenure_periods' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'restrict_tenures' => ['sometimes', 'boolean'],
            'allowed_tenures' => ['sometimes', 'nullable', 'array'],
            'min_amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'max_amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'amount_step' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'rounding_unit' => ['sometimes', 'required', 'numeric', 'min:0'],
            'rounding_mode' => ['sometimes', 'required', 'in:nearest,up,down'],
            'requires_joint_liability' => ['sometimes', 'boolean'],
            'min_co_signers' => ['sometimes', 'required', 'integer', 'min:1'],
            'allowed_gender_policies' => ['sometimes', 'nullable', 'array'],
            'allowed_genders' => ['sometimes', 'nullable', 'array'],
            'required_signed_documents' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'version' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}

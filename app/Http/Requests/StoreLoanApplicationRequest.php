<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreLoanApplicationRequest extends FormRequest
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
     * @return array<string, array|string>
     */
    public function rules(): array
    {
        return [
            'member_id' => ['required', 'exists:members,id'],
            'product_id' => ['required', 'exists:loan_products,id'],
            'principal' => ['required', 'numeric', 'min:1'],
            'purpose_category' => ['sometimes', 'string'],
            'purpose_text' => ['sometimes', 'nullable', 'string'],
        ];
    }
}

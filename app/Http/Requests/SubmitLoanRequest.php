<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitLoanRequest extends FormRequest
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
            'photos' => ['sometimes', 'array'],
            'photos.*' => ['sometimes', 'file', 'mimes:pdf,jpg,png', 'max:10000'],
            'aadhaar_attachment' => ['sometimes', 'file', 'mimes:pdf,jpg,png', 'max:10000'],
            'co_signer_present' => ['sometimes', 'boolean'],
            'joint_liability_pledge_signed' => ['sometimes', 'boolean'],
        ];
    }
}

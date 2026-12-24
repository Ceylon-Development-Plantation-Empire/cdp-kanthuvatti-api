<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class SaveLoanTypeRequest extends KitFormRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $id = $this->route('loan_type');

        return [
            'code' => [$required, 'string', 'max:40', Rule::unique('loan_types', 'code')->ignore($id)],
            'name' => [$required, 'string', 'max:150', Rule::unique('loan_types', 'name')->ignore($id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}

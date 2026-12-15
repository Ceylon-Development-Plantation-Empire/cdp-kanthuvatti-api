<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class CreateApprovalLevelRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'applies_to' => ['required', 'in:loan,member'],
            'level_no' => ['required', 'integer', 'between:1,20', Rule::unique('approval_levels')->where('applies_to', $this->input('applies_to'))],
            'name' => ['required', 'string', 'max:255'],
            'min_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'max_amount' => ['nullable', 'numeric', 'max:999999999999', ...($this->filled('min_amount') ? ['gte:min_amount'] : ['min:0'])],
            'target_days' => ['required', 'integer', 'between:0,365'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}

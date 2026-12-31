<?php

namespace App\Http\Requests;

use App\Rules\WholeRupees;
use Illuminate\Validation\Rule;

class SaveExtensionPlanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:40', Rule::unique('extension_plans', 'code')->ignore($this->route('extension_plan'))],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'used_for' => ['required', 'in:individual,group,both'],
            // A fixed weekly amount needs weekly instalments.
            'frequency' => ['required', $this->input('method') === 'weekly' ? 'in:weekly' : 'in:weekly,fortnightly,monthly'],
            'installments' => ['required', 'integer', 'between:1,600'],
            'basis' => ['required', 'in:original,outstanding'],
            'method' => ['required', 'in:percentage,weekly'],
            'rate' => ['exclude_unless:method,percentage', 'required', 'decimal:0,4', 'between:0,100'],
            'weekly_amount' => ['exclude_unless:method,weekly', 'required', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'principal_each' => ['nullable', 'decimal:0,2', new WholeRupees, 'gt:0', 'max:999999999999'],
            'missed_method' => ['nullable', 'in:overdue,carry_forward,recalculate'],
            'is_active' => ['sometimes', 'boolean'],
            'loan_type_ids' => ['nullable', 'array'],
            'loan_type_ids.*' => ['integer', 'exists:loan_types,id'],
            'loan_product_ids' => ['nullable', 'array'],
            'loan_product_ids.*' => ['integer', 'exists:loan_products,id'],
        ];
    }

    /** The figure of the other method is cleared, not left over from before. */
    public function terms(): array
    {
        $data = $this->validated() + ['rate' => null, 'weekly_amount' => null];
        foreach (['loan_type_ids', 'loan_product_ids'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $data[$key] ? array_map('intval', $data[$key]) : null;
            }
        }

        return $data;
    }
}

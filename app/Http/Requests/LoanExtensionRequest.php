<?php

namespace App\Http\Requests;

use App\Models\ExtensionPlan;

class LoanExtensionRequest extends KitFormRequest
{
    public function rules(): array
    {
        // A preview shows the figures before the reason has been written.
        $preview = str_ends_with($this->path(), 'preview');
        // The terms come from the chosen plan and are never typed for one request.
        $fromPlan = array_fill_keys(ExtensionPlan::TERMS, ['prohibited']);

        return $fromPlan + [
            'extension_plan_id' => ['required', 'integer', 'exists:extension_plans,id'],
            'first_due_date' => ['required', 'date_format:Y-m-d'],
            'reason' => [$preview ? 'nullable' : 'required', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }
}

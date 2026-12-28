<?php

namespace App\Http\Requests;

/** Before payout: method with first_due_date or due_dates. After payout: changes. */
class SaveDueDatesRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'method' => ['nullable', 'required_without:changes', 'in:automatic,manual'],
            'first_due_date' => ['nullable', 'required_if:method,automatic', 'date_format:Y-m-d'],
            'due_dates' => ['nullable', 'required_if:method,manual', 'array', 'max:600'],
            'due_dates.*' => ['required', 'date_format:Y-m-d'],
            'changes' => ['nullable', 'array', 'max:600'],
            'changes.*.installment_no' => ['required', 'integer', 'distinct'],
            'changes.*.due_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}

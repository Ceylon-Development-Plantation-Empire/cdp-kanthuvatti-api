<?php

namespace App\Http\Requests;

class RescheduleLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'first_due_date' => ['nullable', 'date_format:Y-m-d', 'required_without:installments'],
            'installments' => ['nullable', 'integer', 'between:1,600', 'required_without:first_due_date'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}

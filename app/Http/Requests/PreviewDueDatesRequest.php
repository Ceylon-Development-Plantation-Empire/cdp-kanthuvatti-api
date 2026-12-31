<?php

namespace App\Http\Requests;

class PreviewDueDatesRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'frequency' => ['required', 'in:weekly,fortnightly,monthly'],
            'first_due_date' => ['required', 'date_format:Y-m-d'],
            'count' => ['required', 'integer', 'between:1,600'],
        ];
    }
}

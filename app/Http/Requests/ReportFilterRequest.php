<?php

namespace App\Http\Requests;

class ReportFilterRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('from') ? ['after_or_equal:from'] : [])],
            'territory_id' => ['nullable', 'integer', 'exists:territories,id'],
            'centre_id' => ['nullable', 'integer', 'exists:centres,id'],
            'member_group_id' => ['nullable', 'integer', 'exists:member_groups,id'],
            'member_group_category_id' => ['nullable', 'integer', 'exists:member_group_categories,id'],
        ];
    }
}

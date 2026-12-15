<?php

namespace App\Http\Requests;

class CollectFeeRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'collected_on' => ['nullable', 'date_format:Y-m-d'],
            'backdate_reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ];
    }
}

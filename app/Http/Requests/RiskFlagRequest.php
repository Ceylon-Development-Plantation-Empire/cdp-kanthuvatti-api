<?php

namespace App\Http\Requests;

class RiskFlagRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'risk_flag' => ['present', 'nullable', 'string', 'max:100'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}

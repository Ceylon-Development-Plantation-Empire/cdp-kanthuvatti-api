<?php

namespace App\Http\Requests;

class ApproveLoanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return ['risk_acknowledged' => ['sometimes', 'boolean']];
    }
}

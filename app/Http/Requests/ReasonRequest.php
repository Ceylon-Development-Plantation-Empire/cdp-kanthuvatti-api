<?php

namespace App\Http\Requests;

class ReasonRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}

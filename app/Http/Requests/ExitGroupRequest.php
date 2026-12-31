<?php

namespace App\Http\Requests;

class ExitGroupRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'left_on' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}

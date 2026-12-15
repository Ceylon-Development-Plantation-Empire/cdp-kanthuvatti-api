<?php

namespace App\Http\Requests;

class PrintDocumentRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:60'],
            'locale' => ['nullable', 'in:ta,en'],
        ];
    }
}

<?php

namespace App\Http\Requests;

class UpdateDocumentTemplateRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['prohibited'],
            'name' => ['sometimes', 'string', 'max:150'],
            'layout' => ['sometimes', 'array'],
            'requires_signed_copy' => ['sometimes', 'boolean'],
            'change_note' => ['nullable', 'string', 'max:500'],
        ];
    }
}

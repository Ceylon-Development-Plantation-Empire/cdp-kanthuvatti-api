<?php

namespace App\Http\Requests;

class PublishDocumentTemplateRequest extends KitFormRequest
{
    public function rules(): array
    {
        return ['change_note' => ['required', 'string', 'max:500']];
    }
}

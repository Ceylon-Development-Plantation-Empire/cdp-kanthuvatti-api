<?php

namespace App\Http\Requests;

class RenameDocumentTemplateRequest extends KitFormRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:150']];
    }
}

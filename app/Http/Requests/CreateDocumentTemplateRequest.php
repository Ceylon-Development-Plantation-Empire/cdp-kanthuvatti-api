<?php

namespace App\Http\Requests;

use App\Services\Documents\Catalog;
use Illuminate\Validation\Rule;

class CreateDocumentTemplateRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'name' => ['required', 'string', 'max:150'],
            'layout' => ['nullable', 'array'],
            'kind' => [Rule::requiredIf(! $this->filled('layout') && ! $this->filled('copy_from')), 'nullable', Rule::in(Catalog::KINDS)],
            'copy_from' => ['nullable', 'integer', 'exists:document_templates,id'],
            'page_size' => ['nullable', Rule::in(array_keys(Catalog::pageSizes()))],
            'orientation' => ['nullable', Rule::in(['P', 'L'])],
            'requires_signed_copy' => ['boolean'],
            'change_note' => ['nullable', 'string', 'max:500'],
        ];
    }
}

<?php

namespace App\Http\Requests;

class PreviewDocumentTemplateRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'locale' => ['nullable', 'in:ta,en'],
            'loan_id' => ['nullable', 'integer', 'exists:loans,id', 'prohibits:member_id,collection_sheet_id'],
            'member_id' => ['nullable', 'integer', 'exists:members,id', 'prohibits:collection_sheet_id'],
            'collection_sheet_id' => ['nullable', 'integer', 'exists:collection_sheets,id'],
        ];
    }
}

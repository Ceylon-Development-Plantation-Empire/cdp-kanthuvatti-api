<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class SyncPlanDocumentsRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'documents' => ['present', 'array'],
            'documents.*.document_type_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('document_types', 'id')->where('is_active', true)->whereIn('applies_to', ['loan', 'both']),
            ],
            'documents.*.requirement' => ['required', 'in:required,optional'],
        ];
    }
}

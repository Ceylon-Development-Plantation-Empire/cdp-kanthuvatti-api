<?php

namespace App\Http\Requests;

class UpdateCollectionSheetRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'collected_by' => ['sometimes', 'integer', 'exists:users,id'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}

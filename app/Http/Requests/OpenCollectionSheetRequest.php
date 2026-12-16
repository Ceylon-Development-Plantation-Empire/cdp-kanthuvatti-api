<?php

namespace App\Http\Requests;

class OpenCollectionSheetRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            // The nested route names the centre; the resource route takes it in the body.
            'centre_id' => [$this->route('id') ? 'prohibited' : 'required', 'integer', 'exists:centres,id'],
            'collection_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}

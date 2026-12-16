<?php

namespace App\Http\Requests;

class SubmitCollectionSheetRequest extends KitFormRequest
{
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.received' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'lines.*.covers' => ['nullable', 'array'],
            'lines.*.covers.*.member_id' => ['required', 'integer'],
            'lines.*.covers.*.amount' => ['required', 'decimal:0,2', 'gt:0', 'max:999999999999'],
            'collected_by' => ['nullable', 'integer', 'exists:users,id'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'backdate_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}

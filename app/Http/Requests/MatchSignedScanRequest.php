<?php

namespace App\Http\Requests;

class MatchSignedScanRequest extends KitFormRequest
{
    public function rules(): array
    {
        return ['document_no' => ['required', 'string', 'max:60']];
    }
}

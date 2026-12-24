<?php

namespace App\Http\Requests;

use App\Models\Setting;

class UploadSignedScansRequest extends KitFormRequest
{
    public function rules(): array
    {
        $allowed = implode(',', Setting::get('documents.allowed_mimes'));

        return [
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', "mimes:{$allowed}", "extensions:{$allowed}", 'max:'.(int) Setting::get('documents.max_upload_kb')],
        ];
    }
}

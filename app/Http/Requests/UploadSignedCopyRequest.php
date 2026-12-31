<?php

namespace App\Http\Requests;

use App\Models\Setting;

class UploadSignedCopyRequest extends KitFormRequest
{
    public function rules(): array
    {
        $allowed = implode(',', Setting::get('documents.allowed_mimes'));

        // mimes reads the file's content; extensions checks the name it arrived with.
        return ['file' => ['required', 'file', "mimes:{$allowed}", "extensions:{$allowed}", 'max:'.(int) Setting::get('documents.max_upload_kb')]];
    }
}

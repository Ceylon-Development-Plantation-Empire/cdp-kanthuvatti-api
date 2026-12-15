<?php

namespace App\Http\Requests;

use App\Models\Setting;

class UploadTemplateAssetRequest extends KitFormRequest
{
    public function rules(): array
    {
        // mimes reads the file's content; extensions checks the name it arrived with.
        return ['file' => ['required', 'file', 'mimes:png,jpg,jpeg', 'extensions:png,jpg,jpeg', 'max:'.(int) Setting::get('documents.max_upload_kb')]];
    }
}

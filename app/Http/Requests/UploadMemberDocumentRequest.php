<?php

namespace App\Http\Requests;

use App\Models\DocumentType;
use Illuminate\Validation\Rule;

class UploadMemberDocumentRequest extends KitFormRequest
{
    /** The type being uploaded, when the id is valid. Its formats and size limit decide what the file may be. */
    private function type(): ?DocumentType
    {
        return is_numeric($this->input('document_type_id')) ? DocumentType::find($this->input('document_type_id')) : null;
    }

    public function rules(): array
    {
        $type = $this->type();
        $allowed = implode(',', $type?->allowedExtensions() ?? \App\Models\Setting::get('documents.allowed_mimes'));
        $max = $type?->maxUploadKb() ?? (int) \App\Models\Setting::get('documents.max_upload_kb');

        return [
            'document_type_id' => ['required', 'integer', Rule::exists('document_types', 'id')->where('is_active', true)],
            // mimes reads the file's content; extensions checks the name it arrived with.
            'file' => ['required', 'file', "mimes:{$allowed}", "extensions:{$allowed}", "max:{$max}"],
        ];
    }

    public function messages(): array
    {
        $type = $this->type();
        $name = $type?->document_name ?? 'This document';
        $allowed = strtoupper(implode(', ', $type?->allowedExtensions() ?? \App\Models\Setting::get('documents.allowed_mimes')));
        $max = $type?->maxUploadKb() ?? (int) \App\Models\Setting::get('documents.max_upload_kb');
        $size = $max >= 1024 ? rtrim(rtrim(number_format($max / 1024, 1), '0'), '.').' MB' : "{$max} KB";

        return [
            'file.mimes' => "{$name} accepts only these file types: {$allowed}.",
            'file.extensions' => "{$name} accepts only these file types: {$allowed}.",
            'file.max' => "The file is too large. {$name} allows up to {$size}.",
            'file.uploaded' => "The file could not be uploaded. {$name} allows up to {$size}.",
        ];
    }
}

<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\DocumentTemplate;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class DocumentTemplateController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:documents.view', only: ['index']),
            new Middleware('permission:documents.templates.manage', only: ['update']),
        ];
    }

    public function index()
    {
        return $this->success(DocumentTemplate::orderBy('code')->get(), 'Templates retrieved');
    }

    public function update(Request $request, string $id)
    {
        $template = DocumentTemplate::findOrFail($id);
        $template->forceFill($request->validate([
            'title_en' => ['nullable', 'string', 'max:150'],
            'title_ta' => ['nullable', 'string', 'max:150'],
            'note_en' => ['nullable', 'string', 'max:2000'],
            'note_ta' => ['nullable', 'string', 'max:2000'],
            'paper' => ['required', 'in:A4,A5'],
            'orientation' => ['required', 'in:P,L'],
            'requires_signed_copy' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]))->save();
        $this->logActivity('UPDATE', 'DocumentTemplate', "Updated print template: {$template->code}");

        return $this->success($template, 'Template updated');
    }
}

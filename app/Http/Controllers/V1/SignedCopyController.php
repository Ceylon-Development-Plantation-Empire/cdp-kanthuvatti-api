<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\GeneratedDocument;
use App\Models\SignedCopyUpload;
use App\Services\SignedCopy\SignedCopyService;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

class SignedCopyController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:signed_copies.upload', only: ['store']),
            new Middleware('permission:signed_copies.download', only: ['download']),
            new Middleware('permission:signed_copies.verify', only: ['verify']),
            new Middleware('permission:signed_copies.reject', only: ['reject']),
        ];
    }

    public function __construct(private SignedCopyService $signedCopies) {}

    public function store(Request $request)
    {
        $data = $request->validate([
            'generated_document_id' => ['required', 'integer'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'pages' => ['nullable', 'integer', 'min:1'],
        ]);
        // Branch scope: another branch's document is reported as missing.
        $document = GeneratedDocument::findOrFail($data['generated_document_id']);
        $upload = $this->signedCopies->upload($document, $request->file('file'), $request->user()->id, (int) ($data['pages'] ?? 1));
        $this->logActivity('UPLOAD', 'SignedCopy', "Uploaded signed copy for {$document->document_no}");

        return $this->created($upload, 'Signed copy uploaded successfully');
    }

    public function download(string $id)
    {
        $upload = $this->find($id);
        abort_unless(Storage::disk('private')->exists($upload->file_path), 404, 'Signed copy file not found');
        $this->logActivity('DOWNLOAD', 'SignedCopy', "Downloaded signed copy: {$upload->id}");

        return Storage::disk('private')->download($upload->file_path);
    }

    public function verify(Request $request, string $id)
    {
        $result = $this->signedCopies->verify($this->find($id)->id, $request->user()->id);
        $this->logActivity('VERIFY', 'SignedCopy', "Verified signed copy: {$result->id}");

        return $this->success($result, 'Signed copy verified successfully');
    }

    public function reject(Request $request, string $id)
    {
        $remarks = $request->validate(['remarks' => ['required', 'string', 'max:500']])['remarks'];
        $result = $this->signedCopies->reject($this->find($id)->id, $request->user()->id, $remarks);
        $this->logActivity('REJECT', 'SignedCopy', "Rejected signed copy: {$result->id}");

        return $this->success($result, 'Signed copy rejected successfully');
    }

    private function find(string $id): SignedCopyUpload
    {
        $upload = SignedCopyUpload::findOrFail($id);
        GeneratedDocument::findOrFail($upload->generated_document_id);

        return $upload;
    }
}

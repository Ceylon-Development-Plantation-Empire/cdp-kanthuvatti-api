<?php

namespace App\Services\SignedCopy;

use App\Exceptions\BusinessException;
use App\Models\GeneratedDocument;
use App\Models\SignedCopyUpload;
use App\Traits\FileUploadTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SignedCopyService
{
    use FileUploadTrait;

    public function upload(Request $request, array $data): SignedCopyUpload
    {
        $document = GeneratedDocument::findOrFail($data['generated_document_id']);
        $file = $request->file('file');

        $path = $this->handleFileUpload($request, 'file', null, 'signed-copies', 'signed_'.time());
        $sha256 = hash_file('sha256', $file->getRealPath());

        return DB::transaction(function () use ($document, $file, $path, $sha256, $data) {
            $upload = SignedCopyUpload::create([
                'generated_document_id' => $document->id,
                'file_path' => $path,
                'mime' => $file->getMimeType(),
                'pages' => $data['pages'] ?? 1,
                'sha256' => $sha256,
                'uploaded_by' => auth('api')->id(),
                'uploaded_at' => now(),
                'review_status' => 'pending',
            ]);

            $document->update(['signed_status' => 'uploaded']);

            return $upload;
        });
    }

    public function verify(int $id, ?int $userId): SignedCopyUpload
    {
        $upload = SignedCopyUpload::findOrFail($id);
        if ($upload->review_status === 'verified') {
            throw new BusinessException('Signed copy is already verified.');
        }

        return DB::transaction(function () use ($upload, $userId) {
            $upload->update([
                'review_status' => 'verified',
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
            ]);

            $upload->generatedDocument?->update(['signed_status' => 'verified']);

            return $upload->fresh();
        });
    }

    public function reject(int $id, ?int $userId, ?string $remarks = null): SignedCopyUpload
    {
        $upload = SignedCopyUpload::findOrFail($id);

        return DB::transaction(function () use ($upload, $userId, $remarks) {
            $upload->update([
                'review_status' => 'rejected',
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
                'review_remarks' => $remarks,
            ]);

            $upload->generatedDocument?->update(['signed_status' => 'rejected']);

            return $upload->fresh();
        });
    }
}

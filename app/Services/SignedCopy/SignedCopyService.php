<?php

namespace App\Services\SignedCopy;

use App\Exceptions\BusinessException;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\SignedCopyUpload;
use App\Services\LoanService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SignedCopyService
{
    public function __construct(private LoanService $loans) {}

    public function upload(GeneratedDocument $document, UploadedFile $file, int $userId, int $pages = 1): SignedCopyUpload
    {
        if ($document->documentable_type === Loan::class) {
            $loan = Loan::findOrFail($document->documentable_id);
            if ($loan->status !== 'draft' || $this->loans->currentForm($loan)?->id !== $document->id) {
                throw new BusinessException('A signed copy can only be uploaded for the current form of a draft loan.');
            }
        }

        // The name and extension come from us and from the file's content, never from the client.
        $path = $file->storeAs('uploads/signed-copies', Str::uuid().'.'.$file->extension(), 'private');

        return DB::transaction(function () use ($document, $file, $path, $userId, $pages) {
            SignedCopyUpload::where(['generated_document_id' => $document->id, 'review_status' => 'pending'])
                ->update(['review_status' => 'superseded']);
            $upload = SignedCopyUpload::create([
                'generated_document_id' => $document->id,
                'file_path' => $path,
                'mime' => $file->getMimeType(),
                'pages' => $pages,
                'sha256' => hash_file('sha256', $file->getRealPath()),
                'uploaded_by' => $userId,
                'uploaded_at' => now(),
                'review_status' => 'pending',
            ]);
            $document->update(['signed_status' => 'uploaded']);

            return $upload;
        });
    }

    public function verify(int $id, int $userId): SignedCopyUpload
    {
        return $this->review($id, $userId, 'verified');
    }

    public function reject(int $id, int $userId, string $remarks): SignedCopyUpload
    {
        return $this->review($id, $userId, 'rejected', $remarks);
    }

    private function review(int $id, int $userId, string $decision, ?string $remarks = null): SignedCopyUpload
    {
        return DB::transaction(function () use ($id, $userId, $decision, $remarks) {
            $upload = SignedCopyUpload::lockForUpdate()->findOrFail($id);
            if ($upload->review_status !== 'pending') {
                throw new BusinessException('This signed copy has already been reviewed or replaced.');
            }
            if ((int) $upload->uploaded_by === $userId) {
                throw new BusinessException('Someone other than the uploader must check this signed copy.', 403);
            }
            $upload->update([
                'review_status' => $decision,
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
                'review_remarks' => $remarks,
            ]);
            $upload->generatedDocument?->update(['signed_status' => $decision]);

            return $upload->fresh();
        });
    }
}

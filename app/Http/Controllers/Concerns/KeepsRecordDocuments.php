<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\RuleException;
use App\Models\DocumentType;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberDocument;
use App\Traits\ActivityLogTrait;
use App\Traits\FileUploadTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Files kept for a member or for one of their loans (member_documents). The member and the loan
 * controllers share these rules; only the permission prefix ("Member Document" or "Loan Document")
 * and the owner differ. A file is never overwritten or removed: a replacement is a new version,
 * and "delete" only hides the row.
 */
trait KeepsRecordDocuments
{
    use ActivityLogTrait, FileUploadTrait;

    /** Mime types a browser may show inline. Everything else is only offered as a download. */
    private const INLINE_MIMES = ['application/pdf', 'image/jpeg', 'image/png'];

    private function folder(DocumentType $type): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '', $type->slug) ?: (string) $type->id;
    }

    private function fail(string $message, int $status): \Illuminate\Http\JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $message], $status);
    }

    private function serverError(string $message, \Throwable $th): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
            'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
        ], 500);
    }

    /** The document rows (every version, newest first inside each type) of one scope. */
    private function listDocuments(Member $member, ?Loan $loan)
    {
        return MemberDocument::where('member_id', $member->id)
            ->when($loan, fn ($q) => $q->where('loan_id', $loan->id), fn ($q) => $q->whereNull('loan_id'))
            ->with(['documentType:id,document_name,slug', 'uploader:id,name', 'verifier:id,name'])
            ->orderBy('document_type_id')->orderByDesc('version')->get();
    }

    /**
     * Saves one upload. The first file of a type needs "{prefix} Create"; a file over an existing one
     * is a replacement and needs "{prefix} Update". Returns the new row.
     */
    private function saveDocument(Request $request, Member $member, ?Loan $loan, string $prefix): MemberDocument
    {
        $type = DocumentType::findOrFail($request->validated('document_type_id'));
        $applies = $loan ? ['loan', 'both'] : ['member', 'both'];
        if (! in_array($type->applies_to, $applies, true)) {
            throw new RuleException($loan ? 'This document type is not collected for a loan.' : 'This document type is not collected for a member.', 'document_type_id');
        }
        $file = $request->file('file');
        $hash = hash_file('sha256', $file->getRealPath());
        $user = $request->user();

        $document = DB::transaction(function () use ($request, $member, $loan, $type, $file, $hash, $prefix, $user) {
            Member::lockForUpdate()->findOrFail($member->id); // one version number at a time
            $scope = fn () => MemberDocument::withTrashed()->where('member_id', $member->id)->where('document_type_id', $type->id)
                ->when($loan, fn ($q) => $q->where('loan_id', $loan->id), fn ($q) => $q->whereNull('loan_id'));
            $replacing = MemberDocument::where('member_id', $member->id)->where('document_type_id', $type->id)
                ->when($loan, fn ($q) => $q->where('loan_id', $loan->id), fn ($q) => $q->whereNull('loan_id'))->exists();
            if (! $user->can($replacing ? "{$prefix} Update" : "{$prefix} Create")) {
                throw new RuleException(($replacing ? 'A file of this type is already on record: replacing it needs' : 'Adding a file needs')." the {$prefix} ".($replacing ? 'Update' : 'Create').' permission.', null, 403);
            }
            if ($scope()->where('sha256', $hash)->exists()) {
                throw new RuleException('This exact file is already on record.', 'file');
            }
            $version = (int) $scope()->max('version') + 1;
            MemberDocument::where('member_id', $member->id)->where('document_type_id', $type->id)
                ->when($loan, fn ($q) => $q->where('loan_id', $loan->id), fn ($q) => $q->whereNull('loan_id'))
                ->where('status', '!=', 'superseded')->update(['status' => 'superseded']);
            // Never an old path: the kit trait would delete it, and no file is ever removed.
            $folder = $loan ? "loans/{$loan->id}/" : '';
            $path = $this->handleFileUpload($request, 'file', null, "members/{$member->id}/{$folder}".$this->folder($type));

            return MemberDocument::create([
                'member_id' => $member->id, 'loan_id' => $loan?->id, 'document_type_id' => $type->id, 'version' => $version,
                'file_path' => $path, 'original_name' => Str::limit($file->getClientOriginalName(), 200, ''),
                'mime_type' => $file->getMimeType(), 'file_size_kb' => (int) ceil($file->getSize() / 1024),
                'sha256' => $hash, 'uploaded_by' => $user->id,
            ]);
        });
        $this->logActivity($document->version > 1 ? 'REPLACE' : 'UPLOAD', "{$prefix}", "Saved {$type->slug} v{$document->version} for member: {$member->member_no}".($loan ? " (loan {$loan->loan_no})" : ''), ['member_document_id' => $document->id]);

        return $document;
    }

    /** A document of the right scope (member papers or loan papers) that the user may see. */
    private function findDocument(string $id, bool $forLoan): ?MemberDocument
    {
        $document = MemberDocument::find($id);
        if (! $document || ($forLoan ? $document->loan_id === null : $document->loan_id !== null)) {
            return null;
        }
        // Branch scope: the member is only found inside the user's branches.
        return Member::find($document->member_id) ? $document : null;
    }

    private function streamDocument(MemberDocument $document, bool $inline, string $label)
    {
        $disk = Storage::disk('private');
        if (! $disk->exists($document->file_path)) {
            return $this->fail('File not found', 404);
        }
        $this->logActivity($inline ? 'PREVIEW' : 'DOWNLOAD', $label, ($inline ? 'Previewed' : 'Downloaded')." document {$document->id} of member {$document->member_id}", ['member_document_id' => $document->id]);
        if (! $inline) {
            return $disk->download($document->file_path, $document->original_name, ['X-Content-Type-Options' => 'nosniff']);
        }
        if (! in_array($document->mime_type, self::INLINE_MIMES, true)) {
            return $this->fail('This file type cannot be previewed. Download it instead.', 415);
        }
        $type = $document->documentType;
        if ($type && ! $type->acceptsMime($document->mime_type)) {
            return $this->fail("{$type->document_name} no longer accepts this file type, so it cannot be previewed. Download it instead.", 415);
        }

        return $disk->response($document->file_path, $document->original_name, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    private function decide(Request $request, MemberDocument $document, string $to, string $label)
    {
        if ($document->status !== 'pending') {
            throw new RuleException("A {$document->status} document cannot be ".($to === 'verified' ? 'verified' : 'rejected').'.');
        }
        $document->update([
            'status' => $to, 'rejection_reason' => $to === 'rejected' ? $request->validated('reason') : null,
            'verified_by' => $request->user()->id, 'verified_at' => now(),
        ]);
        $this->logActivity('UPDATE', $label, "Document {$document->id} {$to}", ['member_document_id' => $document->id]);

        return response()->json(['status' => 'success', 'message' => $to === 'verified' ? 'Document verified' : 'Document rejected', 'data' => $document], 200);
    }

    /** Hides a document from the lists. The row and the file are kept. */
    private function hideDocument(Request $request, MemberDocument $document, string $label)
    {
        $document->forceFill(['deleted_by' => $request->user()->id])->save();
        $document->delete();
        $this->logActivity('DELETE', $label, "Document {$document->id} of member {$document->member_id} removed from the lists (file kept)", ['member_document_id' => $document->id]);

        return response()->json(['status' => 'success', 'message' => 'Document deleted'], 200);
    }
}

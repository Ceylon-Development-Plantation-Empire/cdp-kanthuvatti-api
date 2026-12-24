<?php

namespace App\Services\Documents;

use App\Exceptions\RuleException;
use App\Models\GeneratedDocument;
use App\Models\SignedScan;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Scans uploaded in bulk: each is matched by its code, or kept until a person says which form it is. */
class SignedScans
{
    public function __construct(private readonly ScanCode $codes, private readonly SignedCopies $copies) {}

    public function receive(UploadedFile $file, User $user): SignedScan
    {
        $source = $file->getRealPath();
        $sha256 = hash_file('sha256', $source);
        $path = $file->storeAs('uploads/signed-scans/'.now()->format('Y/m'), Str::uuid().'.'.strtolower($file->getClientOriginalExtension()), 'private');
        ['document' => $document, 'reason' => $reason] = $this->codes->identify($source);
        $reason ??= $this->copies->blocker($document);

        return DB::transaction(function () use ($file, $user, $path, $sha256, $document, $reason) {
            if (! $reason) {
                $this->attach($document, $path, $user);
            }

            return SignedScan::create([
                'original_name' => Str::limit($file->getClientOriginalName(), 250, ''), 'file_path' => $path, 'sha256' => $sha256,
                'status' => $reason ? 'needs_matching' : 'matched', 'reason' => $reason,
                // A form that could take no scan is still named, so the screen can say which one it is.
                'generated_document_id' => $document?->id, 'uploaded_by' => $user->id,
                'matched_at' => $reason ? null : now(),
            ]);
        });
    }

    /** A person says which form a waiting scan is. */
    public function match(SignedScan $scan, string $documentNo, User $user): SignedScan
    {
        $document = GeneratedDocument::where('document_no', $documentNo)->first()
            ?? throw new RuleException('There is no document with this number.', 'document_no');

        return DB::transaction(function () use ($scan, $document, $user) {
            $scan = SignedScan::lockForUpdate()->findOrFail($scan->id);
            if ($scan->status !== 'needs_matching') {
                throw new RuleException('This scan has already been matched.');
            }
            $named = $this->codes->identify(Storage::disk('private')->path($scan->file_path))['document'];
            if ($named && $named->id !== $document->id) {
                throw new RuleException('The code on this scan is of document :no.', 'document_no', 422, ['no' => $named->document_no]);
            }
            $this->attach($document, $scan->file_path, $user);
            $scan->update([
                'status' => 'matched', 'reason' => null, 'generated_document_id' => $document->id,
                'matched_by' => $user->id, 'matched_at' => now(),
            ]);

            return $scan;
        });
    }

    /** The form gets its own copy of the file; the upload stays as the record of what came in. */
    private function attach(GeneratedDocument $document, string $path, User $user): void
    {
        $this->copies->attach($document, $user->id, function (GeneratedDocument $document) use ($path) {
            $copy = 'uploads/'.SignedCopies::folder($document).'/'.Str::uuid().'.'.pathinfo($path, PATHINFO_EXTENSION);
            Storage::disk('private')->copy($path, $copy);

            return $copy;
        });
    }
}

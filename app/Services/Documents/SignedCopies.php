<?php

namespace App\Services\Documents;

use App\Exceptions\RuleException;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Support\Status;
use Closure;
use Illuminate\Support\Facades\DB;

/** Putting a scan on a form, whether it was chosen by hand or matched by its code. */
class SignedCopies
{
    private const MESSAGES = [
        'not_signed' => 'This document is not signed.',
        'already_verified' => 'The signed copy has been verified and cannot be replaced.',
        'wrong_stage' => 'The loan is past the stage where its form is signed.',
    ];

    /** Why this form can take no scan now, or null when it can. */
    public function blocker(GeneratedDocument $document): ?string
    {
        return match (true) {
            $document->signed_status === 'not_required' => 'not_signed',
            $document->signed_status === 'verified' => 'already_verified',
            $document->loan_id && ! in_array(Loan::find($document->loan_id)->status, [Status::FORMING, Status::REVIEW, Status::ON_HOLD], true) => 'wrong_stage',
            default => null,
        };
    }

    public static function message(string $reason): string
    {
        return self::MESSAGES[$reason];
    }

    /** The folder of a form's scans. Never an old path: earlier scans stay on disk. */
    public static function folder(GeneratedDocument $document): string
    {
        return 'documents/'.DocumentPrinter::fileName($document->document_no).'/signed';
    }

    /**
     * @param  Closure(GeneratedDocument): string  $store  writes the file and returns where it was put
     */
    public function attach(GeneratedDocument $document, int $userId, Closure $store): GeneratedDocument
    {
        return DB::transaction(function () use ($document, $userId, $store) {
            $document = GeneratedDocument::lockForUpdate()->findOrFail($document->id);
            if ($reason = $this->blocker($document)) {
                throw new RuleException(self::message($reason));
            }
            $document->update([
                'signed_status' => 'uploaded', 'signed_file_path' => $store($document), 'signed_uploaded_by' => $userId,
                'signed_uploaded_at' => now(), 'signed_reviewed_by' => null, 'signed_reviewed_at' => null, 'signed_remarks' => null,
            ]);

            return $document;
        });
    }
}

<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\PrintDocumentRequest;
use App\Http\Requests\ReasonRequest;
use App\Http\Requests\UploadSignedCopyRequest;
use App\Models\CollectionSheet;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\Member;
use App\Services\Documents\DocumentPrinter;
use App\Services\Documents\ScanCode;
use App\Services\Documents\SignedCopies;
use App\Traits\ActivityLogTrait;
use App\Traits\FileUploadTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

class DocumentController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, FileUploadTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Document Index', only: ['index']),
            new Middleware('permission:Document Print', only: ['printLoan', 'printMember', 'printSheet']),
            new Middleware('permission:Document Reprint', only: ['reprint']),
            new Middleware('permission:Document Download', only: ['download', 'signedCopy']),
            new Middleware('permission:Signed Copy Upload', only: ['uploadSignedCopy']),
            new Middleware('permission:Signed Copy Verify', only: ['verifySignedCopy', 'rejectSignedCopy']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = GeneratedDocument::query()->with(['template:id,code,name,version', 'generator:id,name']);
            foreach (['loan_id', 'member_id', 'group_loan_id', 'collection_sheet_id', 'signed_status', 'document_no'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            $documents = $query->orderByDesc('id')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Documents retrieved successfully', 'data' => $documents], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve documents',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function printLoan(PrintDocumentRequest $request, string $id, DocumentPrinter $printer)
    {
        try {
            $loan = Loan::find($id);
            if (! $loan) {
                return response()->json(['status' => 'error', 'message' => 'Loan not found'], 404);
            }
            $document = $printer->print($loan, $request->validated('code'), $request->validated('locale') ?? 'ta', $request->user());
            $this->logActivity('PRINT', 'Document', "Printed {$document->document_no}", ['code' => $request->validated('code'), 'document_id' => $document->id]);

            return response()->json(['status' => 'success', 'message' => 'Document printed successfully', 'data' => $document->refresh()], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to print the document',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function printMember(PrintDocumentRequest $request, string $id, DocumentPrinter $printer)
    {
        try {
            $member = Member::find($id);
            if (! $member) {
                return response()->json(['status' => 'error', 'message' => 'Member not found'], 404);
            }
            $document = $printer->print($member, $request->validated('code'), $request->validated('locale') ?? 'ta', $request->user());
            $this->logActivity('PRINT', 'Document', "Printed {$document->document_no}", ['code' => $request->validated('code'), 'document_id' => $document->id]);

            return response()->json(['status' => 'success', 'message' => 'Document printed successfully', 'data' => $document->refresh()], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to print the document',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function printSheet(PrintDocumentRequest $request, string $id, DocumentPrinter $printer)
    {
        try {
            $sheet = CollectionSheet::find($id);
            if (! $sheet) {
                return response()->json(['status' => 'error', 'message' => 'Collection sheet not found'], 404);
            }
            $document = $printer->print($sheet, $request->validated('code'), $request->validated('locale') ?? 'ta', $request->user());
            $this->logActivity('PRINT', 'Document', "Printed {$document->document_no}", ['code' => $request->validated('code'), 'document_id' => $document->id]);

            return response()->json(['status' => 'success', 'message' => 'Document printed successfully', 'data' => $document->refresh()], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to print the document',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function download(string $id)
    {
        try {
            $document = GeneratedDocument::find($id);
            if (! $document) {
                return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
            }

            return $this->stream($document, 'Downloaded', DocumentPrinter::fileName($document->document_no).'.pdf');
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to download the document',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reprint(string $id)
    {
        try {
            $document = GeneratedDocument::find($id);
            if (! $document) {
                return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
            }

            // The stored file, never rendered again: it reads exactly as it was signed.
            $document->increment('print_count');
            $count = $document->print_count;
            $response = $this->stream($document, "Reprint {$count} of", DocumentPrinter::fileName($document->document_no)."-reprint-{$count}.pdf");
            $response->headers->set('X-Reprint', (string) $count);

            return $response;
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reprint the document',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function signedCopy(string $id)
    {
        try {
            $document = GeneratedDocument::find($id);
            if (! $document) {
                return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
            }
            $disk = Storage::disk('private');
            if (! $document->signed_file_path || ! $disk->exists($document->signed_file_path)) {
                return response()->json(['status' => 'error', 'message' => 'There is no signed copy'], 404);
            }
            $this->logActivity('DOWNLOAD', 'Document', "Downloaded the signed copy of {$document->document_no}", ['document_id' => $document->id]);

            return $disk->response($document->signed_file_path);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to read the signed copy',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function uploadSignedCopy(UploadSignedCopyRequest $request, string $id, ScanCode $codes, SignedCopies $copies)
    {
        try {
            $document = GeneratedDocument::find($id);
            if (! $document) {
                return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
            }
            $source = $request->file('file')->getRealPath();
            $hash = hash_file('sha256', $source);
            $named = $codes->identify($source)['document'];
            if ($named && $named->id !== $document->id) {
                throw new RuleException('The code on this scan is of document :no.', 'file', 422, ['no' => $named->document_no]);
            }
            $document = $copies->attach($document, $request->user()->id, fn (GeneratedDocument $locked) => $this->handleFileUpload($request, 'file', null, SignedCopies::folder($locked)));
            $this->logActivity('UPLOAD', 'Document', "Uploaded the signed copy of {$document->document_no}", [
                'document_id' => $document->id, 'path' => $document->signed_file_path, 'sha256' => $hash,
            ]);

            return response()->json(['status' => 'success', 'message' => 'Signed copy uploaded successfully', 'data' => $document], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to upload the signed copy',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function verifySignedCopy(Request $request, string $id)
    {
        try {
            $document = GeneratedDocument::find($id);
            if (! $document) {
                return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
            }
            if ($document->signed_status !== 'uploaded') {
                throw new RuleException("A {$document->signed_status} signed copy cannot be verified.");
            }
            $document->update([
                'signed_status' => 'verified', 'signed_remarks' => null,
                'signed_reviewed_by' => $request->user()->id, 'signed_reviewed_at' => now(),
            ]);
            $this->logActivity('UPDATE', 'Document', "Signed copy of {$document->document_no} verified", ['document_id' => $document->id]);

            return response()->json(['status' => 'success', 'message' => 'Signed copy verified', 'data' => $document], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to verify the signed copy',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function rejectSignedCopy(ReasonRequest $request, string $id)
    {
        try {
            $document = GeneratedDocument::find($id);
            if (! $document) {
                return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
            }
            if ($document->signed_status !== 'uploaded') {
                throw new RuleException("A {$document->signed_status} signed copy cannot be rejected.");
            }
            $document->update([
                'signed_status' => 'rejected', 'signed_remarks' => $request->validated('reason'),
                'signed_reviewed_by' => $request->user()->id, 'signed_reviewed_at' => now(),
            ]);
            $this->logActivity('UPDATE', 'Document', "Signed copy of {$document->document_no} rejected", ['document_id' => $document->id]);

            return response()->json(['status' => 'success', 'message' => 'Signed copy rejected', 'data' => $document], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject the signed copy',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    private function stream(GeneratedDocument $document, string $what, string $name)
    {
        $disk = Storage::disk('private');
        if (! $disk->exists($document->file_path)) {
            return response()->json(['status' => 'error', 'message' => 'File not found'], 404);
        }
        $this->logActivity('DOWNLOAD', 'Document', "{$what} {$document->document_no}", ['document_id' => $document->id]);

        return $disk->response($document->file_path, $name);
    }
}

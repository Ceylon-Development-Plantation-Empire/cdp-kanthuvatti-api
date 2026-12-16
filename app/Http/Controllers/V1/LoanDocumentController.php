<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Concerns\KeepsRecordDocuments;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReasonRequest;
use App\Http\Requests\UploadMemberDocumentRequest;
use App\Models\Loan;
use App\Services\LoanDocuments;
use App\Support\Status;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/** Papers kept for one loan. Same rules as member papers (KeepsRecordDocuments), with its own permissions. */
class LoanDocumentController extends Controller implements HasMiddleware
{
    use KeepsRecordDocuments;

    private const PERM = 'Loan Document';

    /** Loans in these statuses take no new papers and lose none. */

    public static function middleware(): array
    {
        $p = self::PERM;

        return [
            new Middleware("permission:{$p} Index", only: ['index']),
            new Middleware("permission:{$p} Create|{$p} Update", only: ['store']),
            new Middleware("permission:{$p} Delete", only: ['destroy']),
            new Middleware("permission:{$p} Download", only: ['download']),
            new Middleware("permission:{$p} Preview", only: ['preview']),
            new Middleware("permission:{$p} Verify", only: ['verify', 'reject']),
        ];
    }

    public function index(string $id)
    {
        try {
            $loan = Loan::with('member')->find($id);
            if (! $loan) {
                return $this->fail('Loan not found', 404);
            }

            return response()->json([
                'status' => 'success', 'message' => 'Documents retrieved successfully',
                'data' => $this->listDocuments($loan->member, $loan),
                'checklist' => LoanDocuments::checklist($loan),
            ], 200);
        } catch (\Throwable $th) {
            return $this->serverError('Failed to retrieve documents', $th);
        }
    }

    public function store(UploadMemberDocumentRequest $request, string $id)
    {
        try {
            $loan = Loan::with('member')->find($id);
            if (! $loan) {
                return $this->fail('Loan not found', 404);
            }
            if (in_array($loan->status, Status::LOAN_FROZEN, true)) {
                throw new RuleException("A {$loan->status} loan takes no new documents.");
            }
            $document = $this->saveDocument($request, $loan->member, $loan, self::PERM);

            return response()->json(['status' => 'success', 'message' => 'Document uploaded successfully', 'data' => $document->refresh()], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->serverError('Failed to upload document', $th);
        }
    }

    public function download(string $id)
    {
        try {
            $document = $this->findDocument($id, true);

            return $document ? $this->streamDocument($document, false, self::PERM) : $this->fail('Document not found', 404);
        } catch (\Throwable $th) {
            return $this->serverError('Failed to download document', $th);
        }
    }

    public function preview(string $id)
    {
        try {
            $document = $this->findDocument($id, true);

            return $document ? $this->streamDocument($document, true, self::PERM) : $this->fail('Document not found', 404);
        } catch (\Throwable $th) {
            return $this->serverError('Failed to preview document', $th);
        }
    }

    public function destroy(Request $request, string $id)
    {
        try {
            $document = $this->findDocument($id, true);
            if (! $document) {
                return $this->fail('Document not found', 404);
            }
            $status = Loan::find($document->loan_id)?->status;
            if (in_array($status, [...Status::LOAN_FROZEN, Status::DISBURSED], true)) {
                throw new RuleException("The documents of a {$status} loan are kept as they are.");
            }

            return $this->hideDocument($request, $document, self::PERM);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->serverError('Failed to delete document', $th);
        }
    }

    public function verify(Request $request, string $id)
    {
        try {
            $document = $this->findDocument($id, true);

            return $document ? $this->decide($request, $document, 'verified', self::PERM) : $this->fail('Document not found', 404);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->serverError('Failed to verify document', $th);
        }
    }

    public function reject(ReasonRequest $request, string $id)
    {
        try {
            $document = $this->findDocument($id, true);

            return $document ? $this->decide($request, $document, 'rejected', self::PERM) : $this->fail('Document not found', 404);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->serverError('Failed to reject document', $th);
        }
    }
}

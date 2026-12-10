<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\Member;
use App\Models\SignedCopyUpload;
use App\Services\Access\BranchScope;
use App\Services\Document\DocumentService;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class DocumentController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private DocumentService $documents, private BranchScope $scope) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:documents.print', only: ['generate', 'print']),
            new Middleware('permission:documents.view', only: ['index', 'lookup', 'pendingSigned', 'signers']),
            new Middleware('permission:documents.download', only: ['download']),
            new Middleware('permission:documents.reprint', only: ['reprint']),
            new Middleware('permission:documents.signers.mark', only: ['markSigner']),
        ];
    }

    public function index(Request $request)
    {
        $data = $request->validate(['member_id' => ['required_without:loan_id', 'integer'], 'loan_id' => ['nullable', 'integer']]);
        [$type, $owner] = isset($data['loan_id'])
            ? [Loan::class, Loan::findOrFail($data['loan_id'])]
            : [Member::class, Member::findOrFail($data['member_id'])];
        $this->scope->ensure($owner->branch_id);

        return $this->success(GeneratedDocument::with('signers')
            ->where(['documentable_type' => $type, 'documentable_id' => $owner->id])
            ->latest('id')->get()
            ->map(fn (GeneratedDocument $d) => [
                ...$d->only(['id', 'document_no', 'locale', 'pages', 'signed_status', 'print_count', 'generated_at']),
                'signers' => $d->signers,
                'signed_copy' => SignedCopyUpload::where('generated_document_id', $d->id)->latest('id')
                    ->first(['id', 'review_status', 'review_remarks', 'uploaded_at']),
            ]), 'Documents retrieved');
    }

    public function generate(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', Rule::in(DocumentService::CODES)],
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'locale' => ['nullable', 'in:en,ta'],
            'product_id' => ['required_if:code,repayment_schedule', 'nullable', 'integer', 'exists:loan_products,id'],
            'principal' => ['required_if:code,repayment_schedule', 'nullable', 'numeric', 'min:1', 'max:10000000'],
            'tenure' => ['nullable', 'integer', 'min:1', 'max:520'],
            'start_date' => ['required_if:code,repayment_schedule', 'nullable', 'date'],
            'purpose' => ['nullable', 'string', 'max:200'],
        ]);
        $member = Member::findOrFail($data['member_id']);
        $this->scope->ensure($member->branch_id);

        $document = $this->documents->generate($member, array_filter($data, fn ($v) => $v !== null), $request->user()->id);
        $this->logActivity('GENERATE', 'Document', "Generated document: {$document->document_no}");

        return $this->created($document->only(['id', 'document_no']), 'Document generated');
    }

    public function print(string $id)
    {
        return $this->success($this->find($id)->load('template'), 'Document retrieved');
    }

    public function download(string $id)
    {
        $document = $this->find($id);
        abort_unless(Storage::disk('private')->exists($document->file_path), 404, 'Document file not found');
        $this->logActivity('DOWNLOAD', 'Document', "Downloaded document: {$document->document_no}");

        return Storage::disk('private')->download($document->file_path, "{$document->document_no}.pdf");
    }

    public function reprint(string $id)
    {
        $document = $this->find($id);
        $document->increment('print_count');
        $this->logActivity('REPRINT', 'Document', "Reprinted document: {$document->document_no}");

        return $this->success($document->only(['id', 'print_count']), 'Reprint recorded');
    }

    public function lookup(Request $request)
    {
        $data = $request->validate(['no' => ['required', 'string', 'max:60']]);
        $document = GeneratedDocument::where('document_no', $data['no'])->firstOrFail();
        $this->scope->ensure($document->branchId());

        return $this->success($document->only(['id', 'document_no', 'documentable_type', 'documentable_id', 'signed_status', 'generated_at', 'print_count']), 'Document found');
    }

    public function pendingSigned(Request $request)
    {
        $branches = $this->scope->ids();

        return $this->success(GeneratedDocument::where(fn ($q) => $q
            ->where(fn ($m) => $m->where('documentable_type', Member::class)->whereIn('documentable_id', Member::whereIn('branch_id', $branches)->select('id')))
            ->orWhere(fn ($l) => $l->where('documentable_type', Loan::class)->whereIn('documentable_id', Loan::whereIn('branch_id', $branches)->select('id'))))
            ->whereIn('signed_status', ['awaiting', 'uploaded', 'rejected'])
            ->latest('id')
            ->paginate(min($request->integer('per_page', 15), 100), ['id', 'document_no', 'documentable_type', 'documentable_id', 'signed_status', 'generated_at']), 'Pending signed documents retrieved');
    }

    public function signers(string $id)
    {
        return $this->success($this->find($id)->signers, 'Signers retrieved');
    }

    public function markSigner(Request $request, string $documentId, string $signerId)
    {
        $signer = $this->find($documentId)->signers()->findOrFail($signerId);
        $data = $request->validate(['mark_type' => ['required', 'in:signature,thumb_impression']]);
        $signer->forceFill([...$data, 'marked_by' => $request->user()->id, 'marked_at' => now()])->save();

        return $this->success($signer, 'Signer marked');
    }

    private function find(string $id): GeneratedDocument
    {
        $document = GeneratedDocument::findOrFail($id);
        $this->scope->ensure($document->branchId());

        return $document;
    }
}

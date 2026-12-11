<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Models\Member;
use App\Services\Access\BranchScope;
use App\Services\Document\DocumentService;
use App\Services\LoanService;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class LoanController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private BranchScope $scope, private LoanService $loans, private DocumentService $documents) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:loans.view', only: ['index', 'show', 'schedule', 'transactions']),
            new Middleware('permission:loans.create', only: ['store']),
            new Middleware('permission:loans.edit', only: ['update']),
            new Middleware('permission:loans.create|loans.edit', only: ['preview']),
            new Middleware('permission:loans.submit', only: ['submit']),
            new Middleware('permission:documents.print', only: ['printDocuments']),
            // Approving also needs the waiting level's permission, from the approval_levels table.
            new Middleware('permission:loans.view', only: ['approve', 'timeline']),
            new Middleware('permission:loans.reject', only: ['reject']),
            new Middleware('permission:loans.send_back', only: ['sendBack']),
            new Middleware('permission:loans.fees.collect', only: ['collectFee']),
            new Middleware('permission:collections.direct_payment', only: ['pay']),
            new Middleware('permission:loans.disburse', only: ['disburse']),
            new Middleware('permission:loans.reschedule', only: ['reschedule']),
            new Middleware('permission:loans.cancel', only: ['cancel']),
            new Middleware('permission:loans.write_off', only: ['writeOff']),
            new Middleware('permission:documents.view', only: ['documents']),
        ];
    }

    public function index(Request $request)
    {
        $search = $request->string('search')->trim()->value();

        $page = Loan::with('member')
            ->whereIn('branch_id', $this->scope->ids())
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('loan_no', 'like', "{$search}%")
                ->orWhereHas('member', fn ($m) => $m->where('name_ta', 'like', "%{$search}%")->orWhere('name_en', 'like', "%{$search}%")->orWhere('member_no', 'like', "{$search}%"))))
            ->latest('id')
            ->paginate(min($request->integer('per_page', 15), 100));

        $page->through(fn (Loan $loan) => $this->summary($loan));

        return $this->success($page, 'Loans retrieved');
    }

    public function show(Request $request, string $id)
    {
        $loan = $this->find($id)->load(['member', 'witnesses', 'installments', 'approvals.approver:id,name']);
        $user = $request->user();
        $form = $this->loans->currentForm($loan);
        $waiting = $loan->status === 'in_approval';

        return $this->success([
            ...$this->summary($loan),
            'config_group_id' => $loan->loan_config_group_id,
            'plan_id' => $loan->repayment_plan_id,
            'group_loan_id' => $loan->group_loan_id,
            'calculation' => $loan->config_snapshot,
            'documentation_fee' => $loan->documentation_fee,
            'total_interest' => $loan->total_interest,
            'purpose' => $loan->purpose_text,
            'amount_words' => $loan->amount_words,
            'place' => $loan->place,
            'witness_1' => $loan->witnesses->get(0)?->name,
            'witness_2' => $loan->witnesses->get(1)?->name,
            'maturity_on' => $loan->maturity_on?->toDateString(),
            'disbursed_on' => $loan->disbursed_on?->toDateString(),
            'approved_levels' => $loan->approved_levels,
            'approval_levels' => \App\Models\ApprovalLevel::active()->get(['level_no', 'name', 'target_days']),
            'can_approve' => $waiting && (int) $loan->created_by !== $user->id && ! $this->loans->approvedBy($loan, $user->id)
                && (bool) app(\App\Services\ApprovalService::class)->mayDecide($loan, $user),
            'form_status' => $form?->signed_status,
            'member_repayment_record' => app(\App\Services\Collection\RepaymentRecordService::class)->for((int) $loan->member_id),
            'installments' => $loan->installments->map(fn ($i) => [
                'installment_no' => $i->installment_no,
                'due_date' => substr((string) $i->due_date, 0, 10),
                'principal_due' => $i->principal_due,
                'interest_due' => $i->interest_due,
                'total_due' => $i->total_due,
                'stage' => $i->stage_name,
                'fee_due' => $i->fee_due,
                'paid' => round($i->principal_paid + $i->interest_paid + $i->fee_paid, 2),
                'status' => match (true) {
                    $i->status === 'paid' => 'paid',
                    substr((string) $i->due_date, 0, 10) < today()->toDateString() => 'unpaid',
                    $i->principal_paid + $i->interest_paid + $i->fee_paid > 0 => 'partial',
                    default => 'due',
                },
            ]),
            'history' => DB::table('loan_status_history')->leftJoin('users', 'users.id', '=', 'loan_status_history.changed_by')
                ->where('loan_id', $loan->id)->orderByDesc('loan_status_history.id')
                ->get(['loan_status_history.id', 'to_status', 'reason', 'changed_at', 'users.name as by']),
        ], 'Loan retrieved');
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $loan = $this->loans->save($this->member($data['member_id']), $data, $request->user()->id);
        $this->logActivity('CREATE', 'Loan', "Created loan application: {$loan->loan_no}");

        return $this->created($this->summary($loan), 'Application saved');
    }

    public function update(Request $request, string $id)
    {
        $loan = $this->find($id);
        $data = $this->validated($request);
        $loan = $this->loans->save($this->member($data['member_id']), $data, $request->user()->id, $loan);
        $this->logActivity('UPDATE', 'Loan', "Updated loan application: {$loan->loan_no}");

        return $this->success($this->summary($loan), 'Application updated');
    }

    /** The application form as it will print, from what is on screen. Nothing is stored. */
    public function preview(Request $request)
    {
        $data = $this->validated($request);
        $member = $this->member($data['member_id']);
        $loan = $this->loans->draft($member, $data);
        [$pdf] = $this->documents->render($member, ['code' => 'loan_application', 'locale' => app()->getLocale()], 'PREVIEW', $loan);

        return response($pdf->bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="preview.pdf"']);
    }

    /** Creates the printable form, or returns the one that still matches the application. */
    public function printDocuments(Request $request, string $id)
    {
        $loan = $this->find($id);
        abort_unless($loan->status === 'draft', 409, 'The form can only be printed while the application is a draft.');
        $document = $this->loans->currentForm($loan);
        // An unsigned form in the other language is printed again; a signed one is kept.
        if (! $document || ($document->signed_status === 'awaiting' && $document->locale !== app()->getLocale())) {
            $document = $this->documents->generate($loan->member, ['code' => 'loan_application', 'locale' => app()->getLocale()], $request->user()->id, $loan->load('witnesses'));
            $this->logActivity('GENERATE', 'Document', "Generated application form: {$document->document_no}");
        }

        return $this->success($document->only(['id', 'document_no', 'signed_status']), 'Form ready');
    }

    public function submit(Request $request, string $id)
    {
        return $this->moved($this->loans->submit($this->find($id), $request->user()->id), 'SUBMIT', 'Submitted for approval');
    }

    public function approve(Request $request, string $id)
    {
        $data = $request->validate(['remarks' => ['nullable', 'string', 'max:500'], 'acknowledged' => ['nullable', 'boolean']]);
        $loan = $this->loans->approve($this->find($id), $request->user()->id, $data['remarks'] ?? null, (bool) ($data['acknowledged'] ?? false));

        return $this->moved($loan, 'APPROVE', 'Approved');
    }

    public function reject(Request $request, string $id)
    {
        return $this->moved($this->loans->reject($this->find($id), $request->user()->id, $this->reason($request)), 'REJECT', 'Rejected');
    }

    public function sendBack(Request $request, string $id)
    {
        return $this->moved($this->loans->sendBack($this->find($id), $request->user()->id, $this->reason($request)), 'SEND_BACK', 'Sent back');
    }

    public function cancel(Request $request, string $id)
    {
        return $this->moved($this->loans->cancel($this->find($id), $request->user()->id, $this->reason($request)), 'CANCEL', 'Cancelled');
    }

    public function disburse(Request $request, string $id)
    {
        $loan = $this->find($id);
        $modes = app(\App\Services\Settings\SettingResolver::class)->get('loan.payout_modes', ['branch_id' => $loan->branch_id]);
        $data = $request->validate([
            'disbursed_on' => ['required', 'date', 'before_or_equal:today'],
            'payout_mode' => ['required', \Illuminate\Validation\Rule::in($modes)],
            'payout_reference' => ['required', 'string', 'max:80'],
        ]);
        $loan = $this->loans->disburse($loan, $request->user()->id, $data['disbursed_on'], $data['payout_mode'], $data['payout_reference']);

        return $this->moved($loan, 'DISBURSE', 'Disbursed');
    }

    public function timeline(string $id, \App\Services\LoanTimeline $timeline)
    {
        return $this->success($timeline->for($this->find($id)), 'Timeline retrieved');
    }

    public function pay(Request $request, string $id)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);
        $loan = $this->loans->pay($this->find($id), (string) $data['amount'], $data['paid_on'], $request->user()->id, $data['idempotency_key']);

        return $this->moved($loan, 'PAYMENT', 'Payment recorded');
    }

    public function schedule(string $id)
    {
        return $this->success($this->find($id)->installments, 'Schedule retrieved');
    }

    public function documents(string $id)
    {
        return $this->success(\App\Models\GeneratedDocument::where(['documentable_type' => Loan::class, 'documentable_id' => $this->find($id)->id])->latest('id')->get(['id', 'document_no', 'signed_status', 'generated_at']), 'Documents retrieved');
    }

    public function transactions(string $id)
    {
        return $this->error('Collections are not built yet.', 501);
    }

    public function collectFee(string $id)
    {
        return $this->error('Fees are not built yet.', 501);
    }

    public function reschedule(string $id)
    {
        return $this->error('Rescheduling is not built yet.', 501);
    }

    public function writeOff(string $id)
    {
        return $this->error('Write-off is not built yet.', 501);
    }

    private function moved(Loan $loan, string $action, string $message)
    {
        $this->logActivity($action, 'Loan', "{$message}: {$loan->loan_no}");

        return $this->success(['id' => $loan->id, 'status' => $loan->status], $message);
    }

    private function reason(Request $request): string
    {
        return $request->validate(['remarks' => ['required', 'string', 'max:500']])['remarks'];
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'config_group_id' => ['required', 'integer', 'exists:loan_config_groups,id'],
            'plan_id' => ['required', 'integer', 'exists:repayment_plans,id'],
            'principal' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:10000000'],
            'loan_date' => ['required', 'date'],
            'purpose' => ['required', 'string', 'max:200'],
            'amount_words' => ['nullable', 'string', 'max:200'],
            'place' => ['nullable', 'string', 'max:100'],
            'witness_1' => ['nullable', 'string', 'max:120'],
            'witness_2' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function member(int|string $id): Member
    {
        $member = Member::with(['group.centre'])->findOrFail($id);
        $this->scope->ensure($member->branch_id);

        return $member;
    }

    private function find(string $id): Loan
    {
        $loan = Loan::findOrFail($id);
        $this->scope->ensure($loan->branch_id);

        return $loan;
    }

    private function summary(Loan $loan): array
    {
        return [
            ...$loan->only(['id', 'loan_no', 'member_id', 'status', 'principal', 'tenure_periods', 'total_payable']),
            'member_no' => $loan->member?->member_no,
            'member_name' => \App\Support\Localized::name($loan->member),
            'loan_date' => $loan->loan_date?->toDateString(),
        ];
    }
}

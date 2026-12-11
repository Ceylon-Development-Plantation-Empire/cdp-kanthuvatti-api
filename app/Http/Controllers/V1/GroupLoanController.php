<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Services\Access\BranchScope;
use App\Services\GroupLoanService;
use App\Support\Localized;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class GroupLoanController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private BranchScope $scope, private GroupLoanService $groupLoans) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:loans.view', only: ['index', 'show', 'timeline', 'approve']),
            new Middleware('permission:loans.reject', only: ['reject']),
            new Middleware('permission:loans.send_back', only: ['sendBack']),
            new Middleware('permission:loans.create', only: ['preview', 'store']),
        ];
    }

    public function index()
    {
        return $this->success(GroupLoan::with(['group', 'loans'])->whereIn('branch_id', $this->scope->ids())->latest('id')->limit(200)->get()
            ->map(fn (GroupLoan $g) => $this->summary($g)), 'Group loans retrieved');
    }

    public function show(string $id)
    {
        $groupLoan = GroupLoan::with(['group', 'loans.member', 'loans.installments'])->findOrFail($id);
        $this->scope->ensure($groupLoan->branch_id);
        $paid = LoanPayment::whereIn('loan_id', $groupLoan->loans->modelKeys())->get()->groupBy('loan_id');

        return $this->success([
            ...$this->summary($groupLoan),
            'loans' => $groupLoan->loans->map(function (Loan $loan) use ($paid) {
                $payable = $this->money([$loan->total_payable, $loan->documentation_fee]);
                $collected = $this->money($paid->get($loan->id, collect())->pluck('amount'));

                return [
                    'id' => $loan->id, 'loan_no' => $loan->loan_no, 'member_name' => Localized::name($loan->member), 'member_no' => $loan->member?->member_no,
                    'status' => $loan->status, 'principal' => $loan->principal, 'interest' => $loan->total_interest,
                    'documentation_fee' => $loan->documentation_fee, 'payable' => (string) $payable,
                    'repayment_status' => app(\App\Services\Collection\RepaymentRecordService::class)->for((int) $loan->member_id)['status'],
                    'collected' => (string) $collected, 'outstanding' => (string) $payable->minus($collected),
                    'unpaid' => $loan->installments->filter(fn ($i) => $i->status !== 'paid' && substr((string) $i->due_date, 0, 10) < today()->toDateString())->count(),
                ];
            }),
        ], 'Group loan retrieved');
    }

    public function preview(Request $request)
    {
        [$group, $data] = $this->validated($request);

        return $this->success($this->groupLoans->preview($group, $data), 'Calculation ready');
    }

    public function store(Request $request)
    {
        [$group, $data] = $this->validated($request);
        $groupLoan = $this->groupLoans->create($group, $data, $request->user()->id);
        $this->logActivity('CREATE', 'GroupLoan', "Created group loan #{$groupLoan->id} for group {$group->code}");

        return $this->created(['id' => $groupLoan->id], 'Group loan saved');
    }

    public function approve(Request $request, string $id)
    {
        $remarks = $request->validate(['remarks' => ['nullable', 'string', 'max:500']])['remarks'] ?? null;

        return $this->decide($request, $id, 'approve', $remarks, 'Approved');
    }

    public function reject(Request $request, string $id)
    {
        return $this->decide($request, $id, 'reject', $this->reason($request), 'Rejected');
    }

    public function sendBack(Request $request, string $id)
    {
        return $this->decide($request, $id, 'sendBack', $this->reason($request), 'Sent back');
    }

    public function timeline(string $id, \App\Services\LoanTimeline $timeline)
    {
        $groupLoan = GroupLoan::with('loans.member')->findOrFail($id);

        return $this->success($groupLoan->loans->map(fn (Loan $loan) => [
            'loan_id' => $loan->id, 'loan_no' => $loan->loan_no, 'member_name' => Localized::name($loan->member), ...$timeline->for($loan),
        ]), 'Timeline retrieved');
    }

    private function reason(Request $request): string
    {
        return $request->validate(['remarks' => ['required', 'string', 'max:500']])['remarks'];
    }

    private function decide(Request $request, string $id, string $action, ?string $remarks, string $done)
    {
        $groupLoan = GroupLoan::findOrFail($id);
        $this->groupLoans->decide($groupLoan, $action, $request->user()->id, $remarks, $request->boolean('acknowledged'));
        $this->logActivity(strtoupper($action), 'GroupLoan', "{$done}: {$groupLoan->group_loan_no}", ['remarks' => $remarks]);

        return $this->success(['id' => $groupLoan->id], $done);
    }

    private function summary(GroupLoan $groupLoan): array
    {
        // Totals come from the member loans that are still live.
        $loans = $groupLoan->loans->whereNotIn('status', ['rejected', 'cancelled']);
        $collected = $this->money(LoanPayment::whereIn('loan_id', $loans->modelKeys())->pluck('amount'));
        $payable = $this->money($loans->pluck('total_payable')->concat($loans->pluck('documentation_fee')));

        return [
            'id' => $groupLoan->id,
            'group_loan_no' => $groupLoan->group_loan_no,
            'group_name' => $groupLoan->group?->name ?: $groupLoan->group?->code,
            'loan_date' => $groupLoan->loan_date->toDateString(),
            'amount_per_member' => $groupLoan->amount_per_member,
            'members' => $loans->count(),
            'principal' => (string) $this->money($loans->pluck('principal')),
            'interest' => (string) $this->money($loans->pluck('total_interest')),
            'documentation_fee' => (string) $this->money($loans->pluck('documentation_fee')),
            'payable' => (string) $payable,
            'collected' => (string) $collected,
            'outstanding' => (string) $payable->minus($collected),
        ];
    }

    private function money(iterable $values): BigDecimal
    {
        $sum = BigDecimal::zero()->toScale(2);
        foreach ($values as $value) {
            $sum = $sum->plus(number_format((float) $value, 2, '.', ''));
        }

        return $sum;
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:groups,id'],
            'config_group_id' => ['required', 'integer', 'exists:loan_config_groups,id'],
            'plan_id' => ['required', 'integer', 'exists:repayment_plans,id'],
            'allocation' => ['required', 'in:per_member,total'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:100000000'],
            'loan_date' => ['required', 'date'],
            'purpose' => ['required', 'string', 'max:200'],
            'amount_words' => ['nullable', 'string', 'max:200'],
            'place' => ['nullable', 'string', 'max:100'],
            'witness_1' => ['nullable', 'string', 'max:120'],
            'witness_2' => ['nullable', 'string', 'max:120'],
        ]);
        $group = Group::findOrFail($data['group_id']);
        $this->scope->ensure($group->branch_id);

        return [$group, $data];
    }
}

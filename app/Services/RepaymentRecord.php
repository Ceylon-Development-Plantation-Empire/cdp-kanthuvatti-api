<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Member;
use Illuminate\Support\Collection;

/** How a member has repaid: facts read from the payment rows. Nothing here blocks anything. */
class RepaymentRecord
{
    public function for(Member $member): array
    {
        $loans = Loan::where('member_id', $member->id)->whereIn('status', ['disbursed', 'closed', 'written_off'])
            ->with('installments')->orderBy('id')->get();
        $own = LoanPayment::live()->whereIn('loan_id', $loans->pluck('id'))->whereIn('payment_type', ['repayment', 'group_cover'])->with('allocations')->get();
        $covered = $own->where('payment_type', 'group_cover');
        $forOthers = LoanPayment::live()->where('payment_type', 'group_cover')->where('payer_member_id', $member->id)
            ->whereNotIn('loan_id', $loans->pluck('id'))->with('allocations')->get();
        $weeks = fn (Collection $payments) => $payments->flatMap->allocations->unique('loan_installment_id')->count();
        $sum = fn (Collection $payments) => (string) $payments->reduce(fn ($total, $p) => $total->plus($p->amount), PaymentService::money(0));
        $today = Backdate::today();
        $overdue = fn (Loan $loan) => $loan->installments->filter(
            fn (LoanInstallment $row) => in_array($row->status, ['due', 'partial'], true) && $row->due_date->toDateString() < $today,
        );
        $late = $loans->flatMap($overdue);

        return [
            'loans_taken' => $loans->count(),
            'loans_closed' => $loans->where('status', 'closed')->count(),
            'loans_written_off' => $loans->where('status', 'written_off')->count(),
            'overdue_installments' => $late->count(),
            'overdue_amount' => (string) PaymentService::total($late),
            'weeks_paid_self' => $weeks($own->where('payment_type', 'repayment')),
            'weeks_covered_by_others' => $weeks($covered),
            'amount_covered_by_others' => $sum($covered),
            'last_covered_on' => $covered->max('collected_on')?->toDateString(),
            'weeks_covered_for_others' => $weeks($forOthers),
            'amount_covered_for_others' => $sum($forOthers),
            'loans' => $loans->map(fn (Loan $loan) => [
                'loan_id' => $loan->id, 'loan_no' => $loan->loan_no, 'status' => $loan->status, 'principal' => $loan->principal,
                'outstanding' => (string) PaymentService::total($loan->installments->whereIn('status', ['due', 'partial'])),
                'overdue_installments' => $overdue($loan)->count(),
            ])->values(),
        ];
    }
}

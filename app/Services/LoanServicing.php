<?php

namespace App\Services;

use App\Exceptions\LockOrderRetry;
use App\Exceptions\RuleException;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What can happen to a running loan besides being paid: reschedule, write-off and closing by hand. */
class LoanServicing
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly LoanCalculator $calculator,
    ) {}

    /**
     * New due dates, a new number of remaining instalments, or both. Nothing is added to what is owed.
     * What a row already has paid stays on it, so earlier payments can still be reversed exactly.
     */
    public function reschedule(Loan $loan, array $data, User $user): Loan
    {
        return DB::transaction(function () use ($loan, $data, $user) {
            $loan = $this->running($loan, 'rescheduled');
            $rows = $loan->installments()->open()->lockForUpdate()->get();
            $count = (int) ($data['installments'] ?? $rows->count());
            $first = $data['first_due_date'] ?? $rows->first()->due_date->toDateString();

            if (isset($data['first_due_date'])) {
                $settled = $loan->installments()->where('status', 'paid')->reorder('due_date', 'desc')->first();
                if ($first < Backdate::today() || ($settled && $first <= $settled->due_date->toDateString())) {
                    throw new RuleException('The new date must be today or later, and after the last paid instalment.', 'first_due_date');
                }
            }
            $dates = $this->calculator->datesFrom($loan->terms_snapshot['plan']['frequency'], Carbon::parse($first), $count);

            $shares = [];
            $unit = BigDecimal::of((string) ($loan->rounding_unit ?? 1));
            foreach (['principal', 'interest', 'fee'] as $part) {
                $total = PaymentService::total($rows, [$part]);
                // In the loan's rounding unit; the last instalment takes what does not divide.
                $each = $total->dividedBy($unit->multipliedBy($count), 0, RoundingMode::DOWN)->multipliedBy($unit)->toScale(2);
                $shares[$part] = array_fill(0, $count, $each);
                $shares[$part][$count - 1] = $total->minus($each->multipliedBy($count - 1));
            }
            $this->rewrite($loan, $rows->values(), $dates, $shares);
            $loan->restateBalances();

            $loan->events()->create([
                'event' => 'rescheduled', 'from_status' => $loan->status, 'to_status' => $loan->status,
                'reason' => $data['reason'], 'user_id' => $user->id, 'occurred_at' => now(),
            ]);

            return $loan;
        });
    }

    public function writeOff(Loan $loan, string $reason, User $user): Loan
    {
        // Normally one pass; repeated, with a longer list of loans to lock first, only if an approval appeared meanwhile.
        $lockedFirst = [];
        for ($pass = 1; ; $pass++) {
            try {
                return $this->writeOffOnce($loan, $reason, $user, $lockedFirst);
            } catch (LockOrderRetry $retry) {
                if ($pass >= 3) {
                    throw $retry;
                }
                $lockedFirst = $retry->loanIds;
            }
        }
    }

    /** @param  list<int>  $alsoLockFirst */
    private function writeOffOnce(Loan $loan, string $reason, User $user, array $alsoLockFirst): Loan
    {
        // A deadlock victim is run again, up to three times, as a whole. Only outermost.
        return DB::transaction(function () use ($loan, $reason, $user, $alsoLockFirst) {
            // Lock order: the member's pending loans that hold an approval first, then the loan being written off.
            $eligibility = app(LoanEligibility::class);
            $lockedFirst = collect($eligibility->loansApprovedForMember($loan->member_id, $loan->id))->merge($alsoLockFirst)->unique()->sort()->values()->all();
            $eligibility->lockLoansFirst($lockedFirst);
            $loan = $this->running($loan, 'written off');
            $this->payments->move($loan, 'written_off', 'written_off', $user, $reason);
            // New debt the member's pending loans were not approved for: end those approvals. Same transaction as the write-off.
            $eligibility->invalidateAfterWriteOff($loan, $user, $lockedFirst);

            return $loan;
        }, 3);
    }

    /**
     * Closes a loan early. The amount, if any, pays principal first; all principal must then be paid,
     * and the interest and fee left are waived.
     */
    public function close(Loan $loan, ?string $amount, string $reason, User $user): Loan
    {
        $shared = SharedShares::lockable($loan->group_loan_id);

        return DB::transaction(function () use ($loan, $amount, $reason, $user, $shared) {
            PaymentService::lockMembers([$loan->member_id]);
            SharedShares::lock($shared);
            $loan = $this->running($loan, 'closed');
            $date = Backdate::today();
            if ($amount !== null && PaymentService::money($amount)->isGreaterThan(0)) {
                $this->payments->record($loan, PaymentService::money($amount), [
                    'payment_type' => 'repayment', 'payer_member_id' => $loan->member_id, 'collected_on' => $date,
                    'collected_by' => $user->id, 'entered_by' => $user->id, 'reason' => $reason,
                ], settlement: true);
            }
            $rows = $loan->installments()->open()->get();
            $principal = PaymentService::total($rows, ['principal']);
            if (! $principal->isZero()) {
                throw new RuleException("Principal of {$principal} is still unpaid; it cannot be waived.", 'amount');
            }
            $rows->each(fn (LoanInstallment $row) => $row->update(['status' => 'waived', 'settled_on' => $date]));
            $this->payments->move($loan, 'closed', 'closed', $user, $reason, $date);

            return $loan;
        });
    }

    private function running(Loan $loan, string $verb): Loan
    {
        $loan = Loan::lockForUpdate()->findOrFail($loan->id);
        if ($loan->status !== 'disbursed') {
            throw new RuleException("A {$loan->status} loan cannot be {$verb}.");
        }

        return $loan;
    }

    /**
     * @param  Collection<int, LoanInstallment>  $rows  the unpaid rows, oldest first
     * @param  list<string>  $dates
     * @param  array<string, list<BigDecimal>>  $shares
     */
    private function rewrite(Loan $loan, Collection $rows, array $dates, array $shares): void
    {
        $last = (int) $loan->installments()->max('installment_no');
        foreach ($dates as $i => $date) {
            $row = $rows->get($i) ?? $loan->installments()->make([
                'installment_no' => ++$last, 'stage_no' => $rows->last()->stage_no,
                'principal_paid' => 0, 'interest_paid' => 0, 'fee_paid' => 0,
            ]);
            $row->due_date = $date;
            foreach ($shares as $part => $values) {
                $row->{"{$part}_due"} = (string) PaymentService::money($row->{"{$part}_paid"})->plus($values[$i]);
            }
            $this->payments->settle($row, Backdate::today());
        }

        // Fewer instalments than before: a row that ever had money or a sheet line keeps only what it was paid.
        foreach ($rows->slice(count($dates)) as $row) {
            foreach (array_keys($shares) as $part) {
                $row->{"{$part}_due"} = $row->{"{$part}_paid"};
            }
            $used = DB::table('loan_payment_allocations')->where('loan_installment_id', $row->id)->exists()
                || DB::table('collection_sheet_lines')->where('loan_installment_id', $row->id)->exists();
            if (! $used) {
                $row->delete();

                continue;
            }
            $this->payments->settle($row, Backdate::today());
        }
    }
}

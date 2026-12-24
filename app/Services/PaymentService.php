<?php

namespace App\Services;

use App\Exceptions\LockOrderRetry;
use App\Exceptions\RuleException;
use App\Models\GroupShareEntry;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\Setting;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only place money against instalments is written. Every payment keeps allocation rows saying which
 * parts it settled, so it can be reversed exactly. Instalment paid columns change only here.
 */
class PaymentService
{
    private const PARTS = ['principal', 'interest', 'fee'];

    /** A written-off loan still takes money that is recovered. */
    private const TAKES_MONEY = ['disbursed', 'written_off'];

    public function __construct(private readonly NumberGenerator $numbers) {}

    public static function money(mixed $value): BigDecimal
    {
        return BigDecimal::of((string) ($value ?? '0'))->toScale(2);
    }

    public static function outstanding(LoanInstallment $row, array $parts = self::PARTS): BigDecimal
    {
        return array_reduce($parts, fn (BigDecimal $sum, string $part) => $sum
            ->plus(self::money($row->{"{$part}_due"}))->minus(self::money($row->{"{$part}_paid"})), self::money(0));
    }

    /** @param  Collection<int, LoanInstallment>  $rows */
    public static function total(Collection $rows, array $parts = self::PARTS): BigDecimal
    {
        return $rows->reduce(fn (BigDecimal $sum, LoanInstallment $row) => $sum->plus(self::outstanding($row, $parts)), self::money(0));
    }

    /** The day the money of a loan went out. */
    public function disbursedOn(Loan $loan): ?string
    {
        return $loan->events()->where('event', 'disbursed')->first()?->effective_on?->toDateString();
    }

    /**
     * Holds the members a payment refers to, before any group or loan is locked. Saving a payment row locks its
     * payer through the foreign key; taken after the loan, that deadlocks with whoever holds the member and wants
     * the loan. Shared, so payments do not wait for one another.
     *
     * @param  iterable<int|null>  $memberIds
     */
    public static function lockMembers(iterable $memberIds): void
    {
        $ids = collect($memberIds)->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values();
        if ($ids->isNotEmpty()) {
            Member::whereIn('id', $ids)->orderBy('id')->sharedLock()->get(['id']);
        }
    }

    /** Money taken outside a collection sheet. */
    public function direct(Loan $loan, array $data, User $user): LoanPayment
    {
        $shared = SharedShares::lockable($loan->group_loan_id);

        return DB::transaction(function () use ($loan, $data, $user, $shared) {
            self::lockMembers([$loan->member_id, $data['payer_member_id'] ?? null]);
            SharedShares::lock($shared); // before any loan is locked
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            $key = $data['idempotency_key'] ?? null;
            if ($key && $same = LoanPayment::where('idempotency_key', $key)->first()) {
                if ($same->loan_id !== $loan->id) {
                    throw new RuleException('This key was used for another payment.', 'idempotency_key');
                }

                return $same; // the same request sent twice
            }
            $date = Backdate::resolve($data['collected_on'] ?? null, $data['backdate_reason'] ?? null, $user, $loan->branch_id, $this->disbursedOn($loan), 'collected_on');
            $payer = (int) ($data['payer_member_id'] ?? $loan->member_id);
            $cover = $payer !== $loan->member_id;
            if ($cover && ! Member::whereKey($payer)->where('member_group_id', $loan->member_group_id)->exists()) {
                throw new RuleException('Only a member of the same group can pay for this one.', 'payer_member_id');
            }

            $payment = $this->record($loan, self::money($data['amount']), [
                'payment_type' => $cover ? 'group_cover' : 'repayment', 'payer_member_id' => $payer,
                'collected_on' => $date, 'collected_by' => $user->id, 'entered_by' => $user->id,
                'reason' => $data['backdate_reason'] ?? null, 'idempotency_key' => $key,
            ]);
            $this->closeIfPaid($loan, $user, $date);

            return $payment;
        });
    }

    /**
     * Records money for one loan, oldest instalment first and in the order of collection.allocation_order,
     * or against one instalment only. The caller holds a lock on the loan.
     *
     * @param  array<string, mixed>  $attributes  loan_payments columns other than loan, amount and receipt
     * @param  bool  $settlement  closing a loan: principal comes before everything else
     * @param  bool  $wholeInstalments  off for a proportional group payment, which cannot be whole instalments for every member
     * @param  ?array{batch: string, allocation: string, key: ?string}  $share  the group payment this is a part of
     */
    public function record(
        Loan $loan, BigDecimal $amount, array $attributes, ?LoanInstallment $only = null, bool $settlement = false,
        bool $wholeInstalments = true, ?array $share = null,
    ): LoanPayment {
        if (! in_array($loan->status, self::TAKES_MONEY, true)) {
            throw new RuleException("A {$loan->status} loan takes no payments.");
        }
        if ($attributes['collected_on'] < $this->disbursedOn($loan)) {
            throw new RuleException('Money cannot be collected before the loan was paid out.', 'collected_on');
        }

        if ($amount->hasNonZeroFractionalPart()) {
            throw new RuleException('Enter the amount in whole rupees.', 'amount');
        }

        $rows = $loan->installments()->open()->when($only, fn ($q) => $q->whereKey($only->id))->lockForUpdate()->get();
        $owed = self::total($rows);
        if ($amount->isLessThanOrEqualTo(0) || $amount->isGreaterThan($owed)) {
            throw new RuleException("Enter an amount above zero and at most {$owed}, which is what is still owed.", 'amount');
        }
        if ($wholeInstalments && ! $only && ! $settlement && $loan->status === 'disbursed') {
            $this->requireWholeInstalments($loan, $rows, $amount);
        }

        // A share of a shared group loan keeps the group's ledger, whichever way the money came in.
        $ledger = SharedShares::isShare($loan)
            ? [SharedShares::memberBalance($loan->id), SharedShares::groupBalance($loan->group_loan_id)] : null;

        $payment = LoanPayment::create($attributes + [
            'loan_id' => $loan->id,
            'amount' => (string) $amount,
            'receipt_no' => $this->numbers->next('receipt', $loan->branch_id),
        ]);
        $this->allocate($payment, $rows, $amount, $settlement, $loan->branch_id);
        if ($ledger) {
            SharedShares::enter($loan, $payment, ...$ledger, batch: $share['batch'] ?? null,
                allocation: $share['allocation'] ?? 'member', key: $share['key'] ?? null);
        }

        return $payment;
    }

    /** Undoes one payment with a mirror row. The original is never changed or removed. */
    public function reverse(LoanPayment $payment, string $reason, User $user, ?string $key = null): LoanPayment
    {
        // Normally one pass. A pass is repeated, with a longer list of loans to lock first, only when an approval for a loan
        // that was not on the list appeared meanwhile: the pass was rolled back whole, so nothing is done twice.
        $lockedFirst = [];
        for ($pass = 1; ; $pass++) {
            try {
                return $this->reverseOnce($payment, $reason, $user, $key, $lockedFirst);
            } catch (LockOrderRetry $retry) {
                // Inside someone else's transaction (a send-back) the locks of the earlier reversals are still held, so a second
                // pass here would lock in the wrong order: it goes to the outermost transaction, which starts again whole.
                if ($pass >= 3 || DB::transactionLevel() > 0) {
                    throw $retry;
                }
                $lockedFirst = $retry->loanIds;
            }
        }
    }

    /** @param  list<int>  $alsoLockFirst  loans an earlier pass found it should have locked first */
    private function reverseOnce(LoanPayment $payment, string $reason, User $user, ?string $key, array $alsoLockFirst): LoanPayment
    {
        // A deadlock victim is run again, up to three times, as a whole: its changes were rolled back. Only outermost.
        ['group_loan_id' => $groupLoanId, 'member_id' => $memberId] = Loan::whereKey($payment->loan_id)->first(['group_loan_id', 'member_id'])->only('group_loan_id', 'member_id');
        $groupLoanId = SharedShares::lockable($groupLoanId);

        return DB::transaction(function () use ($payment, $reason, $user, $key, $alsoLockFirst, $groupLoanId, $memberId) {
            self::lockMembers([$memberId, $payment->payer_member_id]);
            SharedShares::lock($groupLoanId);
            // Lock order: the loans holding an approval against this loan first, then this loan (see LoanEligibility::loansApprovedAgainst).
            $eligibility = app(LoanEligibility::class);
            $lockedFirst = [];
            if (Loan::whereKey($payment->loan_id)->value('status') === 'written_off') {
                $lockedFirst = collect($eligibility->loansApprovedAgainst($payment->loan_id))->merge($alsoLockFirst)->unique()->sort()->values()->all();
                $eligibility->lockLoansFirst($lockedFirst);
            }
            $loan = Loan::lockForUpdate()->findOrFail($payment->loan_id);
            // The reads above opened this transaction's snapshot before the lock was won, so what another transaction committed
            // while this one waited would not be seen by a plain read. A locking read always sees the latest committed rows.
            $reversedNow = LoanPayment::where('reversal_of_id', $payment->id)->lockForUpdate()->exists();
            // The same request sent twice returns the reversal the first one made.
            if ($key && $same = LoanPayment::where('idempotency_key', $key)->lockForUpdate()->first()) {
                if ($same->reversal_of_id !== $payment->id) {
                    throw new RuleException('This key was used for another payment.', 'idempotency_key');
                }

                return $same->load('allocations');
            }
            if ($reversedNow) {
                throw new RuleException('This payment has already been reversed.');
            }
            if ($why = $this->cannotReverse($payment, $loan)) {
                throw new RuleException($why);
            }

            $ledger = SharedShares::isShare($loan)
                ? [SharedShares::memberBalance($loan->id), SharedShares::groupBalance($loan->group_loan_id)] : null;

            $reversal = LoanPayment::create([
                'loan_id' => $loan->id,
                'receipt_no' => $this->numbers->next('receipt', $loan->branch_id),
                'payment_type' => 'reversal',
                'amount' => (string) self::money($payment->amount)->negated(),
                'gst_amount' => (string) self::money($payment->gst_amount)->negated(),
                'collected_on' => Backdate::today(),
                'payer_member_id' => $payment->payer_member_id,
                'collection_sheet_line_id' => $payment->collection_sheet_line_id,
                'reversal_of_id' => $payment->id,
                'collected_by' => $payment->collected_by,
                'entered_by' => $user->id,
                'reason' => $reason,
                'idempotency_key' => $key,
            ]);

            foreach ($payment->allocations()->get() as $allocation) {
                $row = LoanInstallment::lockForUpdate()->findOrFail($allocation->loan_installment_id);
                $mirror = ['loan_installment_id' => $row->id];
                foreach (self::PARTS as $part) {
                    $taken = self::money($allocation->{$part});
                    $row->{"{$part}_paid"} = (string) self::money($row->{"{$part}_paid"})->minus($taken);
                    $mirror[$part] = (string) $taken->negated();
                }
                $reversal->allocations()->create($mirror);
                $this->settle($row, Backdate::today());
            }

            if ($loan->status === 'closed') {
                $this->reopen($loan, $user, $reason);
            }
            if ($ledger) {
                $original = GroupShareEntry::where('loan_payment_id', $payment->id)->first();
                SharedShares::enter($loan, $reversal, ...$ledger, batch: $original?->batch, allocation: $original?->allocation ?? 'member');
            }
            // The debt of a written-off loan went up: end the approvals made for less. Same transaction as this reversal.
            if ($loan->status === 'written_off') {
                $eligibility->invalidateAfterReversal($loan, $reversal, $user, $lockedFirst);
            }

            return $reversal;
        }, 3);
    }

    /** Why a payment cannot be reversed, or null when it can. The one rule behind the button and the endpoint. */
    public function cannotReverse(LoanPayment $payment, ?Loan $loan = null): ?string
    {
        $loan ??= Loan::find($payment->loan_id);
        if ($payment->payment_type === 'reversal') {
            return 'A reversal cannot be reversed.';
        }
        if ($payment->reversal()->exists()) {
            return 'This payment has already been reversed.';
        }
        if ($payment->payment_type === 'fee' && in_array($loan->status, ['disbursed', 'closed', 'written_off'], true)) {
            return 'The fee of a paid out loan stays with it.';
        }

        return null;
    }

    /** A fully paid loan closes by itself. A written-off one stays written off. */
    public function closeIfPaid(Loan $loan, User $user, string $date): void
    {
        if ($loan->status === 'disbursed' && ! $loan->installments()->open()->exists()) {
            $this->move($loan, 'closed', 'closed', $user, 'Fully paid', $date);
        }
    }

    /** Paid, partial or due, from the amounts alone. */
    public function settle(LoanInstallment $row, string $date): void
    {
        $paid = array_reduce(self::PARTS, fn (BigDecimal $sum, string $part) => $sum->plus(self::money($row->{"{$part}_paid"})), self::money(0));
        $row->status = match (true) {
            self::outstanding($row)->isZero() => 'paid',
            $paid->isZero() => 'due',
            default => 'partial',
        };
        $row->settled_on = $row->status === 'paid' ? ($row->settled_on ?? $date) : null;
        $row->save();
    }

    public function move(Loan $loan, string $event, string $to, User $user, ?string $reason, ?string $date = null, ?string $key = null): void
    {
        $from = $loan->status;
        $loan->status = $to;
        $loan->save();
        $loan->events()->create([
            'event' => $event, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason,
            'user_id' => $user->id, 'occurred_at' => now(), 'effective_on' => $date, 'idempotency_key' => $key,
        ]);
    }

    /** With partial payments off, the money must settle whole instalments, oldest first. */
    private function requireWholeInstalments(Loan $loan, Collection $rows, BigDecimal $amount): void
    {
        if (Setting::get('collection.allow_partial', $loan->branch_id)) {
            return;
        }
        $sum = self::money(0);
        foreach ($rows as $row) {
            $sum = $sum->plus(self::outstanding($row));
            if ($sum->isEqualTo($amount)) {
                return;
            }
            if ($sum->isGreaterThan($amount)) {
                break;
            }
        }
        $next = self::outstanding($rows->first());
        throw new RuleException("Part payments are not allowed: pay whole instalments. The next one is {$next}.", 'amount');
    }

    private function allocate(LoanPayment $payment, Collection $rows, BigDecimal $left, bool $settlement, int $branchId): void
    {
        $order = Setting::get('collection.allocation_order', $branchId);
        $passes = $settlement ? [['principal'], $order] : [$order];
        $taken = [];
        foreach ($passes as $parts) {
            foreach ($rows as $row) {
                foreach ($parts as $part) {
                    $owed = self::outstanding($row, [$part]);
                    $take = $owed->isLessThan($left) ? $owed : $left;
                    if ($take->isZero()) {
                        continue;
                    }
                    $row->{"{$part}_paid"} = (string) self::money($row->{"{$part}_paid"})->plus($take);
                    $taken[$row->id][$part] = (string) self::money($taken[$row->id][$part] ?? 0)->plus($take);
                    $left = $left->minus($take);
                }
            }
        }
        $fees = array_reduce($taken, fn (BigDecimal $sum, array $parts) => $sum->plus($parts['fee'] ?? 0), self::money(0));
        foreach ($rows as $row) {
            if (isset($taken[$row->id])) {
                $payment->allocations()->create(['loan_installment_id' => $row->id] + $taken[$row->id]);
                $this->settle($row, $payment->collected_on->toDateString());
            }
        }
        if ($fees->isPositive()) {
            $payment->update(['gst_amount' => (string) $this->gstOfFees($payment->loan_id)]);
        }
    }

    /**
     * The GST inside the charges a payment took from instalments. Worked from all the charges paid so far
     * (the rows already carry this payment), so the payments of a loan together hold exactly its GST.
     */
    private function gstOfFees(int $loanId): BigDecimal
    {
        $loan = Loan::findOrFail($loanId);
        $terms = $loan->terms_snapshot;
        if (self::money($terms['gst'])->isZero()) {
            return self::money(0);
        }
        $paid = self::money($loan->installments()->sum('fee_paid'));
        $share = BigDecimal::of($terms['gst'])->multipliedBy($paid)->dividedBy($terms['total_charges'], 0, RoundingMode::HALF_UP);
        $before = $loan->payments()->where('payment_type', '!=', 'fee')->sum('gst_amount');

        return $share->minus((string) $before)->toScale(2);
    }

    /** A reversal brings a closed loan back, with anything that was waived at closing. */
    private function reopen(Loan $loan, User $user, string $reason): void
    {
        // Locking reads: a close that committed while this transaction waited is not in its snapshot.
        $loan->installments()->where('status', 'waived')->lockForUpdate()->get()->each(fn (LoanInstallment $row) => $this->settle($row, Backdate::today()));
        if (! $loan->installments()->open()->lockForUpdate()->exists()) {
            return;
        }
        if (Loan::where('member_id', $loan->member_id)->whereKeyNot($loan->id)->whereNotNull('open_marker')->exists()) {
            throw new RuleException('The member has another open loan, so this one cannot be reopened.');
        }
        $this->move($loan, 'reversed', 'disbursed', $user, $reason);
    }
}

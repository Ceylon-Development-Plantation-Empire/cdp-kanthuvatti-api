<?php

namespace App\Services;

use App\Models\GroupLoan;
use App\Models\GroupShareEntry;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Str;

/**
 * The member shares of a shared group loan. A share is a member's own loan row under the group loan, so
 * the schedule, payments, reversals and extensions are the same code as for any loan. This class adds the
 * group's ledger, the proportional split and the lock that keeps the group figures right.
 */
class SharedShares
{
    /**
     * The id to give lock(), or null when this is not a share of a shared loan. Ask before the transaction
     * starts: a plain read inside it would fix what the transaction sees before its locks are won.
     */
    public static function lockable(?int $groupLoanId): ?int
    {
        return $groupLoanId && GroupLoan::whereKey($groupLoanId)->where('structure', 'shared')->exists() ? $groupLoanId : null;
    }

    /**
     * Locks the header of a shared group loan. Call it first in the transaction, before any loan is locked
     * or read, so that every payment on the group waits its turn and the group balance it records is true.
     */
    public static function lock(?int $groupLoanId): ?GroupLoan
    {
        return $groupLoanId ? GroupLoan::whereKey($groupLoanId)->where('structure', 'shared')->lockForUpdate()->first() : null;
    }

    public static function isShare(Loan $loan): bool
    {
        return $loan->group_loan_id && GroupLoan::whereKey($loan->group_loan_id)->where('structure', 'shared')->exists();
    }

    /** A locking read, as below: a ledger figure must include what committed while this transaction waited. */
    public static function memberBalance(int $loanId): BigDecimal
    {
        return PaymentService::total(LoanInstallment::where('loan_id', $loanId)->open()->sharedLock()->get());
    }

    public static function groupBalance(int $groupLoanId): BigDecimal
    {
        return PaymentService::total(LoanInstallment::open()->whereIn('loan_id', Loan::where('group_loan_id', $groupLoanId)->select('id'))->sharedLock()->get());
    }

    /**
     * Splits whole rupees in proportion to what each share still owes. Each gets its share rounded down, the
     * rupees left over go to the largest remainders (lowest key first on a tie), and none gets more than it owes.
     *
     * @param  array<int, BigDecimal>  $owed  by loan id
     * @return array<int, BigDecimal>
     */
    public static function proportional(array $owed, BigDecimal $amount): array
    {
        ksort($owed);
        $total = array_reduce($owed, fn (BigDecimal $sum, BigDecimal $o) => $sum->plus($o), BigDecimal::zero());
        $parts = $rest = [];
        $left = $amount;
        foreach ($owed as $key => $value) {
            $exact = $amount->multipliedBy($value);
            $parts[$key] = $exact->dividedBy($total, 0, RoundingMode::DOWN);
            $rest[$key] = $exact->minus($parts[$key]->multipliedBy($total));
            $left = $left->minus($parts[$key]);
        }
        $order = array_keys($owed);
        usort($order, fn (int $a, int $b) => $rest[$b]->compareTo($rest[$a]) ?: $a <=> $b);
        // Round and round, in case a share is already full.
        while ($left->isPositive()) {
            $given = false;
            foreach ($order as $key) {
                if ($left->isPositive() && $parts[$key]->plus(1)->isLessThanOrEqualTo($owed[$key])) {
                    $parts[$key] = $parts[$key]->plus(1);
                    $left = $left->minus(1);
                    $given = true;
                }
            }
            if (! $given) {
                break;
            }
        }

        return array_map(fn (BigDecimal $part) => $part->toScale(2), $parts);
    }

    /** Writes the ledger row of a payment or reversal that has just been applied to a share. */
    public static function enter(
        Loan $loan, LoanPayment $payment, BigDecimal $memberBefore, BigDecimal $groupBefore,
        ?string $batch = null, string $allocation = 'member', ?string $key = null,
    ): void {
        GroupShareEntry::create([
            'batch' => $batch ?? (string) Str::uuid(),
            'group_loan_id' => $loan->group_loan_id, 'loan_id' => $loan->id, 'member_id' => $loan->member_id,
            'loan_payment_id' => $payment->id, 'allocation' => $allocation, 'amount' => (string) $payment->amount,
            'member_before' => (string) $memberBefore, 'member_after' => (string) self::memberBalance($loan->id),
            'group_before' => (string) $groupBefore, 'group_after' => (string) self::groupBalance($loan->group_loan_id),
            'idempotency_key' => $key,
        ]);
    }
}

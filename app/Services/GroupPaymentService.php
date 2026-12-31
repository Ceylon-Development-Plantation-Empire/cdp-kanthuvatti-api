<?php

namespace App\Services;

use App\Exceptions\LockOrderRetry;
use App\Exceptions\RuleException;
use App\Models\GroupLoan;
use App\Models\GroupShareEntry;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Money paid to a shared group loan as a whole, and its reversal. */
class GroupPaymentService
{
    public function __construct(private readonly PaymentService $payments) {}

    /**
     * With a member: their share alone. Without: across the shares that still owe, in proportion to what each owes.
     *
     * @return Collection<int, GroupShareEntry>
     */
    public function pay(GroupLoan $groupLoan, array $data, User $user): Collection
    {
        $members = Loan::where('group_loan_id', $groupLoan->id)->pluck('member_id');

        return DB::transaction(function () use ($groupLoan, $data, $user, $members) {
            PaymentService::lockMembers($members);
            $groupLoan = SharedShares::lock($groupLoan->id) ?? throw new RuleException('This is not a shared group loan.');
            $key = $data['idempotency_key'] ?? null;
            if ($key && $same = GroupShareEntry::where('idempotency_key', $key)->lockForUpdate()->first()) {
                if ($same->group_loan_id !== $groupLoan->id) {
                    throw new RuleException('This key was used for another payment.', 'idempotency_key');
                }

                return $this->batch($same->batch); // the same request sent twice
            }

            $loans = Loan::where('group_loan_id', $groupLoan->id)->orderBy('id')->lockForUpdate()->get();
            $member = isset($data['member_id']) ? (int) $data['member_id'] : null;
            if ($member) {
                $loans = $loans->where('member_id', $member);
                if ($loans->isEmpty()) {
                    throw new RuleException('This member has no share in this group loan.', 'member_id');
                }
            }
            $owed = $loans->whereIn('status', ['disbursed', 'written_off'])
                ->mapWithKeys(fn (Loan $loan) => [$loan->id => SharedShares::memberBalance($loan->id)])
                ->filter(fn ($balance) => $balance->isPositive())->all();
            $amount = PaymentService::money($data['amount']);
            $total = array_reduce($owed, fn ($sum, $o) => $sum->plus($o), PaymentService::money(0));
            if ($amount->hasNonZeroFractionalPart()) {
                throw new RuleException('Enter the amount in whole rupees.', 'amount');
            }
            if ($amount->isLessThanOrEqualTo(0) || $amount->isGreaterThan($total)) {
                throw new RuleException("Enter an amount above zero and at most {$total}, which is what is still owed.", 'amount');
            }

            $batch = (string) Str::uuid();
            $parts = $member ? [array_key_first($owed) => $amount] : SharedShares::proportional($owed, $amount);
            foreach ($parts as $loanId => $part) {
                if ($part->isZero()) {
                    continue;
                }
                $loan = $loans->firstWhere('id', $loanId);
                $date = Backdate::resolve($data['collected_on'] ?? null, $data['backdate_reason'] ?? null, $user, $loan->branch_id, $this->payments->disbursedOn($loan), 'collected_on');
                $this->payments->record($loan, $part, [
                    'payment_type' => 'repayment', 'payer_member_id' => $loan->member_id, 'collected_on' => $date,
                    'collected_by' => $user->id, 'entered_by' => $user->id, 'reason' => $data['backdate_reason'] ?? null,
                ], wholeInstalments: (bool) $member, share: [
                    'batch' => $batch, 'allocation' => $member ? 'member' : 'proportional', 'key' => $key,
                ]);
                $key = null; // the key is kept on the first row of the batch
                $this->payments->closeIfPaid($loan, $user, $date);
            }

            return $this->batch($batch);
        }, 3);
    }

    /** Reverses every payment of one group payment that is still standing: all of them, or none. */
    public function reverse(GroupLoan $groupLoan, string $batch, string $reason, User $user, CollectionSheetService $sheets): Collection
    {
        $alsoLockFirst = [];
        $members = Loan::where('group_loan_id', $groupLoan->id)->pluck('member_id');
        for ($pass = 1; ; $pass++) {
            try {
                return DB::transaction(function () use ($groupLoan, $batch, $reason, $user, $sheets, $alsoLockFirst, $members) {
                    PaymentService::lockMembers($members);
                    SharedShares::lock($groupLoan->id);
                    $ids = GroupShareEntry::where('group_loan_id', $groupLoan->id)->where('batch', $batch)->pluck('loan_payment_id');
                    if ($ids->isEmpty()) {
                        throw new RuleException('Payment not found', null, 404);
                    }
                    $sheets->lockLoansInOrder(LoanPayment::live()->whereKey($ids)->get(), $alsoLockFirst);
                    $live = LoanPayment::live()->whereKey($ids)->orderByDesc('id')->lockForUpdate()->get();
                    if ($live->isEmpty()) {
                        throw new RuleException('This payment has already been reversed.');
                    }
                    $reversals = $live->map(fn (LoanPayment $payment) => $this->payments->reverse($payment, $reason, $user));

                    return GroupShareEntry::whereIn('loan_payment_id', $reversals->pluck('id'))->get();
                }, 3);
            } catch (LockOrderRetry $retry) {
                if ($pass >= 3) {
                    throw $retry;
                }
                $alsoLockFirst = $retry->loanIds;
            }
        }
    }

    private function batch(string $batch): Collection
    {
        return GroupShareEntry::with('payment:id,receipt_no,collected_on')->where('batch', $batch)->orderBy('id')->get();
    }
}

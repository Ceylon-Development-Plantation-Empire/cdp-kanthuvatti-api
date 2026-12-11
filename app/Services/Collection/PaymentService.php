<?php

namespace App\Services\Collection;

use App\Exceptions\BusinessException;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Services\NumberGenerator;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * The only place money against a loan is written. Every payment keeps the rows saying which
 * instalment parts it settled, so it can be replayed or reversed exactly.
 */
class PaymentService
{
    private const PARTS = ['fee', 'interest', 'principal'];

    public function __construct(private NumberGenerator $numbers, private RepaymentRecordService $records) {}

    public static function money(mixed $value): BigDecimal
    {
        return BigDecimal::of((string) ($value ?? '0'))->toScale(2);
    }

    /**
     * Records money for one loan, oldest instalment first (fee, then interest, then principal), or
     * against one instalment only. The caller holds a lock on the loan.
     *
     * @param  array<string, mixed>  $attributes  loan_payments columns other than loan, amount and receipt
     */
    public function record(Loan $loan, BigDecimal $amount, array $attributes, ?int $installmentNo = null): LoanPayment
    {
        $collectedOn = substr((string) $attributes['collected_on'], 0, 10);
        if ($loan->disbursed_on && $collectedOn < $loan->disbursed_on->toDateString()) {
            throw new BusinessException('Money cannot be collected before the loan was paid out.', 422);
        }
        if ($collectedOn > today()->toDateString()) {
            throw new BusinessException('The collection date cannot be in the future.', 422);
        }

        $payment = LoanPayment::create($attributes + [
            'loan_id' => $loan->id,
            'amount' => (string) $amount,
            'receipt_no' => $this->numbers->next('receipt', (int) $loan->branch_id),
            'entered_at' => now(),
        ]);
        if ($payment->payment_type === 'upfront_fee') {
            return $payment;
        }

        $rows = $loan->installments()->where('status', '!=', 'paid')
            ->when($installmentNo, fn ($q) => $q->where('installment_no', $installmentNo))->get();
        $owed = $rows->reduce(fn (BigDecimal $sum, LoanInstallment $row) => $sum->plus($this->outstanding($row)), self::money(0));
        if ($amount->isGreaterThan($owed)) {
            throw new BusinessException(__('Only :amount is still owed on this loan.', ['amount' => (string) $owed]), 422);
        }

        $left = $amount;
        foreach ($rows as $row) {
            if ($left->isZero()) {
                break;
            }
            $allocation = ['payment_id' => $payment->id, 'installment_id' => $row->id];
            foreach (self::PARTS as $part) {
                $due = self::money($row->getRawOriginal("{$part}_due"))->minus(self::money($row->getRawOriginal("{$part}_paid")));
                $take = $due->isLessThan($left) ? $due : $left;
                $allocation["{$part}_amount"] = (string) $take;
                $row->{"{$part}_paid"} = (string) self::money($row->getRawOriginal("{$part}_paid"))->plus($take);
                $left = $left->minus($take);
            }
            DB::table('loan_payment_allocations')->insert($allocation);
            $row->save();
            $this->settle($row->refresh(), $collectedOn);
        }

        return $payment;
    }

    public function outstanding(LoanInstallment $row): BigDecimal
    {
        $left = self::money($row->getRawOriginal('total_due'));
        foreach (self::PARTS as $part) {
            $left = $left->minus(self::money($row->getRawOriginal("{$part}_paid")));
        }

        return $left;
    }

    /** Undoes one payment with a mirror row. The original is never changed or removed. */
    public function reverse(LoanPayment $payment, string $reason, int $userId, string $key): LoanPayment
    {
        return DB::transaction(function () use ($payment, $reason, $userId, $key) {
            $loan = Loan::lockForUpdate()->findOrFail($payment->loan_id);
            if ($payment->payment_type === 'reversal') {
                throw new BusinessException('A reversal cannot be reversed.');
            }
            if ((int) $payment->entered_by === $userId) {
                throw new BusinessException('Someone other than the person who entered this payment must reverse it.', 403);
            }
            if (LoanPayment::where('reversal_of_id', $payment->id)->exists()) {
                throw new BusinessException('This payment has already been reversed.');
            }

            $reversal = LoanPayment::create([
                'loan_id' => $loan->id,
                'amount' => (string) self::money($payment->getRawOriginal('amount'))->negated(),
                'payment_type' => 'reversal',
                'reversal_of_id' => $payment->id,
                'payer_member_id' => $payment->payer_member_id,
                'collection_sheet_line_id' => $payment->collection_sheet_line_id,
                'collected_on' => today()->toDateString(),
                'collected_by' => $payment->collected_by,
                'entered_by' => $userId,
                'entered_at' => now(),
                'receipt_no' => $this->numbers->next('receipt', (int) $loan->branch_id),
                'idempotency_key' => $key,
                'reason' => $reason,
            ]);

            foreach (DB::table('loan_payment_allocations')->where('payment_id', $payment->id)->get() as $allocation) {
                $row = LoanInstallment::findOrFail($allocation->installment_id);
                $mirror = ['payment_id' => $reversal->id, 'installment_id' => $row->id];
                foreach (self::PARTS as $part) {
                    $amount = self::money($allocation->{"{$part}_amount"});
                    $row->{"{$part}_paid"} = (string) self::money($row->getRawOriginal("{$part}_paid"))->minus($amount);
                    $mirror["{$part}_amount"] = (string) $amount->negated();
                }
                DB::table('loan_payment_allocations')->insert($mirror);
                $row->status = 'due';
                $row->settled_on = null;
                $row->save();
            }

            if ($loan->status === 'closed' && $loan->installments()->where('status', '!=', 'paid')->exists()) {
                if (Loan::withoutGlobalScope('branch_scope')->where('member_id', $loan->member_id)->whereNotNull('active_key')->exists()) {
                    throw new BusinessException('The member already has another open loan, so this one cannot be reopened.');
                }
                $loan->forceFill(['status' => 'disbursed', 'closed_on' => null]);
                $loan->timestamps = false;
                $loan->save();
                $this->history($loan->id, 'closed', 'disbursed', $userId, 'Reopened by payment reversal');
            }
            $this->records->refresh(array_filter([$loan->member_id, $payment->payer_member_id]));

            return $reversal;
        });
    }

    /** Closes the loan once nothing is left to pay. */
    public function closeIfRepaid(Loan $loan, string $date, int $userId): void
    {
        if ($loan->status !== 'disbursed' || $loan->installments()->where('status', '!=', 'paid')->exists()) {
            return;
        }
        $loan->forceFill(['status' => 'closed', 'closed_on' => $date]);
        $loan->timestamps = false;
        $loan->save();
        $this->history($loan->id, 'disbursed', 'closed', $userId, 'Fully repaid');
    }

    private function settle(LoanInstallment $row, string $date): void
    {
        if ($this->outstanding($row)->isZero()) {
            $row->forceFill(['status' => 'paid', 'settled_on' => $date])->save();
        }
    }

    private function history(int $loanId, string $from, string $to, int $userId, string $reason): void
    {
        DB::table('loan_status_history')->insert([
            'loan_id' => $loanId, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason,
            'changed_by' => $userId, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanInstallment;
use Brick\Math\BigDecimal;

/**
 * What a loan owes, worked out from its instalments each time it is asked for. Nothing here is stored,
 * so it can never disagree with the schedule and the payments.
 */
class LoanSummary
{
    private const PARTS = ['principal', 'interest', 'fee'];

    /**
     * @return array{
     *   due: array<string, string>, paid: array<string, string>, outstanding: array<string, string>,
     *   overdue_amount: string, overdue_installments: int, next_due_date: ?string, next_due_amount: ?string
     * }
     */
    public function for(Loan $loan): array
    {
        $rows = $loan->installments()->get();
        // Before payout the instalments do not exist yet: the agreed terms are what will be owed.
        if ($rows->isEmpty()) {
            return $this->undated($loan);
        }

        $due = $paid = array_fill_keys(self::PARTS, PaymentService::money(0));
        foreach ($rows as $row) {
            foreach (self::PARTS as $part) {
                $due[$part] = $due[$part]->plus(PaymentService::money($row->{"{$part}_due"}));
                $paid[$part] = $paid[$part]->plus(PaymentService::money($row->{"{$part}_paid"}));
            }
        }

        $today = Backdate::today();
        $open = $rows->filter(fn (LoanInstallment $row) => in_array($row->status, ['due', 'partial'], true));
        $late = $open->filter(fn (LoanInstallment $row) => $row->due_date->toDateString() < $today);
        $next = $open->first(fn (LoanInstallment $row) => $row->due_date->toDateString() >= $today);

        return [
            'due' => $this->parts($due),
            'paid' => $this->parts($paid),
            'outstanding' => $this->parts(array_map(fn (string $part) => $due[$part]->minus($paid[$part]), array_combine(self::PARTS, self::PARTS))),
            'overdue_amount' => (string) PaymentService::total($late),
            'overdue_installments' => $late->count(),
            'next_due_date' => $next?->due_date->toDateString(),
            'next_due_amount' => $next ? (string) PaymentService::outstanding($next) : null,
        ];
    }

    private function undated(Loan $loan): array
    {
        $due = array_fill_keys(self::PARTS, PaymentService::money(0));
        foreach ($loan->terms_snapshot['rows'] ?? [] as $row) {
            foreach (self::PARTS as $part) {
                $due[$part] = $due[$part]->plus(PaymentService::money($row[$part]));
            }
        }
        $none = $this->parts(array_fill_keys(self::PARTS, PaymentService::money(0)));

        return [
            'due' => $this->parts($due), 'paid' => $none, 'outstanding' => $this->parts($due),
            'overdue_amount' => '0.00', 'overdue_installments' => 0, 'next_due_date' => null, 'next_due_amount' => null,
        ];
    }

    /** @param  array<string, BigDecimal>  $amounts */
    private function parts(array $amounts): array
    {
        $out = [];
        $total = PaymentService::money(0);
        foreach (self::PARTS as $part) {
            $out[$part] = (string) $amounts[$part];
            $total = $total->plus($amounts[$part]);
        }

        return $out + ['total' => (string) $total];
    }
}

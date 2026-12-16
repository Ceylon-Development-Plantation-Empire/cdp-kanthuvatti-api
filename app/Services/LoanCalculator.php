<?php

namespace App\Services;

use App\Exceptions\LoanTermsException;
use App\Models\RepaymentPlan;
use App\Models\Setting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;

/** The only place loan amounts are worked out. Everything comes from the plan and the terms asked for. */
class LoanCalculator
{
    /**
     * @param  array{interest_rate?: ?string, fee_rate?: ?string, rate_reason?: ?string, allow_above_max?: bool, branch_id?: ?int}  $terms
     *                                                                                                                                      allow_above_max is set by the caller from the user's permission, never from the request.
     * @return array<string, mixed> stored whole as loans.terms_snapshot
     */
    public function calculate(RepaymentPlan $plan, string $principal, Carbon $loanDate, array $terms = []): array
    {
        $amount = BigDecimal::of($principal)->toScale(2);
        $rate = BigDecimal::of((string) ($terms['interest_rate'] ?? $plan->interest_rate_default));
        $feeRate = BigDecimal::of((string) ($terms['fee_rate'] ?? $plan->fee_rate_default));
        $aboveMax = $this->check($plan, $amount, $loanDate, $rate, $feeRate, $terms);

        // Each stage's interest share (S) and principal share for all its instalments (W x n).
        $stages = [];
        $interestShares = BigDecimal::zero();
        $principalShares = BigDecimal::zero();
        foreach ($plan->stages as $stage) {
            $n = $stage->periods();
            $byAmount = $plan->entry_mode === 'amount';
            $s = BigDecimal::of($stage->interest_value)->multipliedBy($byAmount ? $n : 1);
            $w = BigDecimal::of($stage->principal_value)->multipliedBy($byAmount ? $n : 1);
            $stages[] = [$stage, $n, $s, $w];
            $interestShares = $interestShares->plus($s);
            $principalShares = $principalShares->plus($w);
        }

        $fee = $amount->multipliedBy($feeRate)->dividedBy(100, 10, RoundingMode::HALF_UP)
            ->dividedBy($plan->fee_round_to, 0, RoundingMode::HALF_UP)
            ->multipliedBy($plan->fee_round_to)->toScale(2, RoundingMode::HALF_UP);

        $rows = [];
        $summaries = [];
        $repaidPrincipal = BigDecimal::zero();
        $totalInterest = BigDecimal::zero();
        $last = count($stages) - 1;

        foreach ($stages as $index => [$stage, $n, $s, $w]) {
            $stageInterest = $amount->multipliedBy($rate)->multipliedBy($s)
                ->dividedBy($interestShares->multipliedBy(100), 2, RoundingMode::HALF_UP);
            $each = $stageInterest->dividedBy($n, 2, RoundingMode::HALF_UP);
            $principalEach = $amount->multipliedBy($w)
                ->dividedBy($principalShares->multipliedBy($n), 2, RoundingMode::HALF_UP);
            $stagePrincipal = BigDecimal::zero();

            for ($i = 1; $i <= $n; $i++) {
                $interest = $i === $n ? $stageInterest->minus($each->multipliedBy($n - 1)) : $each;
                // The loan's last instalment takes the remainder, so principal adds up exactly.
                $part = $index === $last && $i === $n ? $amount->minus($repaidPrincipal) : $principalEach;
                $repaidPrincipal = $repaidPrincipal->plus($part);
                $stagePrincipal = $stagePrincipal->plus($part);
                $due = $rows === [] && $plan->fee_collect === 'first_installment' ? $fee : BigDecimal::zero();

                $rows[] = [
                    'installment_no' => count($rows) + 1,
                    'stage_no' => $stage->stage_no,
                    'principal' => $this->money($part),
                    'interest' => $this->money($interest),
                    'fee' => $this->money($due),
                    'total' => $this->money($part->plus($interest)->plus($due)),
                ];
            }

            $totalInterest = $totalInterest->plus($stageInterest);
            $summaries[] = [
                'name' => $stage->name,
                'from' => $stage->from_period,
                'to' => $stage->to_period,
                'stage_rate' => $this->rate($rate->multipliedBy($s)->dividedBy($interestShares, 4, RoundingMode::HALF_UP)),
                'principal' => $this->money($stagePrincipal),
                'interest' => $this->money($stageInterest),
            ];
        }

        $repayment = $amount->plus($totalInterest);

        return [
            'plan' => ['id' => $plan->id, 'code' => $plan->code, 'version' => $plan->version, 'frequency' => $plan->frequency],
            'principal' => $this->money($amount),
            'interest_rate' => $this->rate($rate),
            'interest_rate_above_max' => $aboveMax,
            'fee_rate' => $this->rate($feeRate),
            'fee' => $this->money($fee),
            'fee_collect' => $plan->fee_collect,
            'net_disbursement' => $this->money($plan->fee_collect === 'deduct' ? $amount->minus($fee) : $amount),
            'total_interest' => $this->money($totalInterest),
            'total_repayment' => $this->money($repayment),
            'final_payable' => $this->money($repayment->plus($fee)),
            'stages' => $summaries,
            'rows' => $rows,
        ];
    }

    /** First due: the first meeting day on or after disbursement plus the waiting days. @return list<string> */
    public function dueDates(string $frequency, Carbon $disbursedOn, int $meetingDay, int $count, int $waitDays): array
    {
        $first = $disbursedOn->copy()->startOfDay()->addDays($waitDays);
        $first->addDays(($meetingDay - $first->dayOfWeekIso + 7) % 7);

        return $this->datesFrom($frequency, $first, $count);
    }

    /** @return list<string> $count due dates, the first on $first */
    public function datesFrom(string $frequency, Carbon $first, int $count): array
    {
        return array_map(fn (int $i) => (match ($frequency) {
            'weekly' => $first->copy()->addWeeks($i),
            'fortnightly' => $first->copy()->addWeeks($i * 2),
            'monthly' => $first->copy()->addMonthsNoOverflow($i),
        })->toDateString(), range(0, $count - 1));
    }

    private function check(RepaymentPlan $plan, BigDecimal $amount, Carbon $loanDate, BigDecimal $rate, BigDecimal $feeRate, array $terms): bool
    {
        if (! RepaymentPlan::whereKey($plan->id)->activeOn($loanDate->toDateString())->exists()) {
            throw new LoanTermsException('This repayment plan is not active on the loan date.', 'repayment_plan_id');
        }
        if ($amount->isLessThan($plan->min_amount) || $amount->isGreaterThan($plan->max_amount)) {
            throw new LoanTermsException("The amount must be between {$plan->min_amount} and {$plan->max_amount}.", 'principal');
        }
        if ($rate->isLessThan($plan->interest_rate_min)) {
            throw new LoanTermsException("The interest rate cannot be below {$plan->interest_rate_min}.", 'interest_rate');
        }

        $ceiling = BigDecimal::of((string) Setting::get('loan.fee_rate_ceiling', $terms['branch_id'] ?? null));
        $highest = BigDecimal::min($plan->fee_rate_max, $ceiling);
        if ($feeRate->isLessThan($plan->fee_rate_min) || $feeRate->isGreaterThan($highest)) {
            throw new LoanTermsException("The fee rate must be between {$plan->fee_rate_min} and {$highest}.", 'fee_rate');
        }

        if (! $rate->isGreaterThan($plan->interest_rate_max)) {
            return false;
        }
        if (! ($terms['allow_above_max'] ?? false)) {
            throw new LoanTermsException("Only Super Admin can give a rate above {$plan->interest_rate_max}.", 'interest_rate', 403);
        }
        if (trim((string) ($terms['rate_reason'] ?? '')) === '') {
            throw new LoanTermsException('A reason is required for a rate above the maximum.', 'rate_reason');
        }

        return true;
    }

    private function money(BigDecimal $value): string
    {
        return (string) $value->toScale(2, RoundingMode::HALF_UP);
    }

    /** "24", "17.5", "3.9333" */
    private function rate(BigDecimal $value): string
    {
        return (string) $value->stripTrailingZeros();
    }
}

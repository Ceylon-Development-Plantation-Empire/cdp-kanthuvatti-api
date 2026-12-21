<?php

namespace App\Services;

use App\Exceptions\LoanTermsException;
use App\Models\RepaymentPlan;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Carbon\Carbon;

/**
 * The only place loan amounts are worked out. A plan gives, for each stage, its weeks, "principal each" and a weekly interest in rupees. The principal basis B is the sum of weeks x principal each; a loan L puts
 * L x (weeks x principal each) / B in a stage, as an exact fraction, and L x stage rate / 100 as the stage's
 * interest. Nothing is rounded until a stage total is allocated.
 */
class LoanCalculator
{
    /** @return array<string, mixed> stored whole as loans.terms_snapshot */
    public function calculate(RepaymentPlan $plan, string $principal, Carbon $loanDate): array
    {
        $amount = BigDecimal::of($principal);
        if (! RepaymentPlan::whereKey($plan->id)->activeOn($loanDate->toDateString())->exists()) {
            throw new LoanTermsException('This repayment plan is not active on the loan date.', 'repayment_plan_id');
        }
        if ($amount->isLessThan($plan->min_amount) || $amount->isGreaterThan($plan->max_amount)) {
            throw new LoanTermsException("The amount must be between {$this->plain($plan->min_amount)} and {$this->plain($plan->max_amount)}.", 'principal');
        }
        $increment = BigDecimal::of((string) $plan->amount_increment);
        if (! $amount->minus($plan->min_amount)->remainder($increment)->isZero()) {
            throw new LoanTermsException("The amount must go up from {$this->plain($plan->min_amount)} in steps of {$this->plain($increment)}.", 'principal');
        }

        return $this->preview($plan, $principal);
    }

    /** The same working for a plan that is still a draft: no date, limit or status is checked. A lenient preview
     * (the plan form) still shows principal and interest when the fee is missing or wrong, with the reason in fee_error. */
    public function preview(RepaymentPlan $plan, string $principal, bool $lenientFee = false): array
    {
        if ($problems = $this->problems($plan)) {
            throw new LoanTermsException($problems[0], 'stages');
        }
        $amount = BigDecimal::of($principal);
        $unit = BigDecimal::of((string) $plan->rounding_unit);
        if (! $amount->remainder($unit)->isZero()) {
            throw new LoanTermsException($unit->isEqualTo(1) ? 'Enter the amount in whole rupees.' : "The amount must be a multiple of {$this->plain($unit)}.", 'principal');
        }

        $stages = $plan->stages->values();
        $reference = $this->basis($plan); // B, worked out from the stages: it is never typed in
        // Stage rates come from the weekly interest typed in rupees: rate = weekly x weeks / B x 100, exactly.
        $rates = $this->rates($plan, $stages, $reference);
        $totalRate = array_reduce($rates, fn (BigRational $sum, BigRational $r) => $sum->plus($r), BigRational::zero());
        $rate = $totalRate->toScale(6, RoundingMode::HALF_UP);

        // Exact share of principal: L x (weeks x principal each) / B. Exact interest: L x stage rate / 100.
        $exactPrincipal = $stages->map(fn ($s) => BigRational::of($amount)
            ->multipliedBy(BigDecimal::of((string) $s->principal_value)->multipliedBy($s->duration))->dividedBy($reference))->all();
        $exactInterest = array_map(fn (BigRational $r) => BigRational::of($amount)->multipliedBy($r)->dividedBy(100), $rates);
        $totalInterest = $this->round(BigRational::of($amount)->multipliedBy($totalRate)->dividedBy(100), $unit);
        $principalTotals = $this->allocate($amount, $exactPrincipal, $unit);
        $interestTotals = $this->allocate($totalInterest, $exactInterest, $unit);

        $feeError = null;
        try {
            [$base, $gst, $feeRate] = $this->fee($plan, $amount, $unit);
            $charges = $base->plus($gst);
            $net = $amount->minus($charges);
            if ($net->isNegative()) {
                throw new LoanTermsException('The fee and GST are more than the loan.', 'principal');
            }
        } catch (LoanTermsException|\Brick\Math\Exception\MathException $e) {
            if (! $lenientFee) {
                throw $e;
            }
            $feeError = ['message' => $e instanceof LoanTermsException ? $e->getMessage() : __('Enter a valid :attribute.', ['attribute' => __('fee amount')]),
                'field' => $e instanceof LoanTermsException ? $e->field : 'fee_amount'];
            [$base, $gst, $feeRate, $charges, $net] = [null, null, null, null, null];
        }
        $or = fn (?BigDecimal $v) => $v === null ? null : $this->money($v);

        $rows = [];
        $summaries = [];
        $owed = $amount;
        $from = 1;
        foreach ($stages as $index => $stage) {
            $n = (int) $stage->duration;
            $principals = $this->instalments($principalTotals[$index], $n, $unit);
            $interests = $this->instalments($interestTotals[$index], $n, $unit);
            $slab = $this->plain($rates[$index]->toScale(6, RoundingMode::HALF_UP));
            $typed = $this->typedWeekly($plan, $stage, $rates[$index], $reference);

            for ($i = 0; $i < $n; $i++) {
                $rows[] = [
                    'installment_no' => count($rows) + 1,
                    'stage_no' => $stage->stage_no,
                    'principal' => $this->money($principals[$i]),
                    'interest' => $this->money($interests[$i]),
                    'fee' => '0.00',
                    'total' => $this->money($principals[$i]->plus($interests[$i])),
                    'opening' => $this->money($owed),
                    'closing' => $this->money($owed = $owed->minus($principals[$i])),
                    'rate_slab' => $slab,
                ];
            }

            // For information: the exact figure for one week of the stage, to four places.
            $scaledPrincipal = (string) BigRational::of($amount)->multipliedBy((string) $stage->principal_value)->dividedBy($reference)->toScale(4, RoundingMode::HALF_UP);
            $scaledInterest = (string) $exactInterest[$index]->dividedBy($n)->toScale(4, RoundingMode::HALF_UP);
            $allocation = (string) BigRational::of((string) $stage->principal_value)->multipliedBy($n)->multipliedBy(100)->dividedBy($reference)->toScale(4, RoundingMode::HALF_UP);
            $summaries[] = [
                'name' => $stage->name,
                'from' => $from,
                'to' => ($from += $n) - 1,
                'weeks' => $n,
                'stage_rate' => $slab,
                'principal' => $this->money($principalTotals[$index]),
                'interest' => $this->money($interestTotals[$index]),
                'principal_each_input' => $this->plain($stage->principal_value),
                'allocation_percent' => $allocation,
                'weekly_interest' => $this->money($interests[0]),
                'reference_principal' => $this->money(BigDecimal::of((string) $stage->principal_value)),
                'weekly_interest_typed' => $this->money($typed),
                // The exact figure for one week, I x L / B; the instalments are this rounded to the unit.
                'weekly_interest_actual' => (string) BigRational::of($amount)->multipliedBy($typed)->dividedBy($reference)->toScale(2, RoundingMode::HALF_UP),
                'reference_interest' => $this->money($typed),
                'scaled_principal' => $scaledPrincipal,
                'scaled_interest' => $scaledInterest,
                'principal_split' => $this->grouped($principals),
                'interest_split' => $this->grouped($interests),
                'principal_each' => $this->money($principals[0]),
                'interest_each' => $this->money($interests[0]),
                'instalment' => $this->money($principals[0]->plus($interests[0])),
                'last_instalment' => $this->money($principals[$n - 1]->plus($interests[$n - 1])),
                // Lowest and highest week of the stage, read off the schedule above, so a display never rebuilds them.
                ...$this->ranges($principals, $interests),
                // For information, read-only: the weekly figure before any rounding, to six places (stage exact amount / weeks).
                ...$this->exactWeekly($exactPrincipal[$index], $exactInterest[$index], $n),
            ];
        }

        $repayment = $amount->plus($totalInterest);

        return [
            'plan' => ['id' => $plan->id, 'code' => $plan->code, 'version' => $plan->version, 'frequency' => $plan->frequency],
            'currency' => $plan->currency,
            'principal' => $this->money($amount),
            'reference_principal' => $this->money($reference),
            'principal_basis' => $this->money($reference),
            'weekly_interest_same' => $this->sameWeeklyInterest($rates, $stages),
            'interest_mode' => $plan->interest_mode,
            // Shown and kept for audit only. No amount is worked out from this rounded figure.
            'scaling_factor' => (string) BigRational::of($amount)->dividedBy($reference)->toScale(8, RoundingMode::HALF_UP),
            'total_duration' => count($rows),
            'rounding_unit' => $this->money($unit),
            'interest_rate' => $this->plain($rate),
            'total_interest_rate' => $this->plain($rate),
            'fee_type' => $plan->fee_type,
            'fee_rate' => $feeRate === null ? null : $this->plain($feeRate),
            'fee_error' => $feeError,
            'fee' => $or($base),
            'gst_treatment' => $plan->gst_treatment,
            'gst_applicable' => $plan->gst_treatment !== 'DISABLED',
            'gst_rate' => $plan->gst_treatment === 'DISABLED' ? '0' : (is_numeric($plan->gst_rate) ? $this->plain($plan->gst_rate) : null),
            'gst' => $or($gst),
            'total_charges' => $or($charges),
            'fee_collect' => 'deduct',
            'net_disbursement' => $or($net),
            'total_interest' => $this->money($totalInterest),
            'total_repayment' => $this->money($repayment),
            'total_customer_cost' => $charges === null ? null : $this->money($repayment->plus($charges)),
            'stages' => $summaries,
            'rows' => $rows,
        ];
    }

    /**
     * What stops a plan from being saved, approved or lent on. Every figure must agree exactly.
     *
     * @return list<string>
     */
    public function problems(RepaymentPlan $plan): array
    {
        $stages = $plan->stages;
        if ($stages->isEmpty()) {
            return [__('At least one repayment stage is required.')];
        }

        $problems = [];
        $duration = 0;
        $legacy = $plan->interest_mode === null;
        $rates = BigDecimal::zero();
        $negative = __('Weekly interest cannot be negative.');
        if (! $legacy && ! in_array($plan->interest_mode, RepaymentPlan::INTEREST_MODES, true)) {
            $problems[] = __('Choose whether the weekly interest is the same in every stage or differs by stage.');
        }
        if ($plan->interest_mode === 'SAME') {
            if ($plan->weekly_interest === null || $plan->weekly_interest === '') {
                $problems[] = __('Enter the weekly interest.');
            } elseif (BigDecimal::of((string) $plan->weekly_interest)->isNegative()) {
                $problems[] = $negative;
            }
        }
        foreach ($stages->values() as $stage) {
            $n = (int) $stage->duration;
            $duration += $n;
            if ($n < 1) {
                $problems[] = __('Stage duration must be greater than zero.');
            }
            if (! BigDecimal::of((string) $stage->principal_value)->isPositive()) {
                $problems[] = __('Principal Each must be greater than zero.');
            }
            if ($plan->interest_mode === 'PER_STAGE') {
                if ($stage->interest_value === null || $stage->interest_value === '') {
                    $problems[] = __('Enter the weekly interest for every stage.');
                } elseif (BigDecimal::of((string) $stage->interest_value)->isNegative()) {
                    $problems[] = $negative;
                }
            }
            if ($legacy) {
                $rates = $rates->plus(BigDecimal::of((string) $stage->stage_interest_rate));
                if (BigDecimal::of((string) $stage->stage_interest_rate)->isNegative()) {
                    $problems[] = $negative;
                }
            }
        }
        if ((int) $plan->total_duration < 1) {
            $problems[] = __('The total duration must be greater than zero.');
        } elseif ($duration !== (int) $plan->total_duration) {
            $problems[] = __('Stages add up to :stages weeks, but the plan duration is :duration weeks.', ['stages' => $duration, 'duration' => $plan->total_duration]);
        }
        // Only a plan still on stored rates has a total typed in to check against.
        $total = BigDecimal::of((string) ($plan->interest_rate_default ?: 0));
        if ($legacy && ! $rates->isEqualTo($total)) {
            $problems[] = __('Stage rates add up to :stages%, but the plan total is :total%.', ['stages' => $this->plain($rates), 'total' => $this->plain($total)]);
        }
        if ($plan->min_amount !== null && $plan->max_amount !== null && BigDecimal::of((string) $plan->min_amount)->isGreaterThan((string) $plan->max_amount)) {
            $problems[] = __('The minimum loan amount must not be more than the maximum.');
        }

        return array_values(array_unique($problems));
    }

    /** B: the sum of weeks x principal each. Never typed in by anyone. */
    public function basis(RepaymentPlan $plan): BigDecimal
    {
        return $plan->stages->reduce(fn (BigDecimal $sum, $s) => $sum->plus(BigDecimal::of((string) $s->principal_value)->multipliedBy((int) $s->duration)), BigDecimal::zero());
    }

    /**
     * Each stage's interest rate in percent, exact. Worked out from the weekly interest typed for the plan or the
     * stage; a plan from before that was typed keeps the rate stored with it.
     *
     * @return list<BigRational>
     */
    private function rates(RepaymentPlan $plan, \Illuminate\Support\Collection $stages, BigDecimal $basis): array
    {
        return $stages->values()->map(function ($stage) use ($plan, $basis) {
            $weekly = RepaymentPlan::weeklyInterest($plan->interest_mode, $plan->weekly_interest, $stage->interest_value);

            return $weekly === null
                ? BigRational::of((string) $stage->stage_interest_rate)
                : RepaymentPlan::stageRate($weekly, (int) $stage->duration, $basis);
        })->all();
    }

    /** The weekly interest typed for the stage, in rupees; for an old plan, what its stored rate comes to. */
    private function typedWeekly(RepaymentPlan $plan, $stage, BigRational $rate, BigDecimal $basis): BigDecimal
    {
        return RepaymentPlan::weeklyInterest($plan->interest_mode, $plan->weekly_interest, $stage->interest_value)
            ?? $rate->multipliedBy($basis)->dividedBy(100 * (int) $stage->duration)->toScale(2, RoundingMode::HALF_UP);
    }

    /**
     * True when every stage gives the same weekly interest: stage rate / weeks is equal for all.
     *
     * @param  list<BigRational>  $rates
     */
    private function sameWeeklyInterest(array $rates, \Illuminate\Support\Collection $stages): bool
    {
        $weekly = array_map(fn (BigRational $rate, $stage) => $rate->dividedBy((int) $stage->duration), $rates, $stages->values()->all());

        return collect($weekly)->every(fn (BigRational $w) => $w->isEqualTo($weekly[0]));
    }

    /**
     * The schedule with what is owed before and after each instalment, and the rate slab it falls in.
     *
     * @param  array<string, mixed>  $terms  a terms snapshot
     * @param  iterable<array{principal: mixed, stage_no: mixed}>  $rows
     * @return list<array{opening: string, closing: string, rate_slab: ?string}>
     */
    public function running(array $terms, iterable $rows): array
    {
        $slabs = array_column($terms['stages'] ?? [], 'stage_rate');
        $owed = BigDecimal::of((string) $terms['principal']);
        $out = [];
        foreach ($rows as $row) {
            $after = $owed->minus((string) $row['principal']);
            $out[] = ['opening' => $this->money($owed), 'closing' => $this->money($after), 'rate_slab' => $slabs[(int) $row['stage_no'] - 1] ?? null];
            $owed = $after;
        }

        return $out;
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

    /**
     * Largest remainder: every stage gets its exact share rounded down to the unit, then the units left
     * over go one each to the largest remainders, the earlier stage winning a tie.
     *
     * @param  list<BigRational>  $exact
     * @return list<BigDecimal>
     */
    private function allocate(BigDecimal $total, array $exact, BigDecimal $unit): array
    {
        $parts = array_map(fn (BigRational $share) => $this->round($share, $unit, RoundingMode::DOWN), $exact);
        $left = array_reduce($parts, fn (BigDecimal $rest, BigDecimal $part) => $rest->minus($part), $total);
        $order = array_keys($parts);
        usort($order, fn (int $a, int $b) => $exact[$b]->minus($parts[$b])->compareTo($exact[$a]->minus($parts[$a])) ?: $a <=> $b);
        foreach ($order as $index) {
            if (! $left->isPositive()) {
                break;
            }
            $parts[$index] = $parts[$index]->plus($unit);
            $left = $left->minus($unit);
        }

        return $parts;
    }

    /**
     * The weekly principal, interest and instalment of one stage before any rounding, to six decimal places.
     *
     * @return array<string, string>
     */
    private function exactWeekly(BigRational $principal, BigRational $interest, int $weeks): array
    {
        $week = fn (BigRational $v) => (string) $v->dividedBy($weeks)->toScale(6, RoundingMode::HALF_UP);

        return [
            'principal_exact' => $week($principal),
            'interest_exact' => $week($interest),
            'instalment_exact' => $week($principal->plus($interest)),
        ];
    }

    /**
     * Lowest and highest weekly principal, interest and instalment of one stage.
     *
     * @param  list<BigDecimal>  $principals
     * @param  list<BigDecimal>  $interests
     * @return array<string, string>
     */
    private function ranges(array $principals, array $interests): array
    {
        $totals = array_map(fn ($p, $i) => $p->plus($i), $principals, $interests);
        $pick = fn (array $v, bool $max) => $this->money(array_reduce($v, fn ($c, $x) => $c === null || ($max ? $x->isGreaterThan($c) : $x->isLessThan($c)) ? $x : $c));

        return [
            'principal_min' => $pick($principals, false), 'principal_max' => $pick($principals, true),
            'interest_min' => $pick($interests, false), 'interest_max' => $pick($interests, true),
            'instalment_min' => $pick($totals, false), 'instalment_max' => $pick($totals, true),
        ];
    }

    /** One stage's total over its instalments; the units that do not divide go to the earliest. @return list<BigDecimal> */
    private function instalments(BigDecimal $total, int $n, BigDecimal $unit): array
    {
        $each = $this->round(BigRational::of($total)->dividedBy($n), $unit, RoundingMode::DOWN);
        $extra = $total->minus($each->multipliedBy($n))->dividedBy($unit, 0, RoundingMode::UNNECESSARY)->toInt();

        return array_map(fn (int $i) => $i < $extra ? $each->plus($unit) : $each, range(0, $n - 1));
    }

    /** @param  list<BigDecimal>  $amounts @return list<array{amount: string, count: int}> */
    private function grouped(array $amounts): array
    {
        $groups = [];
        foreach ($amounts as $amount) {
            $text = $this->money($amount);
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['amount'] === $text) {
                $groups[$last]['count']++;
            } else {
                $groups[] = ['amount' => $text, 'count' => 1];
            }
        }

        return $groups;
    }

    /**
     * Base fee and GST, and the fee percentage they stand for. A percentage fee is of the original loan; a fixed fee
     * is the configured rupees. The company's limits are checked when a plan is saved, not here.
     *
     * @return array{BigDecimal, BigDecimal, BigDecimal}
     */
    private function fee(RepaymentPlan $plan, BigDecimal $amount, BigDecimal $unit): array
    {
        $fixed = $plan->fee_type === 'fixed';
        if ($fixed && (! is_numeric($plan->fee_amount) || ! BigDecimal::of((string) $plan->fee_amount)->isPositive())) {
            throw new LoanTermsException(__('Enter the fee amount.'), 'fee_amount');
        }
        if (! $fixed && (! is_numeric($plan->fee_rate_default) || ! BigDecimal::of((string) $plan->fee_rate_default)->isPositive())) {
            throw new LoanTermsException(__('Enter the fee rate.'), 'fee_rate_default');
        }
        if ($plan->gst_treatment !== 'DISABLED' && ! is_numeric($plan->gst_rate)) {
            throw new LoanTermsException(__('Enter the GST rate.'), 'gst_rate');
        }
        $percent = BigDecimal::of((string) ($plan->fee_rate_default ?: 0));
        $fee = $fixed
            ? $this->round(BigRational::of((string) $plan->fee_amount), $unit)
            : $this->round(BigRational::of($amount)->multipliedBy($percent)->dividedBy(100), $unit);
        $gstRate = $plan->gst_treatment === 'DISABLED' ? BigDecimal::zero() : BigDecimal::of((string) $plan->gst_rate);
        $included = $plan->gst_treatment === 'INCLUDED';
        // GST included: the configured fee is the gross fee; the base is the fee without its GST, and the GST is the rest.
        $base = $included ? $this->round(BigRational::of($fee)->multipliedBy(100)->dividedBy($gstRate->plus(100)), $unit) : $fee;
        $gst = match ($plan->gst_treatment) {
            'INCLUDED' => $fee->minus($base),
            'ADDED_ON_TOP' => $this->round(BigRational::of($base)->multipliedBy($gstRate)->dividedBy(100), $unit),
            default => BigDecimal::zero(),
        };
        $rate = $fixed ? $base->multipliedBy(100)->dividedBy($amount, 6, RoundingMode::HALF_UP) : $percent;

        return [$base, $gst, $rate];
    }

    private function round(BigRational $value, BigDecimal $unit, RoundingMode $mode = RoundingMode::HALF_UP): BigDecimal
    {
        return $value->dividedBy($unit)->toScale(0, $mode)->multipliedBy($unit);
    }

    private function money(BigDecimal $value): string
    {
        return (string) $value->toScale(2, RoundingMode::HALF_UP);
    }

    /** "24", "17.5", "3.933333" */
    private function plain(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->stripTrailingZeros();
    }
}

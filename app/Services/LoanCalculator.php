<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\LoanConfigGroup;
use App\Models\RepaymentPlan;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The only place loan amounts are worked out. Each stage has one method and one value; only that is applied.
 *
 * Meaning of a stage rule:
 *  - fixed + installment: the value IS the instalment (principal and interest together).
 *  - fixed + interest: the value is the interest in each instalment, on top of an equal share of principal.
 *  - percentage + installment: value % of the basis is charged in each instalment.
 *  - percentage + stage: value % of the basis is charged once for the stage, spread over its instalments.
 *  - percentage + tenure: value % of the basis is the charge for the whole duration, spread evenly.
 *
 * Rounding: every figure is rounded half-up to 2 decimals. The last instalment of the loan absorbs the
 * principal remainder, and the last instalment of a stage absorbs that stage's interest remainder.
 */
class LoanCalculator
{
    /** @return array<string, mixed> */
    public function calculate(LoanConfigGroup $config, RepaymentPlan $plan, string|float|int $principal, CarbonInterface $date): array
    {
        $principal = $this->money(BigDecimal::of((string) $principal));
        $this->ensureUsable($config, $plan, $date);
        $stages = $plan->stages()->get();
        if ($problem = $this->stageProblem($stages, $plan->duration)) {
            $this->fail($problem);
        }
        $range = $config->ranges()->where('is_active', true)->where('min_amount', '<=', (string) $principal)->where('max_amount', '>=', (string) $principal)->first();
        if (! $range) {
            $this->fail(__('No amount range covers :amount in this loan scheme.', ['amount' => (string) $principal]));
        }
        $rules = $range->rules()->get()->keyBy('repayment_plan_stage_id');
        foreach ($stages as $stage) {
            if (! $rules->has($stage->id)) {
                $this->fail(__('Stage ":stage" of plan ":plan" has no calculation for this amount range.', ['stage' => $stage->name, 'plan' => $plan->name]));
            }
        }

        $whole = $stages->filter(fn ($s) => $rules[$s->id]->method === 'fixed' && $rules[$s->id]->applies === 'installment')->count();
        if ($whole > 0 && $whole < $stages->count()) {
            $this->fail(__('Fixed instalment amounts must be used for every stage of a plan, or for none.'));
        }
        $rows = $whole
            ? $this->fromInstalments($principal, $stages, $rules)
            : $this->onEqualPrincipal($principal, $stages, $rules, $plan->duration);

        $interest = $this->sum($rows, 'interest');
        $fee = $this->fee($config, $range->id, $principal, $principal->plus($interest), $date);
        foreach ($rows as $i => $row) {
            $feePart = $i === 0 && $fee['collect'] === 'first_installment' ? $fee['amount'] : $this->money(BigDecimal::zero());
            $rows[$i] = [
                'installment_no' => $i + 1,
                'due_date' => SchedulePreview::dueDate($date, $plan->frequency, $i + 1)->toDateString(),
                'stage' => $row['stage'],
                'principal' => (string) $row['principal'],
                'interest' => (string) $row['interest'],
                'fee' => (string) $feePart,
                'total' => (string) $row['principal']->plus($row['interest'])->plus($feePart),
            ];
        }

        return [
            'config_group' => ['id' => $config->id, 'name' => $config->name, 'version' => $config->version],
            'plan' => ['id' => $plan->id, 'name' => $plan->name, 'frequency' => $plan->frequency, 'duration' => $plan->duration],
            'range' => ['min_amount' => (string) $range->min_amount, 'max_amount' => (string) $range->max_amount],
            'principal' => (string) $principal,
            'stages' => $stages->map(function ($stage) use ($rules, $rows) {
                $mine = array_values(array_filter($rows, fn ($r) => $r['installment_no'] >= $stage->from_period && $r['installment_no'] <= $stage->to_period));
                $rule = $rules[$stage->id];

                return [
                    'name' => $stage->name, 'from' => $stage->from_period, 'to' => $stage->to_period, 'duration' => count($mine),
                    'method' => $rule->method, 'value' => (string) $rule->value, 'basis' => $rule->basis, 'applies' => $rule->applies,
                    'interest' => (string) $this->sum($mine, 'interest'), 'total' => (string) $this->sum($mine, 'total'),
                ];
            })->values()->all(),
            'installments' => count($rows),
            'total_interest' => (string) $interest,
            'total_repayment' => (string) $principal->plus($interest),
            'documentation_fee' => (string) $fee['amount'],
            'fee_method' => $fee['method'],
            'fee_collect' => $fee['collect'],
            'final_payable' => (string) $principal->plus($interest)->plus($fee['amount']),
            'rows' => $rows,
        ];
    }

    /** Why the stages of a plan cannot be used, or null. */
    public function stageProblem(Collection $stages, int $duration): ?string
    {
        if ($stages->isEmpty()) {
            return __('Add at least one stage.');
        }
        $next = 1;
        foreach ($stages as $stage) {
            if ((int) $stage->to_period < (int) $stage->from_period) {
                return __('Stage ":stage" ends before it starts.', ['stage' => $stage->name]);
            }
            if ((int) $stage->from_period !== $next) {
                return __('Stage ":stage" must start at period :period (no gaps or overlaps).', ['stage' => $stage->name, 'period' => $next]);
            }
            $next = (int) $stage->to_period + 1;
        }

        return $next - 1 === $duration ? null : __('The last stage must end at period :period.', ['period' => $duration]);
    }

    private function ensureUsable(LoanConfigGroup $config, RepaymentPlan $plan, CarbonInterface $date): void
    {
        $day = $date->toDateString();
        if (! $config->is_active
            || ($config->effective_from && $day < $config->effective_from->toDateString())
            || ($config->effective_to && $day > $config->effective_to->toDateString())) {
            $this->fail(__('This loan scheme is not active on the loan date.'));
        }
        if (! $plan->is_active || ! $config->plans()->whereKey($plan->id)->exists()) {
            $this->fail(__('This repayment plan is not available in the loan scheme.'));
        }
    }

    private function fromInstalments(BigDecimal $principal, Collection $stages, Collection $rules): array
    {
        $amounts = [];
        foreach ($stages as $stage) {
            for ($n = $stage->from_period; $n <= $stage->to_period; $n++) {
                $amounts[] = ['stage' => $stage->name, 'total' => $this->money(BigDecimal::of((string) $rules[$stage->id]->value))];
            }
        }
        $total = $this->sum($amounts, 'total');
        if ($total->isLessThan($principal)) {
            $this->fail(__('The fixed instalments repay :total, which is less than the loan amount.', ['total' => (string) $total]));
        }

        // Principal and interest keep the same proportion in every instalment.
        $left = $principal;
        $rows = [];
        foreach ($amounts as $i => $amount) {
            $part = $i === count($amounts) - 1 ? $left : $principal->multipliedBy($amount['total'])->dividedBy($total, 2, RoundingMode::HALF_UP);
            $left = $left->minus($part);
            $rows[] = ['installment_no' => $i + 1, 'stage' => $amount['stage'], 'principal' => $part, 'interest' => $amount['total']->minus($part)];
        }

        return $rows;
    }

    private function onEqualPrincipal(BigDecimal $principal, Collection $stages, Collection $rules, int $duration): array
    {
        $share = $principal->dividedBy($duration, 2, RoundingMode::DOWN);
        $remaining = $principal;
        $rows = [];

        foreach ($stages as $stage) {
            $rule = $rules[$stage->id];
            $value = BigDecimal::of((string) $rule->value);
            $length = $stage->to_period - $stage->from_period + 1;
            $stageStart = $remaining;
            $exact = [];
            $parts = [];
            for ($n = $stage->from_period; $n <= $stage->to_period; $n++) {
                $part = $n === $duration ? $remaining : $share;
                $basis = $rule->basis === 'remaining' ? ($rule->applies === 'stage' ? $stageStart : $remaining) : $principal;
                $charge = $rule->method === 'fixed'
                    ? $value
                    : $basis->multipliedBy($value)->dividedBy(100, 10, RoundingMode::HALF_UP);
                if ($rule->method === 'percentage' && $rule->applies !== 'installment') {
                    $charge = $charge->dividedBy($rule->applies === 'stage' ? $length : $duration, 10, RoundingMode::HALF_UP);
                }
                $exact[] = $charge;
                $parts[] = $part;
                $remaining = $remaining->minus($part);
            }

            $stageTotal = $this->money(array_reduce($exact, fn (BigDecimal $a, BigDecimal $b) => $a->plus($b), BigDecimal::zero()));
            $given = $this->money(BigDecimal::zero());
            foreach ($exact as $i => $charge) {
                $interest = $i === $length - 1 ? $stageTotal->minus($given) : $this->money($charge);
                $given = $given->plus($interest);
                $rows[] = ['installment_no' => count($rows) + 1, 'stage' => $stage->name, 'principal' => $parts[$i], 'interest' => $interest];
            }
        }

        return $rows;
    }

    /** @return array{amount: BigDecimal, method: ?string, collect: ?string} */
    private function fee(LoanConfigGroup $config, int $rangeId, BigDecimal $principal, BigDecimal $repayment, CarbonInterface $date): array
    {
        $day = $date->toDateString();
        $inForce = $config->fees()->where('is_enabled', true)->get()->filter(fn ($f) => (! $f->effective_from || $f->effective_from->toDateString() <= $day)
            && (! $f->effective_to || $f->effective_to->toDateString() >= $day));
        // A fee made for this amount range replaces the group-wide one; they are never added together.
        $fee = $inForce->firstWhere('loan_amount_range_id', $rangeId) ?? $inForce->firstWhere('loan_amount_range_id', null);
        if (! $fee) {
            return ['amount' => $this->money(BigDecimal::zero()), 'method' => null, 'collect' => null];
        }
        $value = BigDecimal::of((string) $fee->value);
        $amount = $fee->method === 'fixed'
            ? $this->money($value)
            : ($fee->basis === 'total_repayment' ? $repayment : $principal)->multipliedBy($value)->dividedBy(100, 2, RoundingMode::HALF_UP);

        return ['amount' => $amount, 'method' => $fee->method, 'collect' => $fee->collect];
    }

    private function sum(array $rows, string $key): BigDecimal
    {
        return array_reduce($rows, fn (BigDecimal $sum, array $row) => $sum->plus(BigDecimal::of((string) $row[$key])), $this->money(BigDecimal::zero()));
    }

    private function money(BigDecimal $value): BigDecimal
    {
        return $value->toScale(2, RoundingMode::HALF_UP);
    }

    private function fail(string $message): never
    {
        throw new BusinessException($message, 422);
    }
}

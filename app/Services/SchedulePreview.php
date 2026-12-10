<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\LoanProduct;

/** Equal-instalment preview. The real loan engine (tiers, rate cards, due-date rules) is not built yet. */
class SchedulePreview
{
    public static function dueDate(\Carbon\CarbonInterface $start, ?string $frequency, int $n): \Carbon\CarbonInterface
    {
        return match ($frequency) {
            'monthly' => $start->copy()->addMonthsNoOverflow($n),
            'fortnightly' => $start->copy()->addWeeks($n * 2),
            default => $start->copy()->addWeeks($n),
        };
    }

    /** @return array{total_interest: float, total_payable: float, rows: list<array{period: int, installment: float, principal: float, interest: float}>} */
    public function build(LoanProduct $product, float $principal, int $periods): array
    {
        if ($product->interest_type !== 'percentage') {
            throw new BusinessException('Preview for flat-amount products needs rate cards, which are not built yet.');
        }

        $interest = round($principal * (float) $product->interest_rate / 100, 2);
        $instalment = round(($principal + $interest) / $periods, 2);
        $principalPart = round($principal / $periods, 2);
        $rows = [];

        for ($i = 1; $i <= $periods; $i++) {
            // The last row absorbs rounding so the rows add up to the totals.
            $last = $i === $periods;
            $total = $last ? round($principal + $interest - $instalment * ($periods - 1), 2) : $instalment;
            $capital = $last ? round($principal - $principalPart * ($periods - 1), 2) : $principalPart;
            $rows[] = ['period' => $i, 'installment' => $total, 'principal' => $capital, 'interest' => round($total - $capital, 2)];
        }

        return ['total_interest' => $interest, 'total_payable' => round($principal + $interest, 2), 'rows' => $rows];
    }
}

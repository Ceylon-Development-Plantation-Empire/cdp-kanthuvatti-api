<?php

namespace Tests\Support;

use App\Models\RepaymentPlan;
use Illuminate\Database\Seeder;

/** CDP-40W version 1 as it stands on the running install: active, no GST, fee 3.9333% deducted. */
class CdpRepaymentPlanSeeder extends Seeder
{
    public function run(): void
    {
        if (RepaymentPlan::where('code', 'CDP-40W')->exists()) {
            return;
        }
        $plan = new RepaymentPlan([
            'code' => 'CDP-40W', 'name' => 'CDP 40 week plan', 'effective_from' => '2026-01-01', 'loan_type' => 'both', 'frequency' => 'weekly',
            'reference_amount' => 30000, 'total_duration' => 40, 'interest_rate_default' => 24, 'interest_mode' => 'SAME', 'weekly_interest' => 180,
            'min_amount' => 1000, 'max_amount' => 1000000, 'fee_rate_min' => 1, 'fee_rate_default' => '3.9333', 'fee_rate_max' => 4,
        ]);
        $plan->save();
        // Weeks, Principal Each and one weekly interest of 180 for every stage; the rates are worked out from them.
        $plan->stages()->createMany(RepaymentPlan::derive(['interest_mode' => 'SAME', 'weekly_interest' => '180', 'stages' => array_map(
            fn (array $s) => array_combine(['duration', 'principal_value'], $s),
            [[25, 800], [10, 700], [5, 600]],
        )])['stages']);
        $plan->forceFill(['status' => RepaymentPlan::APPROVED])->save();
        $plan->forceFill(['status' => RepaymentPlan::ACTIVE])->save();
    }
}

<?php

namespace Database\Seeders;

use App\Models\RepaymentPlan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** The CDP weekly plan (spec section 9). Seed data only: staff change it in the app. */
class CdpRepaymentPlanSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $plan = RepaymentPlan::firstOrCreate(['code' => 'CDP-40W'], [
                'name' => 'CDP 40 week plan', 'loan_type' => 'both', 'frequency' => 'weekly',
                'min_amount' => 1000, 'max_amount' => 1000000, 'entry_mode' => 'amount', 'reference_amount' => 30000,
                'interest_rate_min' => 24, 'interest_rate_default' => 24, 'interest_rate_max' => 28,
                'fee_rate_min' => 1, 'fee_rate_default' => '3.9333', 'fee_rate_max' => 4,
                'fee_collect' => 'deduct', 'fee_round_to' => 1,
            ]);
            if (! $plan->wasRecentlyCreated) {
                return;
            }

            // Per week, on the reference amount of 30,000.
            foreach ([[1, 25, '180', '800'], [26, 35, '180', '700'], [36, 40, '180', '600']] as $i => [$from, $to, $interest, $principal]) {
                $plan->stages()->create([
                    'stage_no' => $i + 1, 'name' => 'Stage '.($i + 1), 'from_period' => $from, 'to_period' => $to,
                    'interest_value' => $interest, 'principal_value' => $principal,
                ]);
            }
        });
    }
}

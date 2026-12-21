<?php

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The provider types a weekly interest in rupees (the same for every stage, or one per stage). Stage and total
 * rates are worked out from it, so they need six decimals (7.333333%). Nothing is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repayment_plans', function (Blueprint $table) {
            $table->string('interest_mode', 10)->nullable()->after('interest_rate_default');
            $table->decimal('weekly_interest', 14, 2)->nullable()->after('interest_mode');
            $table->decimal('interest_rate_default', 10, 6)->change();
        });
        Schema::table('repayment_plan_stages', fn (Blueprint $table) => $table->decimal('stage_interest_rate', 10, 6)->nullable()->change());

        // A plan whose stored rates turn into whole weekly rupees (180 a week for 15% of 30,000 over 25 weeks) is
        // converted. Any other plan keeps working on its stored rates, which stay the record.
        foreach (DB::table('repayment_plans')->whereNull('interest_mode')->get() as $plan) {
            $stages = DB::table('repayment_plan_stages')->where('repayment_plan_id', $plan->id)->orderBy('stage_no')->get();
            $basis = $stages->reduce(fn (BigDecimal $sum, $s) => $sum->plus(BigDecimal::of((string) $s->principal_value)->multipliedBy((int) $s->duration)), BigDecimal::zero());
            if ($stages->isEmpty() || $basis->isZero()) {
                continue;
            }
            $weekly = [];
            foreach ($stages as $s) {
                $each = BigRational::of((string) $s->stage_interest_rate)->multipliedBy($basis)->dividedBy(100 * (int) $s->duration);
                $rounded = $each->toScale(2, RoundingMode::HALF_UP);
                if (! BigRational::of($rounded)->isEqualTo($each)) {
                    continue 2;
                }
                $weekly[$s->id] = (string) $rounded;
            }
            $same = count(array_unique($weekly)) === 1;
            DB::table('repayment_plans')->where('id', $plan->id)->update(['interest_mode' => $same ? 'SAME' : 'PER_STAGE', 'weekly_interest' => $same ? reset($weekly) : null]);
            foreach ($weekly as $id => $value) {
                DB::table('repayment_plan_stages')->where('id', $id)->update(['interest_value' => $value]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('repayment_plans', fn (Blueprint $table) => $table->dropColumn(['interest_mode', 'weekly_interest']));
    }
};

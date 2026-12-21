<?php

namespace App\Models;

use App\Exceptions\RuleException;
use Illuminate\Database\Eloquent\Model;

class RepaymentPlanStage extends Model
{
    /** principal_value and interest_value are the reference amounts of one instalment. */
    protected $fillable = ['stage_no', 'name', 'duration', 'from_period', 'to_period', 'stage_interest_rate', 'principal_value', 'interest_value'];

    protected $casts = [
        'stage_no' => 'integer',
        'duration' => 'integer',
        'from_period' => 'integer',
        'to_period' => 'integer',
        'stage_interest_rate' => 'decimal:6',
        'principal_value' => 'decimal:4',
        'interest_value' => 'decimal:4',
    ];

    protected static function booted(): void
    {
        $guard = function (self $stage) {
            if ($stage->repayment_plan_id && RepaymentPlan::whereKey($stage->repayment_plan_id)->where('status', '!=', RepaymentPlan::DRAFT)->exists()) {
                throw new RuleException('This version can no longer be edited. Make a new version.');
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }
}

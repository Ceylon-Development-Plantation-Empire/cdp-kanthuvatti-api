<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepaymentPlanStage extends Model
{
    protected $fillable = ['stage_no', 'name', 'from_period', 'to_period', 'interest_value', 'principal_value'];

    protected $casts = [
        'stage_no' => 'integer',
        'from_period' => 'integer',
        'to_period' => 'integer',
        'interest_value' => 'decimal:4',
        'principal_value' => 'decimal:4',
    ];

    public function periods(): int
    {
        return $this->to_period - $this->from_period + 1;
    }
}

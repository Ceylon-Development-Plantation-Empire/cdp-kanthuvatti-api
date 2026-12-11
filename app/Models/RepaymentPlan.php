<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepaymentPlan extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    public function stages()
    {
        return $this->hasMany(RepaymentPlanStage::class)->orderBy('from_period');
    }
}
